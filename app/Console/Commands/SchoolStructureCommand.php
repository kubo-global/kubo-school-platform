<?php

namespace App\Console\Commands;

use App\Operations\SchoolStructure;
use App\Support\Server;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

/**
 * The shape of the running school as one file (see App\Operations\SchoolStructure):
 *
 *   kubo:structure > school.json                       the shape now: grades, subjects, classes, terms, periods, modules,
 *                                                      grade bands, assessment weights, staff statuses,
 *                                                      timetable, expected teaching hours
 *   kubo:structure school.json                         preview every change, with a digest; writes nothing
 *   kubo:structure school.json --apply --digest=…      apply exactly that preview, with a receipt
 *   kubo:structure --year=2026-2027 > next.json        another school year, such as the next one after kubo:rollover
 *
 * A file works on the year it names in "year"; without --year or "year", the running year.
 * --json prints the preview or the result as one JSON object. The text preview ends
 * in `digest: …`, the line `kubo` reads.
 */
class SchoolStructureCommand extends Command
{
    protected $signature = 'kubo:structure
        {file? : A structure file: start from what kubo:structure prints}
        {--apply : Apply the change; needs --digest from the preview}
        {--digest= : The digest the preview printed}
        {--by= : Who applies it, kept on the receipt}
        {--approval= : The approval this apply carries out, kept on the receipt}
        {--year= : A school year by name; the running year when left out}
        {--json : Print JSON}';

    protected $description = 'Print the shape of the school (grades, subjects, classes, terms, periods, modules, grade bands, assessment weights, staff statuses, timetable, expected hours), or preview and apply a changed one.';

    public function handle(): int
    {
        try {
            $path = $this->argument('file');
            if ($path === null) {
                $structure = new SchoolStructure($this->option('year') ?: null);
                $this->line(json_encode($structure->export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

                return self::SUCCESS;
            }
            $raw = @file_get_contents($path);
            $file = $raw === false ? null : json_decode($raw, true);
            if (! is_array($file)) {
                throw new InvalidArgumentException('Cannot read the structure file as JSON.');
            }
            $structure = new SchoolStructure($this->option('year') ?: (is_string($file['year'] ?? null) ? $file['year'] : null));

            if (! $this->option('apply')) {
                $effect = $structure->preview($file);
                if ($this->option('json')) {
                    return $this->json(['preview' => $effect + ['server' => Server::name()]]);
                }
                $this->line("The structure of {$effect['year']}:");
                foreach ($effect['changes'] as $change) {
                    $this->line("  {$change}");
                }
                if (! $effect['changes']) {
                    $this->line('  It is like this already; applying changes nothing.');
                }
                $this->line('server: '.Server::name());
                $this->line("digest: {$effect['digest']}");

                return self::SUCCESS;
            }

            $digest = (string) $this->option('digest');
            if ($digest === '') {
                throw new InvalidArgumentException('--apply needs --digest from the preview.');
            }
            $receipt = $structure->apply($file, $digest, $this->option('by') ?: null, $this->option('approval') ?: null);
            $n = count($receipt->effect['changes']);
            if ($this->option('json')) {
                return $this->json(['applied' => true, 'receipt' => $receipt->id, 'changes' => $receipt->effect['changes']]);
            }
            $this->line('Applied: '.($n === 1 ? '1 change' : "{$n} changes").". Receipt {$receipt->id}.");

            return self::SUCCESS;
        } catch (InvalidArgumentException|RuntimeException $e) {
            if ($this->option('json')) {
                $this->line(json_encode(['command' => 'structure', 'ok' => false, 'error' => $e->getMessage(), 'exit' => 1], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            } else {
                $this->error($e->getMessage());
            }

            return self::FAILURE;
        }
    }

    private function json(array $data): int
    {
        $this->line(json_encode(['command' => 'structure', 'ok' => true] + $data + ['exit' => 0], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
