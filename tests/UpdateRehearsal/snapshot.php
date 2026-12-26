<?php

/**
 * What a school would miss: how many rows each table has, every mark, and every
 * pupil's average and position as the term cards print them, computed by the
 * KUBO in the given folder. Runs on older versions too, so it uses only what
 * they have.
 */

use App\Domain\Reporting\Services\PositionService;
use App\Models\Offering;
use App\Models\School;
use App\Models\Term;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

chdir($argv[1]);
require 'vendor/autoload.php';
(require 'bootstrap/app.php')->make(Kernel::class)->bootstrap();
set_exception_handler(function (Throwable $e) {
    fwrite(STDERR, "no snapshot: {$e->getMessage()} ({$e->getFile()}:{$e->getLine()})\n");
    exit(1);
});

$rows = [];
foreach (Schema::getTableListing(schemaQualified: false) as $table) {
    $rows[$table] = DB::connection()->table($table)->count();
}
unset($rows['migrations']);
ksort($rows);

$marks = DB::table('assessment_scores')->orderBy('assessment_id')->orderBy('user_id')->orderBy('score')->get()
    ->groupBy(fn ($m) => "assessment {$m->assessment_id}, pupil {$m->user_id}")
    ->map(fn ($same) => $same->map(fn ($m) => $m->score ?? 'none')->implode(' and '))->all();

$totals = [];
$school = School::first();
foreach (Offering::orderBy('id')->get() as $class) {
    foreach (Term::where('schoolyear_id', $class->schoolyear_id)->orderBy('id')->get() as $term) {
        foreach (app(PositionService::class)->rank($class, $term, $school) as $pupil) {
            $totals["class {$class->id}, term {$term->id}, pupil {$pupil['student_id']}"]
                = "total {$pupil['total']}, average {$pupil['average']}, position {$pupil['position']}";
        }
    }
}

echo json_encode(['rows' => $rows, 'marks' => $marks, 'totals' => $totals], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
