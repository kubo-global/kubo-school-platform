<?php

/**
 * compare.php <before.json> <after.json>: stops when something a school had is
 * gone or different after an update. A table may have more rows, because a
 * migration can add some.
 */

// Tables that a migration rightly drops or empties. Name the migration with it.
const MAY_LOSE_ROWS = [];

[$before, $after] = array_map(fn ($file) => json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR), [$argv[1], $argv[2]]);
$wrong = [];

foreach (['marks', 'totals'] as $what) {
    if ($before[$what] === []) {
        $wrong[] = "there are no {$what} to compare: the demo school is not filled";
    }
    foreach ($before[$what] + $after[$what] as $key => $_) {
        [$was, $is] = [$before[$what][$key] ?? 'nothing', $after[$what][$key] ?? 'nothing'];
        if ($was !== $is) {
            $wrong[] = "{$key}: was {$was}; is {$is}";
        }
    }
}
foreach ($before['rows'] as $table => $was) {
    $is = $after['rows'][$table] ?? null;
    if (($is === null || $is < $was) && ! in_array($table, MAY_LOSE_ROWS, true)) {
        $wrong[] = "table {$table}: had {$was} rows, ".($is === null ? 'is gone' : "has {$is}");
    }
}

if ($wrong !== []) {
    echo count($wrong)." differences:\n  ".implode("\n  ", array_slice($wrong, 0, 25))."\n";
    exit(1);
}
printf("the same: %d tables, %d pupils and staff, %d marks, %d term totals\n",
    count($before['rows']), $before['rows']['users'], count($before['marks']), count($before['totals']));
