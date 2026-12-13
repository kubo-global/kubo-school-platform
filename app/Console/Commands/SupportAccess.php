<?php

namespace App\Console\Commands;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * Servicing access. Run on the school's machine (physical or SSH), this prints a
 * short-lived, signed sign-in link for a hidden "KUBO Support" account so a
 * technician can get in. There is no standing password on the login screen: the
 * only way in is to run this command on the box, and the link is signed with this
 * install's APP_KEY (so it works for this deployment only) and expires.
 *
 * The signature covers the path and the expiry, not the web address: a school is
 * reached under more than one address (on the LAN, over Ziti), and the link has to
 * work under the one the technician opens. `--path` prints only that part, for
 * `kubo support` to put the school's address in front. `--remove` takes the
 * account away again when the work is done.
 */
class SupportAccess extends Command
{
    protected $signature = 'kubo:support
        {--minutes=15 : How long the sign-in link stays valid}
        {--path : Print only the signed path, for a caller that adds the web address}
        {--remove : Remove the KUBO Support account (when the work is done)}';

    protected $description = 'Print a time-limited sign-in link for KUBO Support (run on the machine while servicing).';

    public function handle(): int
    {
        if ($this->option('remove')) {
            return $this->remove();
        }

        // Roles normally exist post-install; seed defensively so this never fails cold.
        if (! Role::where('name', 'system_admin')->where('guard_name', 'web')->exists()) {
            $this->callSilently('db:seed', ['--class' => RolesAndPermissionsSeeder::class, '--force' => true]);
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

        $minutes = max(1, (int) $this->option('minutes'));
        $path = URL::temporarySignedRoute('support.login', now()->addMinutes($minutes), ['user' => $user->id], absolute: false);

        if ($this->option('path')) {
            $this->line($path);

            return self::SUCCESS;
        }

        $this->newLine();
        $this->info("KUBO Support sign-in link (valid {$minutes} min):");
        $this->line(url($path));
        $this->newLine();
        $this->comment('Open it in a browser on this machine or the school LAN. When you are done: php artisan kubo:support --remove');

        return self::SUCCESS;
    }

    private function remove(): int
    {
        $user = User::where('first_name', 'KUBO')->where('last_name', 'Support')->first();
        if ($user === null) {
            $this->line('There is no KUBO Support account here. Nothing to remove.');

            return self::SUCCESS;
        }

        try {
            DB::transaction(function () use ($user) {
                $user->syncRoles([]);
                $user->delete();
            });
            $this->info('KUBO Support account removed.');
        } catch (QueryException) {
            // It left something behind that points at it (a backup it ran, a
            // register it took): the record stays, the account is closed. Without
            // the system_admin role no signed link signs it in, and the password
            // is a new random one nobody knows.
            $user->syncRoles([]);
            $user->forceFill([
                'archived' => true,
                'password' => bcrypt(Str::random(40)),
                'remember_token' => Str::random(60),
            ])->save();
            $this->info('KUBO Support account closed. It is kept, archived and without access, because records it made point to it.');
        }

        return self::SUCCESS;
    }
}
