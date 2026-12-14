<?php

namespace App\Bextrust\Kinds;

use App\Bextrust\Problem;
use App\Models\Enrollment;
use App\Operations\ClassImport as Operation;
use App\Support\Server;

/**
 * kubo.class_import: load a class list from the server's class-lists folder into a class.
 *
 * The same rules as the import screen and kubo:import (App\Operations\ClassImport). The list
 * stays on the server: the effect holds the names and birth dates back in the open (withholds,
 * withheld), binds them by the list's SHA-256, and carries counts, line numbers and genders, so
 * the approval and its record hold no pupil names.
 */
class ClassImport
{
    public const KIND = 'kubo.class_import';

    /** Where class lists are put for import, inside storage. */
    public static function folder(): string
    {
        return storage_path('app/class-lists');
    }

    public function describe(): array
    {
        return [
            'kind' => self::KIND,
            'summary' => 'Load a class list into a class of this school year',
            'access' => 'write',
            'class' => 'internal',
            'reversible' => false,
            'binds' => 'effect',
            'input' => [
                'type' => 'object',
                'required' => ['grade', 'class', 'file'],
                'properties' => [
                    'grade' => ['type' => 'string', 'description' => 'The grade, e.g. "Grade 1"'],
                    'class' => ['type' => 'string', 'description' => 'The class within the grade, e.g. "A"'],
                    'file' => ['type' => 'string', 'description' => 'A CSV in storage/app/class-lists: first name, last name, gender (m/f), birth date'],
                ],
                'additionalProperties' => false,
            ],
            'example' => ['grade' => 'Grade 1', 'class' => 'A', 'file' => 'example.csv'],
            'measures' => ['records'],
            'withholds' => ['first_name', 'last_name', 'birth_date'],
        ];
    }

    /** @return array{0: array, 1: callable} the effect's parts, and what apply commits */
    public function compute(array $input): array
    {
        $offering = Classes::find($input['grade'], $input['class']);
        $csv = $this->read($input['file']);
        $rows = Operation::check(Operation::parse($csv), $offering->id);

        $errors = array_values(array_filter($rows, fn ($r) => $r['status'] === 'error'));
        if ($errors) {
            throw new Problem('refused', 'The class list has errors', implode('; ', array_map(fn ($r) => "line {$r['line']}: {$r['note']}", $errors)).'. Nothing is imported until every line is right.', 'class-list-valid');
        }

        $ok = array_values(array_filter($rows, fn ($r) => $r['status'] === 'ok'));
        $skip = count($rows) - count($ok);
        $name = Classes::name($offering);
        $before = Enrollment::where('offering_id', $offering->id)->count();
        $server = Server::name();

        $changes = [['what' => 'class', 'id' => "{$server}/offerings/{$offering->id}", 'before' => ['pupils' => $before], 'after' => ['pupils' => $before + count($ok)]]];
        foreach ($ok as $r) {
            $changes[] = ['what' => 'pupil', 'id' => "{$server}/{$input['file']}#line-{$r['line']}", 'before' => null,
                'after' => ['class' => $name, 'line' => $r['line'], 'gender' => $r['gender']]];
        }

        return [[
            'says' => $this->says(count($ok), $ok, $skip, $name),
            'changes' => $changes,
            'measures' => ['records' => count($ok)],
            'result' => ['added' => count($ok), 'skipped' => $skip],
            'withheld' => [
                'fields' => ['first_name', 'last_name', 'birth_date'],
                'source' => 'sha-256:'.hash('sha256', $csv),
                'where' => "the class list {$input['file']} on {$server}",
            ],
        ], fn () => Operation::add($offering, $ok)];
    }

    private function says(int $add, array $ok, int $skip, string $class): string
    {
        $boys = count(array_filter($ok, fn ($r) => $r['gender'] === 'm'));
        $girls = count(array_filter($ok, fn ($r) => $r['gender'] === 'f'));
        $mix = array_filter([$girls ? $girls.' '.($girls === 1 ? 'girl' : 'girls') : '', $boys ? $boys.' '.($boys === 1 ? 'boy' : 'boys') : '']);
        $already = match ($skip) { 0 => '', 1 => '; 1 is in the class already', default => "; {$skip} are in the class already" };

        if ($add === 0) {
            return "Import no pupils into {$class}: everyone on the list is in the class already.";
        }

        return 'Import '.($add === 1 ? '1 pupil' : "{$add} pupils")." into {$class}".($mix ? ' ('.implode(', ', $mix).')' : '').$already.'.';
    }

    /** The list, only from the class-lists folder: a name, no path. */
    private function read(string $file): string
    {
        if ($file === '' || basename($file) !== $file || str_starts_with($file, '.')) {
            throw new Problem('invalid-input', 'Not a file name', 'Give the name of a file in storage/app/class-lists, without a folder.');
        }
        $csv = @file_get_contents(self::folder().'/'.$file);
        if ($csv === false) {
            throw new Problem('refused', 'No such class list', "There is no {$file} in storage/app/class-lists on this server.", 'class-list-exists');
        }

        return $csv;
    }
}
