<?php

namespace App\Operations;

use App\Models\OperationReceipt;
use App\Models\StaffStatus;
use App\Models\User;
use App\Support\Server;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * The school's staff accounts as one file: name, email, roles, archived, health
 * access and the employment record of the staff list. The same rules as Users,
 * for an agent or a script.
 *
 *   export()                   the staff now, as the file would hold them
 *   preview($file)             every change in words, and a digest; writes nothing
 *   apply($file, $digest, …)   exactly that preview, with a receipt
 *
 * An account is named by its id. A person the file leaves out stays as they are,
 * and so does a field an entry leaves out, so {"id": 12, "archived": true} is a
 * whole file's worth of change. An entry without an id is a new account: it gets
 * no password anyone knows, and the person sets their own PIN at school, on the
 * screen of whoever manages the accounts. Passwords and PINs never pass through
 * here. Subject and class teaching is in kubo:structure.
 */
class StaffAccounts
{
    public const OPERATION = 'staff.accounts';

    /** The roles a staff account can have; the same list as Users. */
    public const ROLES = ['teacher', 'headmaster', 'admin', 'system_admin', 'caregiver', 'assistant_coordinator'];

    /** The roles that make someone show up on Users and in the export. */
    private const LISTED = ['teacher', 'headmaster', 'admin', 'caregiver', 'assistant_coordinator'];

    /** At least one of these stays active, so someone can still manage the school. */
    private const MANAGERS = ['headmaster', 'admin'];

    private const HEALTH = 'view medical records';

    private const FIELDS = ['first', 'last', 'email', 'roles', 'archived', 'health_access', 'status', 'prn', 'tin', 'appointed', 'confirmed', 'gender', 'phone'];

    /** Shown to the person reading the export; ignored when the file comes back. */
    private const READ_ONLY = ['sign_in'];

    /** Personal enough to leave out of the words of a preview and a receipt. */
    private const QUIET = ['prn', 'tin', 'phone'];

    /** Rows that go with an account when it is removed. */
    private const GOES_WITH = ['profiles', 'staff_profiles'];

    private const TABLE_WORDS = [
        'teacher_offering' => 'class teaching',
        'teacher_assignments' => 'subject teaching',
        'enrollments' => 'enrolments',
        'assessment_scores' => 'marks',
        'exam_scores' => 'marks',
        'test_scores' => 'marks',
        'lesson_plans' => 'lesson plans',
        'attendances' => 'attendance',
        'backup_logs' => 'backups',
    ];

    // ---- Export ---------------------------------------------------------------------

    public function export(): array
    {
        $staff = User::whereHas('roles', fn ($q) => $q->whereIn('name', self::LISTED))
            ->with(['roles.permissions', 'permissions', 'staffProfile.status', 'profile'])
            ->orderBy('first_name')->orderBy('last_name')->orderBy('id')
            ->get()
            ->map(fn (User $u) => $this->row($u))
            ->values()
            ->all();

        return [
            'roles' => self::ROLES,
            'statuses' => StaffStatus::orderBy('display_order')->orderBy('label')->pluck('label')->all(),
            'staff' => $staff,
        ];
    }

    private function row(User $u): array
    {
        $direct = $u->permissions->contains('name', self::HEALTH);
        $viaRole = $u->roles->contains(fn ($r) => $r->permissions->contains('name', self::HEALTH));
        $p = $u->staffProfile;

        return [
            'id' => $u->id,
            'first' => $u->first_name,
            'last' => $u->last_name,
            'email' => $u->email,
            'roles' => $u->roles->pluck('name')->sort()->values()->all(),
            'archived' => (bool) $u->archived,
            'health_access' => $viaRole ? 'role' : $direct,
            'sign_in' => $u->sign_in_pending ? 'not set up yet' : ($u->uses_pin ? 'PIN' : 'password'),
            'status' => $p?->status?->label,
            'prn' => $p?->prn,
            'tin' => $p?->tin,
            'appointed' => $p?->appointed_on?->format('Y-m-d'),
            'confirmed' => $p?->confirmed_on?->format('Y-m-d'),
            'gender' => $u->profile?->gender,
            'phone' => $u->profile?->primary_phone,
        ];
    }

    // ---- Preview --------------------------------------------------------------------

