<?php

namespace App\Console\Commands;

use App\Operations\SchoolRollover;
use App\Support\Server;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

/**
 * The end of a school year as one file (see App\Operations\SchoolRollover):
 *
 *   kubo:rollover > rollover.json                    a proposal: next year's dates and terms, every class one grade up
 *   kubo:rollover rollover.json                      preview: the new year, its classes, and per class where its pupils go (counts, no names)
 *   kubo:rollover rollover.json --apply --digest=…   apply exactly that preview, with a receipt
 *
 * --json prints the preview or the result as one JSON object. The text preview ends
 * in `digest: …`, the line `kubo` reads.
 */
class SchoolRolloverCommand extends Command
{
    protected $signature = 'kubo:rollover
        {file? : A rollover file: start from what kubo:rollover prints}
        {--apply : Apply the rollover; needs --digest from the preview}
        {--digest= : The digest the preview printed}
        {--by= : Who applies it, kept on the receipt}
        {--approval= : The approval this apply carries out, kept on the receipt}
        {--json : Print JSON}';

    protected $description = 'Print a proposal for the next school year, or preview and apply one: the new year, its classes, and where the pupils of each class go (counts, never names).';

    public function handle(): int
    {
        try {
            $rollover = new SchoolRollover;
            $path = $this->argument('file');
            if ($path === null) {
                $this->line(json_encode($rollover->export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

                return self::SUCCESS;
            }
            $raw = @file_get_contents($path);
            $file = $raw === false ? null : json_decode($raw, true);
            if (! is_array($file)) {
                throw new InvalidArgumentException('Cannot read the rollover file as JSON.');
            }

            if (! $this->option('apply')) {
                $effect = $rollover->preview($file);
                if ($this->option('json')) {
                    return $this->json(['preview' => $effect + ['server' => Server::name()]]);
                }
                $this->line("From {$effect['from']} to {$effect['year']}:");
                foreach ($effect['changes'] as $change) {
                    $this->line("  {$change}");
                }
                if (! $effect['changes']) {
                    $this->line('  Done already; applying changes nothing.');
                }
                $this->line('server: '.Server::name());
                $this->line("digest: {$effect['digest']}");

                return self::SUCCESS;
            }

            $digest = (string) $this->option('digest');
            if ($digest === '') {
                throw new InvalidArgumentException('--apply needs --digest from the preview.');
            }
            $receipt = $rollover->apply($file, $digest, $this->option('by') ?: null, $this->option('approval') ?: null);
            $c = $receipt->effect['counts'];
            if ($this->option('json')) {
                return $this->json(['applied' => true, 'receipt' => $receipt->id, 'year' => $receipt->effect['year'], 'counts' => $c]);
            }
            $this->line("Applied: {$receipt->effect['year']} is ready, {$c['move']} moved up, {$c['repeat']} repeat, {$c['leave']} left the school. Receipt {$receipt->id}.");
            $this->line("New pupils go in with kubo:import --year=\"{$receipt->effect['year']}\".");

            return self::SUCCESS;
        } catch (InvalidArgumentException|RuntimeException $e) {
            if ($this->option('json')) {
                $this->line(json_encode(['command' => 'rollover', 'ok' => false, 'error' => $e->getMessage(), 'exit' => 1], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            } else {
                $this->error($e->getMessage());
            }

            return self::FAILURE;
        }
    }

    private function json(array $data): int
    {
        $this->line(json_encode(['command' => 'rollover', 'ok' => true] + $data + ['exit' => 0], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
