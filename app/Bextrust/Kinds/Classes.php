<?php

namespace App\Bextrust\Kinds;

use App\Bextrust\Problem;
use App\Models\Grade;
use App\Models\Offering;
use App\Models\Schoolyear;
use Illuminate\Support\Collection;

/** The classes of the current school year, in grade order, as kubo:import finds them. */
class Classes
{
    public static function all(): Collection
    {
        $year = Schoolyear::current() ?? Schoolyear::orderByDesc('id')->first()
            ?? throw new Problem('refused', 'There is no school year yet', 'Set up a school year before classes can be listed or filled.', 'school-year');

        return Offering::where('schoolyear_id', $year->id)->with('grade')->get()
            ->sortBy(fn ($o) => Grade::sortKey($o->grade?->name).'-'.$o->name)->values();
    }

    public static function name(Offering $o): string
    {
        return trim(($o->grade?->name ?? '').' '.$o->name);
    }

    public static function find(string $grade, string $class): Offering
    {
        $all = self::all();
        $match = $all->filter(fn ($o) => strcasecmp($o->grade?->name ?? '', $grade) === 0 && strcasecmp($o->name, $class) === 0);
        if ($match->count() !== 1) {
            throw new Problem('refused', 'No such class this year', "There is no single class \"{$grade} {$class}\" this year. Classes: ".$all->map(self::name(...))->implode(', ').'.', 'class-exists');
        }

        return $match->first();
    }
}
