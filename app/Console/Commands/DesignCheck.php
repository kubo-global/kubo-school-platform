<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Symfony\Component\Finder\Finder;

/**
 * Holds the views to the design system (docs/design-system.md).
 *
 *   kubo:design-check            every rule, with its count and the worst files
 *   kubo:design-check --json     the same as JSON, for an agent
 *
 * Exit 0 when every rule is at or under its baseline and every colour pair keeps
 * its contrast, 1 when one does not. It only reads; it changes nothing.
 */
class DesignCheck extends Command
{
    protected $signature = 'kubo:design-check {--json : The result as JSON}';

    protected $description = 'Check the views against the design system: offline, contrast, and the ratchets.';

    public function handle(): int
    {
        $config = config('design');
        $rules = $this->rules($config);
        $contrast = $this->contrast($config['contrast']);

        $ok = collect($rules)->every(fn ($r) => $r['ok']) && collect($contrast)->every(fn ($c) => $c['ok']);

        if ($this->option('json')) {
            $this->line(json_encode([
                'command' => 'design-check',
                'ok' => $ok,
                'rules' => $rules,
                'contrast' => $contrast,
                'exit' => $ok ? 0 : 1,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return $ok ? self::SUCCESS : self::FAILURE;
        }

        foreach ($rules as $r) {
            $state = ! $r['ok'] ? 'over' : ($r['count'] < $r['baseline'] ? 'lower' : 'ok');
            $this->line(sprintf('  %-5s %-12s %d of at most %d', $state, $r['rule'], $r['count'], $r['baseline']));
            if (! $r['ok']) {
                $this->line('        '.$r['says']);
                foreach (array_slice($r['files'], 0, 5, true) as $file => $n) {
                    $this->line("        {$n}  {$file}");
                }
            } elseif ($state === 'lower') {
                $this->line("        Lower its baseline in config/design.php to {$r['count']}.");
            }
        }
        foreach ($contrast as $c) {
            $this->line(sprintf('  %-5s %-12s %s on %s is %.1f:1, needs %.1f:1 (%s)',
                $c['ok'] ? 'ok' : 'low', 'contrast', $c['fore'], $c['back'], $c['ratio'], $c['needs'], $c['for']));
        }
        $this->line($ok ? 'The views keep to the design system.' : 'The views break the design system.');

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    /** Count each rule's pattern over the views, per file. */
    private function rules(array $config): array
    {
        $files = [];
        foreach ((new Finder)->files()->in(base_path($config['views']))->name('*.blade.php')->sortByName() as $f) {
            $rel = str_replace('\\', '/', $f->getRelativePathname());
            if (collect($config['skip'])->contains(fn ($s) => str_starts_with($rel, $s))) {
                continue;
            }
            $files[$rel] = $f->getContents();
        }

        $out = [];
        foreach ($config['rules'] as $name => $rule) {
            $per = [];
            foreach ($files as $rel => $text) {
                if ($n = preg_match_all($rule['pattern'], $text)) {
                    $per[$rel] = $n;
                }
            }
            arsort($per);
            $count = array_sum($per);
            $out[] = [
                'rule' => $name,
                'says' => $rule['says'],
                'count' => $count,
                'baseline' => $rule['baseline'],
                'ok' => $count <= $rule['baseline'],
                'files' => $per,
            ];
        }

        return $out;
    }

    /** The contrast of each pair, from the hex colours in app.css's @theme. */
    private function contrast(array $pairs): array
    {
        $css = file_get_contents(resource_path('css/app.css'));
        preg_match_all('~--color-([\w-]+):\s*(#[0-9a-fA-F]{6})~', $css, $m, PREG_SET_ORDER);
        $colours = ['white' => '#ffffff', 'black' => '#000000'];
        foreach ($m as [, $name, $hex]) {
            $colours[$name] = $hex;
        }

        return array_map(function ($pair) use ($colours) {
            [$fore, $back, $needs, $for] = $pair;
            $ratio = isset($colours[$fore], $colours[$back]) ? self::ratio($colours[$fore], $colours[$back]) : 0.0;

            return [
                'fore' => $fore, 'back' => $back, 'for' => $for,
                'ratio' => round($ratio, 2), 'needs' => $needs, 'ok' => $ratio >= $needs,
            ];
        }, $pairs);
    }

    /** WCAG 2 contrast ratio of two #rrggbb colours. */
    public static function ratio(string $a, string $b): float
    {
        $l = function (string $hex) {
            $c = array_map(fn ($i) => hexdec(substr($hex, $i, 2)) / 255, [1, 3, 5]);
            $c = array_map(fn ($v) => $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, $c);

            return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
        };
        [$hi, $lo] = [max($l($a), $l($b)), min($l($a), $l($b))];

        return ($hi + 0.05) / ($lo + 0.05);
    }
}
