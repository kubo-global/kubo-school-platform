<?php

namespace App\Operations;

use App\Models\AssessmentScore;
use App\Models\Attendance;
use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\Offering;
use App\Models\OperationReceipt;
use App\Models\User;
use App\Support\Server;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Where a pupil is during the school year, as a named operation: preview, then apply.
 *
 *   move  to another class of the same school year (a pupil placed in the wrong
 *         class, or moved by the school). The pupil keeps one class per year.
 *   left  the pupil left the school. Class lists, the scorebook, report cards
 *         and sheets leave them out; nothing is deleted.
 *   back  undoes left.
 *
 * Marks and attendance belong to the class they were entered in. A moved pupil's
 * earlier marks stay with the old class, so the preview counts them, and moving
 * back shows them again.
 *
 * The effect, its digest and the receipt carry the pupil's id and the classes,
 * never a name. The digest also counts the receipts before it, so a yes is good
 * for one apply.
 */
class PupilPlacement
{
    public const OPERATION = 'pupil.placement';

    public const CHANGES = ['move', 'left', 'back'];

    /** The pupil's class in their latest school year, or null for someone in no class. */
    public static function enrollment(User $pupil): ?Enrollment
    {
        return Enrollment::query()
            ->join('offerings', 'offerings.id', '=', 'enrollments.offering_id')
            ->where('enrollments.user_id', $pupil->id)
            ->orderByDesc('offerings.schoolyear_id')
            ->orderByDesc('enrollments.id')
            ->select('enrollments.*')
            ->first();
    }

    /** The classes of a school year, in grade order. */
    public static function classes(int $schoolyearId): Collection
    {
        return Offering::where('schoolyear_id', $schoolyearId)->with('grade')->get()
            ->sortBy(fn ($o) => Grade::sortKey($o->grade?->name).'-'.$o->name)->values();
    }

    /** A class of that school year by what someone types: "Grade 3 B", "grade 3 - b". */
    public static function findClass(int $schoolyearId, string $typed): Offering
    {
        $key = fn (string $s) => preg_replace('/[^a-z0-9]/', '', strtolower($s));
        $classes = self::classes($schoolyearId);
        $match = $classes->filter(fn ($o) => $key($o->displayName()) === $key($typed));
        if ($match->count() !== 1) {
            throw new InvalidArgumentException("No class \"{$typed}\" in that school year. Classes: ".$classes->map->displayName()->implode(', ').'.');
        }

        return $match->first();
    }

    public static function preview(User $pupil, string $change, ?Offering $to = null): array
    {
        if (! in_array($change, self::CHANGES, true)) {
            throw new InvalidArgumentException('The change is move, left or back.');
        }
        $enrollment = self::enrollment($pupil) ?? throw new InvalidArgumentException("Pupil {$pupil->id} is in no class.");
        $from = $enrollment->offering()->with('grade', 'schoolyear')->first();
        $left = (bool) $pupil->archived;

        if ($change === 'move') {
            if (! $to) {
                throw new InvalidArgumentException('A move needs the class to move to.');
            }
            if ($to->schoolyear_id !== $from->schoolyear_id) {
                throw new InvalidArgumentException("{$to->displayName()} is not a class of {$from->schoolyear->name}, the school year pupil {$pupil->id} is in.");
            }
            if ($left) {
                throw new InvalidArgumentException("Pupil {$pupil->id} is marked as left the school. Mark them back first.");
            }
        }

        $effect = [
            'operation' => self::OPERATION,
            'server' => Server::name(),
            'pupil' => $pupil->id,
            'change' => $change,
            'year' => $from->schoolyear->name,
            'class' => $from->displayName(),
            'class_id' => $from->id,
            'to' => $change === 'move' ? $to->displayName() : null,
            'to_id' => $change === 'move' ? $to->id : null,
            'left_now' => $left,
            'marks' => AssessmentScore::where('user_id', $pupil->id)->whereNotNull('score')
                ->whereHas('assessment', fn ($q) => $q->where('offering_id', $from->id))->count(),
            'attendance' => Attendance::where('user_id', $pupil->id)->where('offering_id', $from->id)->count(),
            'nothing' => match ($change) {
                'move' => $to->id === $from->id,
                'left' => $left,
                'back' => ! $left,
            },
            'receipts_before' => OperationReceipt::where('operation', self::OPERATION)->count(),
        ];
        $effect['lines'] = self::lines($effect);
        $effect['digest'] = hash('sha256', json_encode(array_diff_key($effect, ['digest' => 1]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $effect;
    }

    /** The preview in words; a screen passes its own subject, such as "This pupil". */
    public static function lines(array $e, ?string $subject = null): array
    {
        $p = $subject ?? "Pupil {$e['pupil']}";
        if ($e['nothing']) {
            return [match ($e['change']) {
                'move' => "{$p} is in {$e['class']} already; applying changes nothing.",
                'left' => "{$p} is marked as left already; applying changes nothing.",
                'back' => "{$p} is in school, in {$e['class']}; applying changes nothing.",
            }];
        }
        $kept = self::kept($e);

        return match ($e['change']) {
            'move' => array_values(array_filter([
                "{$p} moves from {$e['class']} to {$e['to']} ({$e['year']}).",
                $kept ? "{$kept} entered in {$e['class']} stay with that class. {$e['to']} starts without them; moving back shows them again." : null,
            ])),
            'left' => [
                "{$p} leaves {$e['class']} and the school.",
                'Class lists, the scorebook, report cards and sheets leave the pupil out from now on. Nothing is deleted, and marking the pupil back undoes it.',
            ],
            'back' => ["{$p} is back in school, in {$e['class']} ({$e['year']})."],
        };
    }

    /** "14 marks and 30 attendance records", or null when there are none. */
    public static function kept(array $e): ?string
    {
        $parts = array_filter([
            $e['marks'] ? ($e['marks'] === 1 ? '1 mark' : "{$e['marks']} marks") : null,
            $e['attendance'] ? ($e['attendance'] === 1 ? '1 attendance record' : "{$e['attendance']} attendance records") : null,
        ]);

        return $parts ? implode(' and ', $parts) : null;
    }

    public static function apply(User $pupil, string $change, ?Offering $to, string $digest, ?string $actor = null, ?string $approval = null): OperationReceipt
    {
        return DB::transaction(function () use ($pupil, $change, $to, $digest, $actor, $approval) {
            $pupil->refresh();
            $effect = self::preview($pupil, $change, $to);
            if (! hash_equals($effect['digest'], $digest)) {
                throw new RuntimeException('This is not the change the preview showed (digest differs), or it was applied already. Preview again.');
            }
            if ($effect['nothing']) {
                throw new RuntimeException('Nothing to change.');
            }

            match ($change) {
                'move' => Enrollment::whereKey(self::enrollment($pupil)->id)->update(['offering_id' => $to->id]),
                'left' => $pupil->forceFill(['archived' => true])->save(),
                'back' => $pupil->forceFill(['archived' => false])->save(),
            };

            return OperationReceipt::create([
                'operation' => self::OPERATION,
                'digest' => $effect['digest'],
                'effect' => $effect,
                'actor' => $actor,
                'approval' => $approval,
            ]);
        });
    }
}
