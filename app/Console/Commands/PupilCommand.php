<?php

namespace App\Console\Commands;

use App\Models\Enrollment;
use App\Models\User;
use App\Operations\PupilPlacement;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

/**
 * Where a pupil is during the school year (see App\Operations\PupilPlacement):
 *
 *   kubo:pupil 123                                   the pupil's class and the classes of that year
 *   kubo:pupil "Fatou Jallow"                        the same, found by first and last name
 *   kubo:pupil 123 move "Grade 3 B"                  preview a move to another class, with a digest
 *   kubo:pupil 123 left                              preview marking the pupil as left the school
 *   kubo:pupil 123 back                              preview undoing that
 *   kubo:pupil 123 move "Grade 3 B" --apply --digest=…
 *
 * A name is only ever input: the output names the pupil by id. --json prints one
 * JSON object. The text preview ends in `digest: …`, the line `kubo` reads.
 */
class PupilCommand extends Command
{
    protected $signature = 'kubo:pupil
        {pupil : The pupil id, or first and last name}
        {change? : move, left or back}
        {class? : For a move, the class to move to, e.g. "Grade 3 B"}
        {--apply : Apply the change; needs --digest from the preview}
        {--digest= : The digest the preview printed}
        {--by= : Who applies it, kept on the receipt}
        {--approval= : The approval this apply carries out (e.g. a Bextrust ask), kept on the receipt}
        {--json : Print JSON}';

    protected $description = "Show a pupil's class, or preview and apply a move to another class, left the school, or back (by id, never a name).";

    public function handle(): int
    {
        try {
            $pupil = $this->pupil((string) $this->argument('pupil'));
            $change = $this->argument('change');

            if ($change === null) {
                return $this->show($pupil);
            }

            $to = null;
            if ($change === 'move') {
                $typed = (string) $this->argument('class');
                if ($typed === '') {
                    throw new InvalidArgumentException('A move needs the class to move to, e.g. "Grade 3 B".');
                }
                $enrollment = PupilPlacement::enrollment($pupil) ?? throw new InvalidArgumentException("Pupil {$pupil->id} is in no class.");
                $to = PupilPlacement::findClass($enrollment->offering->schoolyear_id, $typed);
            }

            if (! $this->option('apply')) {
                $e = PupilPlacement::preview($pupil, $change, $to);
                if ($this->option('json')) {
                    return $this->json(['preview' => $e]);
                }
                foreach ($e['lines'] as $line) {
                    $this->line($line);
                }
                $this->line("server: {$e['server']}");
                $this->line("digest: {$e['digest']}");

                return self::SUCCESS;
            }

            $digest = (string) $this->option('digest');
            if ($digest === '') {
                throw new InvalidArgumentException('--apply needs --digest from the preview.');
            }
            $receipt = PupilPlacement::apply($pupil, $change, $to, $digest, $this->option('by') ?: null, $this->option('approval') ?: null);
            if ($this->option('json')) {
                return $this->json(['applied' => true, 'receipt' => $receipt->id, 'lines' => $receipt->effect['lines']]);
            }
            $this->line('Done: '.$receipt->effect['lines'][0]." Receipt {$receipt->id}.");

            return self::SUCCESS;
        } catch (InvalidArgumentException|RuntimeException $e) {
            if ($this->option('json')) {
                $this->line(json_encode(['command' => 'pupil', 'ok' => false, 'error' => $e->getMessage(), 'exit' => 1], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            } else {
                $this->error($e->getMessage());
            }

            return self::FAILURE;
        }
    }

    private function show(User $pupil): int
    {
        $enrollment = PupilPlacement::enrollment($pupil) ?? throw new InvalidArgumentException("Pupil {$pupil->id} is in no class.");
        $class = $enrollment->offering()->with('grade', 'schoolyear')->first();
        $data = [
            'pupil' => $pupil->id,
            'year' => $class->schoolyear->name,
            'class' => $class->displayName(),
            'left' => (bool) $pupil->archived,
            'classes' => PupilPlacement::classes($class->schoolyear_id)->map->displayName()->all(),
        ];
        if ($this->option('json')) {
            return $this->json($data);
        }
        $this->line("Pupil {$data['pupil']}: {$data['class']}, {$data['year']}".($data['left'] ? ', marked as left the school' : '').'.');
        $this->line('Classes of that year: '.implode(', ', $data['classes']).'.');

        return self::SUCCESS;
    }

    /** A pupil by id, or by first and last name; a name that fits several pupils lists their ids. */
    private function pupil(string $typed): User
    {
        if (ctype_digit($typed)) {
            $user = User::find((int) $typed);
            if (! $user || ! Enrollment::where('user_id', $user->id)->exists()) {
                throw new InvalidArgumentException("No pupil {$typed}.");
            }

            return $user;
        }

        $key = fn (string $s) => preg_replace('/\s+/', ' ', mb_strtolower(trim($s)));
        $matches = User::whereIn('id', Enrollment::select('user_id'))->get(['id', 'first_name', 'last_name', 'archived'])
            ->filter(fn ($u) => $key("{$u->first_name} {$u->last_name}") === $key($typed))->values();
        if ($matches->isEmpty()) {
            throw new InvalidArgumentException('No pupil by that name. Check the spelling, or use the id.');
        }
        if ($matches->count() > 1) {
            $which = $matches->map(function ($u) {
                $class = PupilPlacement::enrollment($u)?->offering;

                return "{$u->id} (".($class?->displayName() ?? 'no class').')';
            })->implode(', ');
            throw new InvalidArgumentException("{$matches->count()} pupils have that name: {$which}. Use the id.");
        }

        return $matches->first();
    }

    private function json(array $data): int
    {
        $this->line(json_encode(['command' => 'pupil', 'ok' => true] + $data + ['exit' => 0], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
