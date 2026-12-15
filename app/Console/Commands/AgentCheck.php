<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Holds KUBO to config/agents.php: everything a person can change in the web
 * pages, an agent can change by command too, unless the map says why only a
 * person does it.
 *
 *   kubo:agent-check            every action and what it maps to, then what is wrong
 *   kubo:agent-check --json     the same as JSON, for an agent
 *
 * Exit 0 when every changing route and Livewire screen is on the map, every
 * command it names exists, no entry is left over and the todo list is within its
 * baseline; 1 otherwise. It only reads; it changes nothing.
 */
class AgentCheck extends Command
{
    protected $signature = 'kubo:agent-check {--json : The result as JSON}';

    protected $description = 'Check that what the web pages change can be done by command, or says why a person does it.';

    private const KINDS = ['command', 'person', 'machine', 'todo', 'reads'];

    public function handle(): int
    {
        $config = config('agents');
        $commands = array_keys(Artisan::all());
        $problems = [];
        $actions = [];
        $used = [];

        foreach ($this->routes() as $key) {
            if ($this->match($key, $config['skip'] ?? []) !== null) {
                continue;
            }
            $entry = $this->match($key, array_keys($config['routes'] ?? []));
            if ($entry === null) {
                $problems[] = "{$key} changes something and is not in config/agents.php: give its command, or say why a person does it.";

                continue;
            }
            $used[$entry] = true;
            $actions[] = ['action' => $key] + $this->kind($config['routes'][$entry]);
        }

        $screens = collect(glob(app_path('Livewire/*.php')))->map(fn ($f) => basename($f, '.php'))->all();
        foreach ($screens as $screen) {
            if (! isset($config['livewire'][$screen])) {
                $problems[] = "The Livewire screen {$screen} is not in config/agents.php: give its command, or say why a person does it.";

                continue;
            }
            $actions[] = ['action' => "screen {$screen}"] + $this->kind($config['livewire'][$screen]);
        }

        foreach (array_keys($config['routes'] ?? []) as $entry) {
            if (! isset($used[$entry])) {
                $problems[] = "{$entry} is in config/agents.php but no route matches it: take it out.";
            }
        }
        foreach (array_diff(array_keys($config['livewire'] ?? []), $screens) as $gone) {
            $problems[] = "The Livewire screen {$gone} is in config/agents.php but not in app/Livewire: take it out.";
        }
        foreach ($actions as $a) {
            if ($a['kind'] === null) {
                $problems[] = "{$a['action']}: an entry says one of ".implode(', ', self::KINDS).'.';
            } elseif ($a['kind'] === 'command' && ! in_array($a['says'], $commands, true)) {
                $problems[] = "{$a['action']}: there is no command {$a['says']}.";
            }
        }

        $todo = count(array_filter($actions, fn ($a) => $a['kind'] === 'todo'));
        $baseline = (int) ($config['todo_baseline'] ?? 0);
        if ($todo > $baseline) {
            $problems[] = "{$todo} actions have no command yet, more than the {$baseline} allowed: give the new one its command.";
        }

        $count = fn ($kind) => count(array_filter($actions, fn ($a) => $a['kind'] === $kind));
        $summary = ['command' => $count('command'), 'person' => $count('person'), 'machine' => $count('machine'), 'reads' => $count('reads'), 'todo' => $todo, 'todo_baseline' => $baseline];
        $ok = $problems === [];

        if ($this->option('json')) {
            $this->line(json_encode(['command' => 'agent-check', 'ok' => $ok, 'summary' => $summary, 'actions' => $actions, 'problems' => $problems, 'exit' => $ok ? 0 : 1],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return $ok ? self::SUCCESS : self::FAILURE;
        }

        foreach (['command' => 'By command', 'machine' => 'A machine calls it', 'todo' => 'No command yet', 'person' => 'A person does it', 'reads' => 'Reads only'] as $kind => $title) {
            $rows = array_filter($actions, fn ($a) => $a['kind'] === $kind);
            if (! $rows) {
                continue;
            }
            $this->line("{$title}:");
            foreach ($rows as $a) {
                $this->line(sprintf('  %-50s %s', $a['action'], $a['says']));
            }
        }
        $this->line(sprintf('%d by command, %d by a machine, %d by a person, %d read only, %d with no command yet (at most %d).',
            $summary['command'], $summary['machine'], $summary['person'], $summary['reads'], $todo, $baseline));
        if ($ok && $todo < $baseline) {
            $this->line("Lower todo_baseline in config/agents.php to {$todo}.");
        }
        foreach ($problems as $p) {
            $this->line("  {$p}");
        }
        $this->line($ok ? 'Every action is on the map.' : 'Not every action is on the map.');

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    /** "METHOD path" for every route that changes something; ANY for one that takes every method. */
    private function routes(): array
    {
        $out = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $changing = array_values(array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']));
            if ($changing) {
                $out[] = (count($changing) > 2 ? 'ANY' : $changing[0]).' '.ltrim($route->uri(), '/') ?: '/';
            }
        }

        return array_values(array_unique(array_map(fn ($k) => str_ends_with($k, ' ') ? $k.'/' : $k, $out)));
    }

    /** The first key that names this route exactly, or covers it with a trailing *. */
    private function match(string $key, array $keys): ?string
    {
        if (in_array($key, $keys, true)) {
            return $key;
        }
        foreach ($keys as $k) {
            if (str_ends_with($k, '*') && Str::startsWith($key, substr($k, 0, -1))) {
                return $k;
            }
        }

        return null;
    }

    private function kind(array $entry): array
    {
        $kinds = array_values(array_intersect(self::KINDS, array_keys($entry)));

        return count($kinds) === 1 ? ['kind' => $kinds[0], 'says' => $entry[$kinds[0]]] : ['kind' => null, 'says' => ''];
    }
}
