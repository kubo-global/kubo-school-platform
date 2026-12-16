<?php

namespace App\Console\Commands;

use App\Operations\RolePermissions;
use App\Support\Server;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

/**
 * What each role may do, as one file (see App\Operations\RolePermissions):
 *
 *   kubo:roles > roles.json                                    each role with its permissions
 *   kubo:roles roles.json                                      preview every change, with a digest; writes nothing
 *   kubo:roles roles.json --apply --digest=… --approval=…      apply exactly that preview, with a receipt
 *
 * This is the key to every other permission, so an apply always needs an
 * approval, and a change that leaves nobody at school able to open the
 * Permissions tab is refused. --json prints the preview or the result as one
 * JSON object. The text preview ends in `digest: …`, the line `kubo` reads.
 */
class RolesCommand extends Command
{
    protected $signature = 'kubo:roles
        {file? : A roles file: start from what kubo:roles prints}
        {--apply : Apply the change; needs --digest from the preview and --approval}
        {--digest= : The digest the preview printed}
        {--by= : Who applies it, kept on the receipt}
        {--approval= : The approval this apply carries out, kept on the receipt; required}
        {--json : Print JSON}';

    protected $description = 'Print what each role may do, or preview and apply a changed file (always with an approval).';

    public function handle(RolePermissions $roles): int
    {
        try {
            $path = $this->argument('file');
            if ($path === null) {
                $this->line(json_encode($roles->export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

                return self::SUCCESS;
            }

            $raw = @file_get_contents($path);
            $file = $raw === false ? null : json_decode($raw, true);
            if (! is_array($file)) {
                throw new InvalidArgumentException('Cannot read the roles file as JSON.');
            }
            if (! $this->option('apply')) {
                $effect = $roles->preview($file);
                if ($this->option('json')) {
                    return $this->json(['preview' => $effect + ['server' => Server::name()]]);
                }
                $this->line('What each role may do:');
                foreach ($effect['changes'] as $change) {
                    $this->line("  {$change}");
                }
                if (! $effect['changes']) {
                    $this->line('  It is like this already; applying changes nothing.');
                } else {
                    $this->line('  Applying it needs an approval.');
                }
                $this->line('server: '.Server::name());
                $this->line("digest: {$effect['digest']}");

                return self::SUCCESS;
            }

            $digest = (string) $this->option('digest');
            if ($digest === '') {
                throw new InvalidArgumentException('--apply needs --digest from the preview.');
            }
            $receipt = $roles->apply($file, $digest, $this->option('by') ?: null, $this->option('approval') ?: null);
            $n = count($receipt->effect['changes']);
            if ($this->option('json')) {
                return $this->json(['applied' => true, 'receipt' => $receipt->id, 'changes' => $receipt->effect['changes']]);
            }
            $this->line('Applied: '.($n === 1 ? '1 change' : "{$n} changes").". Receipt {$receipt->id}.");

            return self::SUCCESS;
        } catch (InvalidArgumentException|RuntimeException $e) {
            if ($this->option('json')) {
                $this->line(json_encode(['command' => 'roles', 'ok' => false, 'error' => $e->getMessage(), 'exit' => 1], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            } else {
                $this->error($e->getMessage());
            }

            return self::FAILURE;
        }
    }

    private function json(array $data): int
    {
        $this->line(json_encode(['command' => 'roles', 'ok' => true] + $data + ['exit' => 0], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
