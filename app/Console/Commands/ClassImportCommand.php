<?php

namespace App\Console\Commands;

use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\Offering;
use App\Models\Schoolyear;
use App\Operations\ClassImport;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use RuntimeException;

/**
 * Load a class list into a class of the current school year, in two steps:
 *
 *   kubo:import                                          list the classes and how many pupils each has
 *   kubo:import list.csv --grade="Grade 1" --class=A     preview: counts and problem lines, no names
 *   kubo:import list.csv --grade="Grade 1" --class=A --apply --digest=…
 *
 * --year="2026-2027" works on another school year, such as the new one kubo:rollover made.
 *
 * The same rules as the import screen (ClassImport); output never shows names.
 */
class ClassImportCommand extends Command
{
    protected $signature = 'kubo:import
        {file? : The class list (CSV: first name, last name, gender, birth date)}
        {--grade= : The grade, e.g. "Grade 1"}
        {--class= : The class within the grade, e.g. A}
        {--year= : A school year by name; the current one when left out}
        {--apply : Import; needs --digest from the preview}
        {--digest= : The digest the preview printed}
        {--by= : Who applies it, kept on the receipt}
        {--approval= : The approval this apply carries out (e.g. a Bextrust ask), kept on the receipt}';

    protected $description = 'List classes, or preview and apply a class list import (counts only, no names).';

    public function handle(): int
    {
        try {
            if ($this->argument('file') === null) {
                foreach ($this->offerings() as $o) {
                    $this->line(sprintf('%-24s %d pupils', trim($o->grade?->name.' '.$o->name), Enrollment::where('offering_id', $o->id)->count()));
                }

                return self::SUCCESS;
            }

            $csv = @file_get_contents($this->argument('file'));
            if ($csv === false) {
                throw new InvalidArgumentException('Cannot read the class list.');
            }
            $offering = $this->offering();

            if (! $this->option('apply')) {
                $e = ClassImport::preview($csv, $offering);
                $this->line("{$e['class']}: {$e['add']} to add ({$e['boys']} boys, {$e['girls']} girls), {$e['skip']} already in the class, ".count($e['errors']).' errors; '.$e['in_class_before'].' in the class now');
                foreach ($e['errors'] as $err) {
                    $this->line("  line {$err['line']}: {$err['note']}");
                }
                $this->line("server: {$e['server']}");
                $this->line("digest: {$e['digest']}");

                return $e['errors'] ? self::FAILURE : self::SUCCESS;
            }

            $digest = (string) $this->option('digest');
            if ($digest === '') {
                throw new InvalidArgumentException('--apply needs --digest from the preview.');
            }
            $receipt = ClassImport::apply($csv, $offering, $digest, $this->option('by') ?: null, $this->option('approval') ?: null);
            $this->line("Imported {$receipt->effect['add']} pupils into {$receipt->effect['class']}. Receipt {$receipt->id}.");

            return self::SUCCESS;
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    /** The classes of the school year (--year, else the current one), in grade order. */
    private function offerings(): Collection
    {
        $name = (string) $this->option('year');
        $year = $name !== ''
            ? (Schoolyear::where('name', $name)->first() ?? throw new InvalidArgumentException("No school year {$name}; the years are ".Schoolyear::orderBy('start')->pluck('name')->implode(', ').'.'))
            : (Schoolyear::current() ?? Schoolyear::orderByDesc('id')->first() ?? throw new RuntimeException('There is no school year yet.'));

        return Offering::where('schoolyear_id', $year->id)->with('grade')->get()
            ->sortBy(fn ($o) => Grade::sortKey($o->grade?->name).'-'.$o->name)->values();
    }

    private function offering(): Offering
    {
        $grade = (string) $this->option('grade');
        $class = (string) $this->option('class');
        $match = $this->offerings()->filter(fn ($o) => strcasecmp($o->grade?->name ?? '', $grade) === 0 && strcasecmp($o->name, $class) === 0);
        if ($match->count() !== 1) {
            $known = $this->offerings()->map(fn ($o) => trim($o->grade?->name.' '.$o->name))->implode(', ');
            throw new InvalidArgumentException("No single class \"{$grade} {$class}\" in that school year. Classes: {$known}.");
        }

        return $match->first();
    }
}
