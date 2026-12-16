<?php

namespace App\Console\Commands;

use App\Support\SchoolUsage;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * How much this school uses KUBO, from when its records were saved:
 *
 *   kubo:usage               week by week, and per class, the last 4 weeks
 *   kubo:usage --weeks=8     a longer stretch
 *   kubo:usage --brief       one line, for a list of schools
 *
 * Counts and class names only, never a pupil. Reading changes nothing.
 */
class UsageCommand extends Command
{
    protected $signature = 'kubo:usage
        {--weeks=4 : How many weeks back, this week included}
        {--brief : One line: this week and the whole stretch}
        {--json : Print JSON}';

    protected $description = 'How much this school uses KUBO: marks, registers, lesson plans, remarks and health records per week and per class (counts only).';

    public function handle(SchoolUsage $usage): int
    {
        $weeks = (int) $this->option('weeks');
        if ($weeks < 1 || $weeks > 52 || (string) $weeks !== (string) $this->option('weeks')) {
            $msg = '--weeks is a number of weeks from 1 to 52.';
            if ($this->option('json')) {
                $this->line(json_encode(['command' => 'usage', 'ok' => false, 'error' => $msg, 'exit' => 2]));
            } else {
                $this->error($msg);
            }

            return 2;
        }

        $u = $usage->measure($weeks);
        if ($this->option('json')) {
            $this->line(json_encode(['command' => 'usage', 'ok' => true] + $u + ['exit' => 0], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }
        if ($this->option('brief')) {
            $this->line($this->brief($u));

            return self::SUCCESS;
        }

        $when = fn ($d) => Carbon::parse($d)->format('j M');
        $this->line(($u['school'] ?? 'This school').', '.($u['year'] ?? 'no school year').($u['term'] ? ", {$u['term']}" : '').'.');
        $this->line("Week by week, from Monday {$when($u['from'])} to today:");
        $this->line('');
        $this->line(str_pad('', 22).implode('', array_map(fn ($w) => str_pad($when($w['from']), 9, ' ', STR_PAD_LEFT), $u['weeks'])));
        foreach (SchoolUsage::ROWS as $key => $label) {
            $this->line('  '.str_pad($label, 20).implode('', array_map(fn ($w) => str_pad((string) $w[$key], 9, ' ', STR_PAD_LEFT), $u['weeks'])));
        }

        $this->line('');
        if (! $u['classes']) {
            $this->line('No classes in this year.');
        } else {
            $n = count($u['weeks']);
            $this->line("Per class, the last {$n} ".($n === 1 ? 'week' : 'weeks').($u['term'] ? ", and the marks still empty in {$u['term']}" : '').':');
            $this->line('');
            $width = max(array_map(fn ($c) => mb_strlen($c['class']), $u['classes'])) + 2;
            $day = fn ($d) => $d === null ? 'never' : Carbon::parse($d)->format('j M');
            $cols = ['pupils' => 7, 'marks' => 7, 'last mark' => 11, 'registers' => 11, 'last register' => 15, 'lesson plans' => 14] + ($u['term'] ? ['empty' => 7] : []);
            $this->line('  '.str_pad('', $width).implode('', array_map(fn ($h, $w) => str_pad($h, $w, ' ', STR_PAD_LEFT), array_keys($cols), $cols)));
            foreach ($u['classes'] as $c) {
                $off = ! $c['marks_in_kubo'] && $c['marks'] === 0;
                $cells = [$c['pupils'], $off ? '-' : $c['marks'], $off ? '-' : $day($c['last_mark']), $c['registers'], $day($c['last_register']), $c['lesson_plans']];
                if ($u['term']) {
                    $cells[] = $c['empty_marks'] ?? '-';
                }
                $this->line('  '.str_pad($c['class'], $width).implode('', array_map(fn ($v, $w) => str_pad((string) $v, $w, ' ', STR_PAD_LEFT), $cells, array_values($cols))));
            }
            if ($u['quiet'] || $u['marks_outside']) {
                $this->line('');
            }
            if ($u['quiet']) {
                $this->line("Nothing entered in {$n} ".($n === 1 ? 'week' : 'weeks').': '.implode(', ', $u['quiet']).'.');
            }
            if ($u['marks_outside']) {
                $this->line('Marks kept outside KUBO: '.implode(', ', $u['marks_outside']).'.');
            }
        }
        $this->line('');
        $this->line('Counts from when records were saved. KUBO does not record sign-ins, and a mark does not say who entered it.');

        return self::SUCCESS;
    }

    private function brief(array $u): string
    {
        $now = end($u['weeks']);
        $sum = fn ($key) => array_sum(array_column($u['weeks'], $key));
        $n = count($u['weeks']);

        return sprintf(
            'this week %d marks, %d registers; last %d weeks %d marks, %d registers, %d lesson plans; last entry %s',
            $now['marks'], $now['registers'], $n, $sum('marks'), $sum('registers'), $sum('lesson_plans'), $u['last_entry'] ?? 'never',
        );
    }
}
