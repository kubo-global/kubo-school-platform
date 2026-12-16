<?php

namespace App\Console\Commands;

use App\Operations\ContentMapping;
use App\Support\Server;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

/**
 * Which Kolibri content teaches which skill (see App\Operations\ContentMapping):
 *
 *   kubo:mapping                                         subjects with skills: per grade, how many have content
 *   kubo:mapping --subject=Mathematics --grade="Grade 1" > maths-1.json   the skills, each with its content
 *   kubo:mapping --search="fractions"                    Kolibri exercises and videos with their ids; reads only
 *   kubo:mapping maths-1.json                            preview every change, with a digest
 *   kubo:mapping maths-1.json --apply --digest=…         apply exactly that preview, with a receipt
 *
 * --json prints the list, the search, the preview or the result as one JSON object.
 * The text preview ends in `digest: …`, the line `kubo` reads.
 */
class ContentMappingCommand extends Command
{
    protected $signature = 'kubo:mapping
        {file? : A mapping file: start from what --subject prints}
        {--subject= : Export the skills of this subject}
        {--grade= : With --subject: only this grade}
        {--search= : Find Kolibri exercises and videos by words}
        {--apply : Apply the change; needs --digest from the preview}
        {--digest= : The digest the preview printed}
        {--by= : Who applies it, kept on the receipt}
        {--approval= : The approval this apply carries out, kept on the receipt}
        {--json : Print JSON}';

    protected $description = 'Which Kolibri exercises and videos teach which skill: list, export a subject, search Kolibri, or preview and apply a changed file.';

    public function handle(): int
    {
        try {
            $mapping = app(ContentMapping::class);
            $path = $this->argument('file');

            if ($path === null && $this->option('search') !== null) {
                $found = $mapping->search((string) $this->option('search'));
                if ($this->option('json')) {
                    return $this->json(['results' => $found]);
                }
                foreach ($found as $r) {
                    $this->line(sprintf('%s  %-8s %s', $r['node'], $r['kind'], $r['title']));
                }
                if (! $found) {
                    $this->line('Nothing found (or Kolibri cannot be reached).');
                }

                return self::SUCCESS;
            }
            if ($path === null && $this->option('subject') !== null) {
                $this->line(json_encode($mapping->export((string) $this->option('subject'), $this->option('grade')), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

                return self::SUCCESS;
            }
            if ($path === null) {
                $rows = $mapping->overview();
                if ($this->option('json')) {
                    return $this->json(['subjects' => $rows]);
                }
                foreach ($rows as $r) {
                    $this->line(sprintf('%-20s %-12s %d skills, %d with content shown to pupils', $r['subject'], $r['grade'] ?? '', $r['skills'], $r['with_content']));
                }
                if (! $rows) {
                    $this->line('No skills yet; kubo:curriculum installs a curriculum.');
                }

                return self::SUCCESS;
            }

            $raw = @file_get_contents($path);
            $file = $raw === false ? null : json_decode($raw, true);
            if (! is_array($file)) {
                throw new InvalidArgumentException('Cannot read the mapping file as JSON.');
            }
            if (! $this->option('apply')) {
                $effect = $mapping->preview($file);
                if ($this->option('json')) {
                    return $this->json(['preview' => $effect + ['server' => Server::name()]]);
                }
                $this->line("The content of {$effect['subject']}:");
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
            $receipt = $mapping->apply($file, $digest, $this->option('by') ?: null, $this->option('approval') ?: null);
            $n = count($receipt->effect['changes']);
            if ($this->option('json')) {
                return $this->json(['applied' => true, 'receipt' => $receipt->id, 'changes' => $receipt->effect['changes']]);
            }
            $this->line('Applied: '.($n === 1 ? '1 change' : "{$n} changes").". Receipt {$receipt->id}.");

            return self::SUCCESS;
        } catch (InvalidArgumentException|RuntimeException $e) {
            if ($this->option('json')) {
                $this->line(json_encode(['command' => 'mapping', 'ok' => false, 'error' => $e->getMessage(), 'exit' => 1], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            } else {
                $this->error($e->getMessage());
            }

            return self::FAILURE;
        }
    }

    private function json(array $data): int
    {
        $this->line(json_encode(['command' => 'mapping', 'ok' => true] + $data + ['exit' => 0], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
