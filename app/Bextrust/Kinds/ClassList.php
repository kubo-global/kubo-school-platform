<?php

namespace App\Bextrust\Kinds;

use App\Models\Enrollment;

/** kubo.class_list: the classes of the current school year and how many pupils each has. */
class ClassList
{
    public const KIND = 'kubo.class_list';

    public function describe(): array
    {
        return [
            'kind' => self::KIND,
            'summary' => 'List the classes of this school year and how many pupils each has',
            'access' => 'read',
            'class' => 'read',
            'reversible' => true,
            'binds' => 'effect',
            'input' => ['type' => 'object', 'properties' => new \stdClass, 'additionalProperties' => false],
            'example' => new \stdClass,
            'measures' => ['records'],
        ];
    }

    /** @return array{0: array, 1: ?callable} the effect's parts, and nothing to commit */
    public function compute(array $input): array
    {
        $classes = Classes::all()->map(fn ($o) => [
            'class' => Classes::name($o),
            'pupils' => Enrollment::where('offering_id', $o->id)->count(),
        ])->values()->all();
        $n = count($classes);

        return [[
            'says' => $n === 1 ? 'List the one class of this school year and its pupils.' : "List the {$n} classes of this school year and how many pupils each has.",
            'changes' => [],
            'measures' => ['records' => 0],
            'result' => ['classes' => $classes],
        ], null];
    }
}
