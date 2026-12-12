<?php

namespace App\Console\Commands;

use App\Operations\SchoolReadiness;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * What this school still lacks before KUBO can do its work there.
 *
 *   kubo:readiness                                    the list: done, and still to do
 *   kubo:readiness --open=year.dates --note="..."     write down something not known yet
 *   kubo:readiness --confirm=year.dates               it is settled
 */
class SchoolReadinessCommand extends Command
{
    protected $signature = 'kubo:readiness
        {--open= : Write down a gap under this key, e.g. year.dates}
        {--note= : What is not known yet (with --open)}
        {--confirm= : Mark this gap as settled}
        {--by= : Who does it, kept on the receipt}
        {--json : The list as JSON}';

    protected $description = 'What this school still lacks (counts and class names only), and gaps to open or confirm.';

    public function handle(): int
    {
        try {
            $by = $this->option('by') ?: null;
            if ($key = $this->option('open')) {
                $r = SchoolReadiness::open($key, (string) $this->option('note'), $by);
                $this->line("Written down: {$key}. Receipt {$r->id}.");
            } elseif ($key = $this->option('confirm')) {
                $r = SchoolReadiness::confirm($key, $by);
                $this->line("Settled: {$key}. Receipt {$r->id}.");
            }
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $items = SchoolReadiness::check();
        if ($this->option('json')) {
            $this->line(json_encode($items, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $open = array_filter($items, fn ($i) => ! $i['ok']);
        foreach (array_filter($items, fn ($i) => $i['ok']) as $i) {
            $this->line("  ok    {$i['says']}");
        }
        foreach ($open as $i) {
            $this->line("  todo  {$i['says']}");
            if ($i['todo'] !== '') {
                $this->line("        {$i['todo']}");
            }
        }
        $this->line($open ? count($open).' still to do.' : 'Nothing left to do.');

        return self::SUCCESS;
    }
}
