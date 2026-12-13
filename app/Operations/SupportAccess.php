<?php

namespace App\Operations;

use App\Models\OperationReceipt;
use App\Models\User;
use App\Support\Server;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Permission\Models\Role;

/**
 * Giving KUBO Support access as a named operation: preview, then apply.
 *
 * The preview says what the access is (the account, how long the link holds)
 * with a digest. The digest covers this server and how many times access was
 * given before, so a yes is good for one link on one school's server: once it
 * is used, the next preview has another digest. Every grant leaves a receipt.
 */
class SupportAccess
{
    public const OPERATION = 'support.access';

    public static function preview(int $minutes): array
    {
        $user = self::account();
        $effect = [
            'operation' => self::OPERATION,
            'server' => Server::name(),
            'account' => $user && ! $user->archived && $user->hasRole('system_admin') ? 'existing' : 'new',
            'minutes' => max(1, $minutes),
            'granted_before' => OperationReceipt::where('operation', self::OPERATION)->count(),
        ];
        $effect['digest'] = hash('sha256', json_encode($effect, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $effect;
    }

    /**
     * Give the access a preview showed, and return the signed path. Without a
     * digest it is given as it is now (someone on the server itself).
     *
     * @return array{path: string, receipt: OperationReceipt}
     */
    public static function grant(int $minutes, ?string $digest = null, ?string $actor = null, ?string $approval = null): array
    {
        return DB::transaction(function () use ($minutes, $digest, $actor, $approval) {
            $effect = self::preview($minutes);
            if ($digest !== null && ! hash_equals($effect['digest'], $digest)) {
                throw new RuntimeException('This is not the access the preview showed (digest differs), or it was given already. Preview again.');
            }

            // Roles normally exist post-install; seed defensively so this never fails cold.
            if (! Role::where('name', 'system_admin')->where('guard_name', 'web')->exists()) {
                Artisan::call('db:seed', ['--class' => RolesAndPermissionsSeeder::class, '--force' => true]);
            }

            // Created on demand (not a standing account until a technician needs it),
            // and visible in Users afterwards so the school can see and remove it.
            $user = User::firstOrCreate(
                ['first_name' => 'KUBO', 'last_name' => 'Support'],
                ['password' => bcrypt(Str::random(40)), 'archived' => false],
            );
            $user->update(['archived' => false]);
            // system_admin keeps it off the login list; admin gives a working dashboard
            // and the user/settings access a technician needs.
            $user->syncRoles(['system_admin', 'admin']);

            $receipt = OperationReceipt::create([
                'operation' => self::OPERATION,
                'digest' => $effect['digest'],
                'effect' => $effect,
                'actor' => $actor,
                'approval' => $approval,
            ]);

            $path = URL::temporarySignedRoute('support.login', now()->addMinutes($effect['minutes']), ['user' => $user->id], absolute: false);

            return ['path' => $path, 'receipt' => $receipt];
        });
    }

    private static function account(): ?User
    {
        return User::where('first_name', 'KUBO')->where('last_name', 'Support')->first();
    }
}
