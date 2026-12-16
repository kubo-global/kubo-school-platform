<?php

namespace App\Console\Commands;

use App\Operations\CurriculumInstall;
use App\Support\Server;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

/**
 * A bundled curriculum, installed as Settings installs it (see App\Operations\CurriculumInstall):
 *
 *   kubo:curriculum                                   the bundled curricula and how far each is installed
 *   kubo:curriculum gambia-mathematics                preview the install in counts, with a digest
 *   kubo:curriculum gambia-mathematics --apply --digest=…
 *
 * --json prints the list, the preview or the result as one JSON object. The text
 * preview ends in `digest: …`, the line `kubo` reads.
 */
class CurriculumCommand extends Command
{
    protected $signature = 'kubo:curriculum
        {curriculum? : A bundled curriculum, e.g. gambia-mathematics}
        {--apply : Install it; needs --digest from the preview}
        {--digest= : The digest the preview printed}
        {--by= : Who applies it, kept on the receipt}
        {--approval= : The approval this apply carries out, kept on the receipt}
        {--json : Print JSON}';

    protected $description = 'List the bundled curricula, or preview and install one (skills, prerequisites, Kolibri content) with a receipt.';

    public function handle(CurriculumInstall $curricula): int
    {
        try {
            $slug = $this->argument('curriculum');
            if ($slug === null) {
                $list = $curricula->available();
                if ($this->option('json')) {
                    return $this->json(['curricula' => (object) $list]);
                }
                foreach ($list as $s => $c) {
                    $this->line(sprintf('%-24s %s, %s: %d skills, %d content items; %s', $s, $c['name'], $c['subject'], $c['skills'], $c['maps'],
                        ['installed' => 'installed', 'partial' => 'partly installed', 'none' => 'not installed'][$c['state']] ?? $c['state']));
                }
                if (! $list) {
                    $this->line('No bundled curricula.');
                }

                return self::SUCCESS;
            }

            if (! $this->option('apply')) {
                $effect = $curricula->preview($slug);
                if ($this->option('json')) {
                    return $this->json(['preview' => $effect + ['server' => Server::name()]]);
                }
                $this->line("Installing {$effect['name']}:");
                foreach ($effect['changes'] as $change) {
                    $this->line("  {$change}");
                }
                if (! $effect['changes']) {
                    $this->line('  It is installed as it is; applying changes nothing.');
                }
                $this->line('server: '.Server::name());
                $this->line("digest: {$effect['digest']}");

                return self::SUCCESS;
            }

            $digest = (string) $this->option('digest');
            if ($digest === '') {
                throw new InvalidArgumentException('--apply needs --digest from the preview.');
            }
            $receipt = $curricula->apply($slug, $digest, $this->option('by') ?: null, $this->option('approval') ?: null);
            if ($this->option('json')) {
                return $this->json(['applied' => true, 'receipt' => $receipt->id, 'counts' => $receipt->effect['counts']]);
            }
            $this->line("Installed {$receipt->effect['name']}. Receipt {$receipt->id}.");
            $this->line('Pupils see its content once the channel is imported into Kolibri (php artisan kolibri:check-content).');

            return self::SUCCESS;
        } catch (InvalidArgumentException|RuntimeException $e) {
            if ($this->option('json')) {
                $this->line(json_encode(['command' => 'curriculum', 'ok' => false, 'error' => $e->getMessage(), 'exit' => 1], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            } else {
                $this->error($e->getMessage());
            }

            return self::FAILURE;
        }
    }

    private function json(array $data): int
    {
        $this->line(json_encode(['command' => 'curriculum', 'ok' => true] + $data + ['exit' => 0], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