    /** @return array{changes: list<string>, digest: string} */
    public function preview(array $file): array
    {
        $now = json_decode(json_encode($this->export()), true);
        $want = $this->normalise($file, $now);
        $byId = collect($now['staff'])->keyBy('id');
        $changes = [];

        foreach ($want as $w) {
            $name = trim(($w['first'] ?? '').' '.($w['last'] ?? ''));
            if ($w['id'] === null) {
                $changes[] = "New account: {$name}, ".implode(', ', $w['roles'])
                    .($w['archived'] ? ', archived' : '').'. They set their own PIN at school.';
                foreach (array_diff_key($w, array_flip(['id', 'first', 'last', 'roles', 'archived', 'new'])) as $field => $value) {
                    if ($value !== null && $value !== false) {
                        $changes[] = "{$name}: ".$this->words($field, null, $value);
                    }
                }

                continue;
            }
            $was = $byId[$w['id']];
            $old = trim("{$was['first']} {$was['last']}");
            if ($w['remove'] ?? false) {
                $changes[] = "{$old}: account removed";

                continue;
            }
            foreach ($w as $field => $value) {
                if (in_array($field, ['id', 'remove', 'first', 'last'], true) || $value === ($was[$field] ?? null)) {
                    continue;
                }
                $changes[] = "{$old}: ".$this->words($field, $was[$field] ?? null, $value);
            }
            $first = $w['first'] ?? $was['first'];
            $last = $w['last'] ?? $was['last'];
            if ($first !== $was['first'] || $last !== $was['last']) {
                $changes[] = "{$old}: renamed to {$first} {$last}";
            }
        }

        return [
            'changes' => $changes,
            'digest' => hash('sha256', json_encode([self::OPERATION, Server::name(), $now['staff'], $want])),
        ];
    }

    private function words(string $field, mixed $from, mixed $to): string
    {
        if (in_array($field, self::QUIET, true)) {
            $label = ['prn' => 'PRN', 'tin' => 'TIN', 'phone' => 'phone'][$field];

            return $label.' '.($to === null ? 'cleared' : ($from === null ? 'set' : 'changed'));
        }

        return match ($field) {
            'roles' => 'roles '.implode(', ', $from ?? []).' → '.implode(', ', $to),
            'archived' => $to ? 'archived' : 'restored',
            'health_access' => $to ? 'may see health records' : 'may no longer see health records',
            default => $from === null ? "{$field} {$to}" : $field.' '.$from.' → '.($to ?? 'none'),
        };
    }

    /**
     * The file checked, one entry per account it changes or adds.
     *
     * @return list<array<string, mixed>>
     */
    private function normalise(array $file, array $now): array
    {
        if (! isset($file['staff']) || ! is_array($file['staff']) || ! array_is_list($file['staff'])) {
            throw new InvalidArgumentException('The file needs "staff": a list of accounts. Start from what kubo:staff prints.');
        }
        $byId = collect($now['staff'])->keyBy('id');
        $statuses = array_map('mb_strtolower', $now['statuses']);
        $want = [];
        $seen = [];
        $emails = User::whereNotNull('email')->pluck('id', 'email')->mapWithKeys(fn ($id, $e) => [mb_strtolower($e) => $id])->all();

        foreach ($file['staff'] as $i => $e) {
            $at = 'staff entry '.($i + 1);
            if (! is_array($e)) {
                throw new InvalidArgumentException("{$at} is not an object.");
            }
            foreach (['password', 'pin', 'temporary_password'] as $secret) {
                if (array_key_exists($secret, $e)) {
                    throw new InvalidArgumentException("{$at}: passwords and PINs stay out of the file. A new account sets its own PIN at school.");
                }
            }
            $unknown = array_diff(array_keys($e), self::FIELDS, self::READ_ONLY, ['id', 'remove', 'new']);
            if ($unknown) {
                throw new InvalidArgumentException("{$at}: unknown field ".implode(', ', $unknown).'.');
            }
            $id = $e['id'] ?? null;
            if ($id !== null) {
                if (! is_int($id) || ! isset($byId[$id])) {
                    $pupil = is_int($id) && User::whereKey($id)->whereHas('roles', fn ($q) => $q->where('name', 'student'))->exists();
                    throw new InvalidArgumentException("{$at}: ".($pupil ? "account {$id} is a pupil; pupils are not staff accounts." : "there is no staff account {$id}."));
                }
                if (isset($seen[$id])) {
                    throw new InvalidArgumentException("{$at}: account {$id} is in the file twice.");
                }
                $seen[$id] = true;
            }
            $was = $id === null ? null : $byId[$id];
            $label = $was ? trim("{$was['first']} {$was['last']}") : $at;

            if ($e['remove'] ?? false) {
                if ($id === null) {
                    throw new InvalidArgumentException("{$at}: \"remove\" needs the id of the account.");
                }
                if ($in = $this->attached($id)) {
                    throw new InvalidArgumentException("{$label} cannot be removed: the account has ".implode(', ', $in).'. Archive it instead ("archived": true).');
                }
                $want[] = ['id' => $id, 'remove' => true];

                continue;
            }

            if ($id === null) {
                foreach (array_diff(self::FIELDS, array_keys($e)) as $missing) {
                    $e[$missing] = in_array($missing, ['archived', 'health_access'], true) ? false : null;
                }
            }
            $w = ['id' => $id];
            foreach (self::FIELDS as $f) {
                if (array_key_exists($f, $e)) {
                    $w[$f] = $this->field($f, $e[$f], $label, $statuses, $now['statuses'], $was);
                }
            }

            if ($id === null) {
                if (($w['first'] ?? null) === null || ($w['last'] ?? null) === null) {
                    throw new InvalidArgumentException("{$at}: a new account needs \"first\" and \"last\".");
                }
                if (! ($w['roles'] ?? null)) {
                    throw new InvalidArgumentException("{$at}: a new account needs \"roles\", for example [\"teacher\"].");
                }
                if (! ($e['new'] ?? false)) {
                    $same = collect($now['staff'])->first(fn ($s) => mb_strtolower($s['first']) === mb_strtolower($w['first']) && mb_strtolower($s['last']) === mb_strtolower($w['last']));
                    if ($same) {
                        throw new InvalidArgumentException("{$at}: there is already an account called {$same['first']} {$same['last']} (id {$same['id']}). Give its id to change it, or \"new\": true when this is someone else with the same name.");
                    }
                }
                $w['new'] = true;
            }

            if (($w['email'] ?? null) !== null) {
                $owner = $emails[mb_strtolower($w['email'])] ?? null;
                if ($owner !== null && $owner !== $id) {
                    throw new InvalidArgumentException("{$label}: the email {$w['email']} belongs to another account.");
                }
                $emails[mb_strtolower($w['email'])] = $id ?? 'new '.$i;
            }
            $want[] = $w;
        }

        $this->keepsAManager($now['staff'], $want);

        return $want;
    }

