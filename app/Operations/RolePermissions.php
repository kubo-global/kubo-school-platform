<?php

namespace App\Operations;

use App\Models\OperationReceipt;
use App\Models\User;
use App\Support\Server;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * What each role may do, as one file: the Permissions tab of Settings, for an
 * agent or a script.
 *
 *   export()                      each role with its permissions, and every permission there is
 *   preview($file)                every change in words, and a digest; writes nothing
 *   apply($file, $digest, …)      exactly that preview, with a receipt; only with an approval
 *
 * A role the file leaves out stays as it is; a role it has gets exactly the
 * permissions listed. The pupil role is not in it, as on the screen. Exceptions
 * for one person stay with kubo:staff. Two guards: someone at school keeps
 * `manage permissions`, and no change is applied without an approval.
 */
class RolePermissions
{
    public const OPERATION = 'roles.permissions';

    /** The roles on the Permissions tab, in its order. */
    public const ROLES = ['headmaster', 'admin', 'system_admin', 'teacher', 'caregiver', 'assistant_coordinator'];

    /** Whoever holds it can grant themselves anything. */
    public const KEY = 'manage permissions';

    public function export(): array
    {
        return [
            'roles' => $this->now(),
            'permissions' => Permission::orderBy('name')->pluck('name')->all(),
        ];
    }

    /** @return array{changes: list<string>, digest: string} */
    public function preview(array $file): array
    {
        $plan = $this->plan($file);

        return [
            'changes' => $plan['changes'],
            'digest' => hash('sha256', json_encode([self::OPERATION, Server::name(), $plan['now'], $plan['want']])),
        ];
    }

    public function apply(array $file, string $digest, ?string $actor = null, ?string $approval = null): OperationReceipt
    {
        if ($approval === null || trim($approval) === '') {
            throw new InvalidArgumentException('Role permissions change only with an approval: give --approval, the reference of who approved it. Nothing was changed.');
        }
        $effect = $this->preview($file);
        if (! hash_equals($effect['digest'], $digest)) {
            throw new RuntimeException('The roles are not what the preview showed (digest differs). Preview again.');
        }
        $plan = $this->plan($file);

        $receipt = DB::transaction(function () use ($plan, $effect, $actor, $approval) {
            foreach ($plan['want'] as $name => $permissions) {
                if ($permissions !== $plan['now'][$name]) {
                    Role::findByName($name, 'web')->syncPermissions($permissions);
                }
            }

            return OperationReceipt::create([
                'operation' => self::OPERATION,
                'digest' => $effect['digest'],
                'effect' => $effect,
                'actor' => $actor,
                'approval' => $approval,
            ]);
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $receipt;
    }

    private function plan(array $file): array
    {
        if ($unknown = array_diff(array_keys($file), ['roles', 'permissions'])) {
            throw new InvalidArgumentException('Not a part of a roles file: '.implode(', ', $unknown).'. The parts are roles (and permissions, which is only for reading).');
        }
        $roles = $file['roles'] ?? null;
        if (! is_array($roles) || array_is_list($roles) && $roles !== []) {
            throw new InvalidArgumentException('"roles" maps each role to the list of its permissions.');
        }
        $now = $this->now();
        $exists = Permission::pluck('name')->all();
        $want = $now;
        foreach ($roles as $name => $permissions) {
            if (! array_key_exists($name, $now)) {
                throw new InvalidArgumentException("No role {$name} here. The roles are ".implode(', ', array_keys($now)).'.');
            }
            if (! is_array($permissions) || ! array_is_list($permissions)) {
                throw new InvalidArgumentException("The permissions of {$name} are a list of names.");
            }
            foreach ($permissions as $p) {
                if (! is_string($p) || ! in_array($p, $exists, true)) {
                    throw new InvalidArgumentException("{$name}: no permission ".json_encode($p).'. The permissions are listed under "permissions" in the export.');
                }
            }
            $list = array_values(array_unique($permissions));
            sort($list);
            $want[$name] = $list;
        }

        // Someone at school keeps the key to this list: a role in use, or one person's own grant.
        $holders = User::where('archived', false)->where(fn ($q) => $q
            ->whereHas('roles', fn ($r) => $r->whereIn('name', array_keys(array_filter($want, fn ($ps) => in_array(self::KEY, $ps, true)))))
            ->orWhereHas('permissions', fn ($p) => $p->where('name', self::KEY)))->count();
        if ($holders === 0) {
            throw new InvalidArgumentException('After this nobody at school with an active account holds "'.self::KEY.'", so nobody could open the Permissions tab. Keep it on a role in use, such as headmaster or system_admin.');
        }

        $changes = [];
        foreach ($want as $name => $permissions) {
            $gains = array_values(array_diff($permissions, $now[$name]));
            $loses = array_values(array_diff($now[$name], $permissions));
            if (! $gains && ! $loses) {
                continue;
            }
            $active = User::where('archived', false)->whereHas('roles', fn ($r) => $r->where('name', $name))->count();
            $parts = array_filter([
                $gains ? 'gains '.implode(', ', $gains) : null,
                $loses ? 'loses '.implode(', ', $loses) : null,
            ]);
            $changes[] = "{$name} (".($active === 1 ? '1 active account' : "{$active} active accounts").'): '.implode('; ', $parts);
        }

        return ['now' => $now, 'want' => $want, 'changes' => $changes];
    }

    /** @return array<string, list<string>> */
    private function now(): array
    {
        $out = [];
        $roles = Role::with('permissions')->whereIn('name', self::ROLES)->get()->keyBy('name');
        foreach (self::ROLES as $name) {
            if ($role = $roles->get($name)) {
                $list = $role->permissions->pluck('name')->all();
                sort($list);
                $out[$name] = $list;
            }
        }

        return $out;
    }
}
