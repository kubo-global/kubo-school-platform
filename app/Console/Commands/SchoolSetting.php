<?php

namespace App\Console\Commands;

use App\Operations\SchoolSettings;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

/**
 * Read or change a school setting from the machine, in two steps:
 *
 *   kubo:setting                                   list the settings and their values
 *   kubo:setting term_mark exam                    preview: from, to, digest; writes nothing
 *   kubo:setting term_mark exam --apply --digest=… apply exactly that preview, leave a receipt
 *
 * --json prints the same as one JSON object, for tools that drive this command.
 */
class SchoolSetting extends Command
{
    protected $signature = 'kubo:setting
        {key? : The setting, e.g. term_mark}
        {value? : The new value, e.g. exam}
        {--apply : Apply the change; needs --digest from the preview}
        {--digest= : The digest the preview printed}
        {--by= : Who applies it, kept on the receipt}
        {--approval= : The approval this apply carries out (e.g. a Bextrust ask), kept on the receipt}
        {--json : Print JSON}';

    protected $description = 'List, preview or apply a school setting (preview first, then apply with its digest).';

    public function handle(): int
    {
        try {
            $settings = SchoolSettings::forSchool();
            $key = $this->argument('key');
            $value = $this->argument('value');

            if ($key === null) {
                return $this->list($settings);
            }
            if ($value === null) {
                throw new InvalidArgumentException("Give a value for {$key}.");
            }
            if (! $this->option('apply')) {
                return $this->preview($settings->preview($key, $value));
            }

            $digest = (string) $this->option('digest');
            if ($digest === '') {
                throw new InvalidArgumentException('--apply needs --digest from the preview.');
            }
            $receipt = $settings->apply($key, $value, $digest, $this->option('by') ?: null, $this->option('approval') ?: null);

            return $this->out([
                'applied' => true,
                'receipt' => $receipt->id,
                'effect' => $receipt->effect,
            ], "Applied: {$key} is now {$value}".($receipt->effect['changes'] ? '' : ' (it already was)').". Receipt {$receipt->id}.");
        } catch (InvalidArgumentException|RuntimeException $e) {
            if ($this->option('json')) {
                $this->line(json_encode(['error' => $e->getMessage()]));
            } else {
                $this->error($e->getMessage());
            }

            return self::FAILURE;
        }
    }

    private function list(SchoolSettings $settings): int
    {
        $current = $settings->current();
        if ($this->option('json')) {
            $this->line(json_encode(['settings' => $current]));

            return self::SUCCESS;
        }
        $rows = [];
        foreach (SchoolSettings::CATALOG as $key => $spec) {
            $rows[] = [$key, $current[$key], SchoolSettings::allowed($key), $spec['about']];
        }
        $this->table(['Setting', 'Now', 'Allowed', 'Meaning'], $rows);

        return self::SUCCESS;
    }

    private function preview(array $effect): int
    {
        $text = $effect['changes']
            ? "{$effect['key']}: {$effect['from']} -> {$effect['to']}"
            : "{$effect['key']} is already {$effect['to']}; applying changes nothing.";

        return $this->out(['preview' => $effect], $text."\nserver: {$effect['server']}\ndigest: {$effect['digest']}");
    }

    private function out(array $json, string $text): int
    {
        $this->line($this->option('json') ? json_encode($json, JSON_UNESCAPED_SLASHES) : $text);

        return self::SUCCESS;
    }
}