    private function field(string $f, mixed $v, string $label, array $statuses, array $statusLabels, ?array $was): mixed
    {
        $bad = fn (string $why) => throw new InvalidArgumentException("{$label}: {$why}");

        return match ($f) {
            'first', 'last' => is_string($v) && trim($v) !== '' && mb_strlen(trim($v)) <= 100 ? trim($v) : $bad("\"{$f}\" must be a name of at most 100 characters."),
            // Only a new or changed address is checked: one already stored passes as it is.
            'email' => $v === null || ($was !== null && $v === $was['email']) ? $v
                : (is_string($v) && filter_var(trim($v), FILTER_VALIDATE_EMAIL) ? trim($v) : $bad('"email" is not an email address.')),
            'roles' => $this->roles($v, $bad),
            'archived' => is_bool($v) ? $v : $bad('"archived" must be true or false.'),
            'health_access' => $this->health($v, $was, $bad),
            'status' => $v === null ? null : (is_string($v) && ($k = array_search(mb_strtolower(trim($v)), $statuses, true)) !== false
                ? $statusLabels[$k]
                : $bad('no staff status "'.(is_string($v) ? $v : json_encode($v)).'"; the statuses are '.($statusLabels ? implode(', ', $statusLabels) : 'none yet').'.')),
            'prn', 'tin', 'phone' => $v === null ? null : (is_string($v) && mb_strlen(trim($v)) <= 40 ? (trim($v) === '' ? null : trim($v)) : $bad("\"{$f}\" must be text of at most 40 characters.")),
            'appointed', 'confirmed' => $v === null ? null : (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) !== false ? $v : $bad("\"{$f}\" must be a date like 2024-09-01.")),
            'gender' => $v === null ? null : (in_array($v, ['M', 'F', 'O'], true) ? $v : $bad('"gender" must be "M", "F", "O" or null.')),
        };
    }

    private function roles(mixed $v, callable $bad): array
    {
        if (! is_array($v) || ! array_is_list($v) || ! $v) {
            $bad('"roles" must be a list with at least one role.');
        }
        foreach ($v as $r) {
            if (! in_array($r, self::ROLES, true)) {
                $bad('no role "'.(is_string($r) ? $r : json_encode($r)).'"; the roles are '.implode(', ', self::ROLES).'.');
            }
        }
        $v = array_values(array_unique($v));
        sort($v);

        return $v;
    }

    private function health(mixed $v, ?array $was, callable $bad): bool|string
    {
        if (($was['health_access'] ?? null) === 'role') {
            return $v === 'role' || $v === true ? 'role' : $bad('sees health records through their role; change that role in Settings, Permissions.');
        }
        if ($v === 'role') {
            $bad('"health_access": "role" is only for someone whose role gives it; use true or false.');
        }

        return is_bool($v) ? $v : $bad('"health_access" must be true or false.');
    }

    /** What else in the database names this account, in words; empty when it can go. */
    private function attached(int $id): array
    {
        $found = [];
        foreach (Schema::getTables() as $table) {
            $name = $table['name'];
            if (in_array($name, self::GOES_WITH, true)) {
                continue;
            }
            foreach (Schema::getForeignKeys($name) as $fk) {
                if ($fk['foreign_table'] !== 'users' || count($fk['columns']) !== 1) {
                    continue;
                }
                if (DB::table($name)->where($fk['columns'][0], $id)->exists()) {
                    $found[] = self::TABLE_WORDS[$name] ?? str_replace('_', ' ', $name);
                }
            }
        }

        return array_values(array_unique($found));
    }

    private function keepsAManager(array $staff, array $want): void
    {
        $after = collect($staff)->keyBy('id')->map(fn ($s) => ['roles' => $s['roles'], 'archived' => $s['archived']]);
        foreach ($want as $i => $w) {
            if ($w['remove'] ?? false) {
                $after->forget($w['id']);

                continue;
            }
            $key = $w['id'] ?? 'new'.$i;
            $base = $after[$key] ?? ['roles' => [], 'archived' => false];
            $after[$key] = ['roles' => $w['roles'] ?? $base['roles'], 'archived' => $w['archived'] ?? $base['archived']];
        }
        $before = collect($staff)->contains(fn ($s) => ! $s['archived'] && array_intersect($s['roles'], self::MANAGERS));
        $still = $after->contains(fn ($s) => ! $s['archived'] && array_intersect($s['roles'], self::MANAGERS));
        if ($before && ! $still) {
            throw new InvalidArgumentException('This would leave no active headmaster or admin, and nobody to manage the school. Keep at least one.');
        }
    }

    // ---- Apply ----------------------------------------------------------------------

    /** @return array{receipt: OperationReceipt, new: list<array{id: int, name: string}>} */
    public function apply(array $file, string $digest, ?string $actor = null, ?string $approval = null): array
    {
        $effect = $this->preview($file);
        if (! hash_equals($effect['digest'], $digest)) {
            throw new RuntimeException('The staff are not what the preview showed (digest differs). Preview again.');
        }
        $want = $this->normalise($file, json_decode(json_encode($this->export()), true));
        $statusIds = StaffStatus::pluck('id', 'label')->all();

        return DB::transaction(function () use ($want, $statusIds, $effect, $actor, $approval) {
            $new = [];
            foreach ($want as $w) {
                if ($w['remove'] ?? false) {
                    User::findOrFail($w['id'])->delete();

                    continue;
                }
                if ($w['id'] === null) {
                    // No password anyone knows: they set their own PIN at school.
                    $user = User::create([
                        'first_name' => $w['first'],
                        'last_name' => $w['last'],
                        'password' => bcrypt(Str::random(40)),
                        'uses_pin' => true,
                        'sign_in_pending' => true,
                    ]);
                    $new[] = ['id' => $user->id, 'name' => "{$w['first']} {$w['last']}"];
                } else {
                    $user = User::findOrFail($w['id']);
                }
                $this->write($user, $w, $statusIds);
            }

            $receipt = OperationReceipt::create([
                'operation' => self::OPERATION,
                'digest' => $effect['digest'],
                'effect' => $effect + ['new' => $new],
                'actor' => $actor,
                'approval' => $approval,
            ]);

            return ['receipt' => $receipt, 'new' => $new];
        });
    }

    private function write(User $user, array $w, array $statusIds): void
    {
        foreach (['first' => 'first_name', 'last' => 'last_name', 'email' => 'email'] as $f => $col) {
            if (array_key_exists($f, $w)) {
                $user->{$col} = $w[$f];
            }
        }
        if (array_key_exists('archived', $w)) {
            // Not fillable on User: set it directly.
            $user->archived = $w['archived'];
        }
        $user->save();

        if (isset($w['roles'])) {
            $user->syncRoles($w['roles']);
        }
        if (array_key_exists('health_access', $w) && $w['health_access'] !== 'role') {
            $w['health_access'] ? $user->givePermissionTo(self::HEALTH) : $user->revokePermissionTo(self::HEALTH);
        }

        $staff = [];
        foreach (['status' => 'staff_status_id', 'prn' => 'prn', 'tin' => 'tin', 'appointed' => 'appointed_on', 'confirmed' => 'confirmed_on'] as $f => $col) {
            if (array_key_exists($f, $w)) {
                $staff[$col] = $f === 'status' ? ($w[$f] === null ? null : $statusIds[$w[$f]]) : $w[$f];
            }
        }
        if ($staff) {
            $user->staffProfile()->updateOrCreate([], $staff);
        }
        $profile = [];
        foreach (['gender' => 'gender', 'phone' => 'primary_phone'] as $f => $col) {
            if (array_key_exists($f, $w)) {
                $profile[$col] = $w[$f];
            }
        }
        if ($profile) {
            $user->profile()->updateOrCreate([], $profile);
        }
    }
}
