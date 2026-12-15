<?php

namespace App\Console\Commands;

use App\Operations\StaffAccounts;
use App\Support\Server;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

/**
 * The staff accounts as one file (see App\Operations\StaffAccounts):
 *
 *   kubo:staff > staff.json                        the staff now: names, roles, archived, health access, staff list
 *   kubo:staff staff.json                          preview every change, with a digest; writes nothing
 *   kubo:staff staff.json --apply --digest=…       apply exactly that preview, with a receipt
 *
 * --json prints the preview or the result as one JSON object. The text preview ends
 * in `digest: …`, the line `kubo` reads. No password or PIN is set or shown here: a
 * new account sets its own PIN at school.
 */
class StaffAccountsCommand extends Command
{
    protected $signature = 'kubo:staff
        {file? : A staff file: start from what kubo:staff prints}
        {--apply : Apply the change; needs --digest from the preview}
        {--digest= : The digest the preview printed}
        {--by= : Who applies it, kept on the receipt}
        {--approval= : The approval this apply carries out, kept on the receipt}
        {--json : Print JSON}';

    protected $description = 'Print the staff accounts (names, roles, archived, health access, staff list), or preview and apply a changed file. Never a password.';

    public function handle(): int
    {
        try {
            $staff = new StaffAccounts;
            $path = $this->argument('file');
            if ($path === null) {
                $this->line(json_encode($staff->export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

                return self::SUCCESS;
            }
            $raw = @file_get_contents($path);
            $file = $raw === false ? null : json_decode($raw, true);
            if (! is_array($file)) {
                throw new InvalidArgumentException('Cannot read the staff file as JSON.');
            }

            if (! $this->option('apply')) {
                $effect = $staff->preview($file);
                if ($this->option('json')) {
                    return $this->json(['preview' => $effect + ['server' => Server::name()]]);
                }
                $this->line('The staff accounts:');
                foreach ($effect['changes'] as $change) {
                    $this->line("  {$change}");
                }
                if (! $effect['changes']) {
                    $this->line('  They are like this already; applying changes nothing.');
                }
                $this->line('server: '.Server::name());
                $this->line("digest: {$effect['digest']}");

                return self::SUCCESS;
            }

            $digest = (string) $this->option('digest');
            if ($digest === '') {
                throw new InvalidArgumentException('--apply needs --digest from the preview.');
            }
            $result = $staff->apply($file, $digest, $this->option('by') ?: null, $this->option('approval') ?: null);
            $receipt = $result['receipt'];
            $n = count($receipt->effect['changes']);
            if ($this->option('json')) {
                return $this->json(['applied' => true, 'receipt' => $receipt->id, 'changes' => $receipt->effect['changes'], 'new' => $result['new']]);
            }
            $this->line('Applied: '.($n === 1 ? '1 change' : "{$n} changes").". Receipt {$receipt->id}.");
            if ($result['new']) {
                $this->line('New accounts sign in once they have set a PIN at school (Users, Set up sign-in): '
                    .implode(', ', array_column($result['new'], 'name')).'.');
            }

            return self::SUCCESS;
        } catch (InvalidArgumentException|RuntimeException $e) {
            if ($this->option('json')) {
                $this->line(json_encode(['command' => 'staff', 'ok' => false, 'error' => $e->getMessage(), 'exit' => 1], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            } else {
                $this->error($e->getMessage());
            }

            return self::FAILURE;
        }
    }

    private function json(array $data): int
    {
        $this->line(json_encode(['command' => 'staff', 'ok' => true] + $data + ['exit' => 0], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
