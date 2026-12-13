<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Operations\SupportAccess as Operation;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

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
 *
 * `--preview` shows the access with a digest, and `--apply --digest=…` gives
 * exactly that, once (see App\Operations\SupportAccess), so someone can approve
 * it before it is given. Every grant leaves a receipt.
 */
class SupportAccess extends Command
{
    protected $signature = 'kubo:support
        {--minutes=15 : How long the sign-in link stays valid}
        {--path : Print only the signed path, for a caller that adds the web address}
        {--remove : Remove the KUBO Support account (when the work is done)}
        {--preview : Show the access it would give, with a digest; gives nothing}
        {--apply : Give the access; needs --digest from the preview}
        {--digest= : The digest the preview printed}
        {--by= : Who gives it, kept on the receipt}
        {--approval= : The approval this apply carries out (e.g. a Bextrust ask), kept on the receipt}';

    protected $description = 'Print a time-limited sign-in link for KUBO Support (run on the machine while servicing).';

    public function handle(): int
    {
        if ($this->option('remove')) {
            return $this->remove();
        }

        $minutes = max(1, (int) $this->option('minutes'));

        if ($this->option('preview')) {
            $e = Operation::preview($minutes);
            $this->line(($e['account'] === 'new' ? 'A new KUBO Support account' : 'The KUBO Support account')
                ." (system admin and admin), with a sign-in link valid {$e['minutes']} minutes.");
            $this->line('It can see and change everything in KUBO for this school until it is removed.');
            $this->line("server: {$e['server']}");
            $this->line("digest: {$e['digest']}");

            return self::SUCCESS;
        }

        $digest = null;
        if ($this->option('apply')) {
            $digest = (string) $this->option('digest');
            if ($digest === '') {
                $this->error('--apply needs --digest from the preview.');

                return self::FAILURE;
            }
        }

        try {
            $path = Operation::grant($minutes, $digest, $this->option('by') ?: null, $this->option('approval') ?: null)['path'];
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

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
