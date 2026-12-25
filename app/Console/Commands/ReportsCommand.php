<?php

namespace App\Console\Commands;

use App\Domain\Reporting\Services\MarksOverview;
use App\Domain\Reporting\Services\ReportFiles;
use App\Domain\Reporting\Services\ReportReadiness;
use App\Models\Enrollment;
use App\Models\Offering;
use App\Models\ReportRemark;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\Term;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use RuntimeException;

/**
 * Term cards and report books as PDF files, the same files the report screen
 * downloads, for a class or for every class of the year:
 *
 *   kubo:reports                              the classes, and how ready each is for the term
 *   kubo:reports "Grade 3 - A" --term="Term 2"   that class's term cards
 *   kubo:reports --all                        term cards for every class
 *   kubo:reports --all --sheet                term sheets: a class's term marks on one page, to copy into report books
 *   kubo:reports --all --overview             what the reports will be made of, in counts, for the school to check first
 *   kubo:reports --all --book [--blank]       report books (blank ones to fill in by hand)
 *
 * The files hold pupils' names and marks: personal data of minors. They are
 * written to a folder on this server (--out, else one under storage/app/reports)
 * for the person who prints them, and the output names classes and counts,
 * never pupils. Making them changes nothing, so there is no digest.
 */
class ReportsCommand extends Command
{
    protected $signature = 'kubo:reports
        {class? : A class, as the class list shows it (case and spaces do not matter)}
        {--all : Every class of the year}
        {--term= : The term, by name; the current term when left out}
        {--sheet : Term sheets (the term marks of a class on one page) instead of term cards}
        {--overview : The marks overview: tests, exams, empty and absent marks per class and subject, without names}
        {--book : Report books (the year per pupil) instead of term cards}
        {--blank : With --book: blank books to fill in by hand}
        {--year= : Another school year, by name; the latest when left out}
        {--out= : The folder to write into}
        {--json : Print JSON}';

    protected $description = 'Term cards and report books as PDF files, per class or for every class, with how ready each class is.';

    public function handle(ReportFiles $files, ReportReadiness $readiness, MarksOverview $overview): int
    {
        try {
            if (! School::first()) {
                throw new RuntimeException('There is no school yet. Install KUBO first.');
            }
            $year = $this->year();
            $term = $this->term($year);
            $classes = Offering::inSchoolyear($year->id)->with('grade')->get()
                ->sortBy(fn ($o) => $o->displayName(), SORT_NATURAL)->values();
            $book = (bool) $this->option('book');
            $sheet = (bool) $this->option('sheet');
            if ($book && $sheet) {
                throw new InvalidArgumentException('--sheet and --book are two kinds of file: give one.');
            }
            if ($this->option('overview') && ($book || $sheet)) {
                throw new InvalidArgumentException('--overview is a file of its own: leave out --sheet and --book.');
            }
            $blank = $book && $this->option('blank');
            if ($this->option('blank') && ! $book) {
                throw new InvalidArgumentException('--blank goes with --book: blank report books.');
            }

            $chosen = $this->option('all') ? $classes : ($this->argument('class') !== null ? collect([$this->class($classes, (string) $this->argument('class'))]) : null);

            // A grade graded outside KUBO has no cards to make: --all leaves its
            // classes out, except from blank books, which are filled in by hand.
            $outside = fn ($o) => $o->grade?->marks_in_kubo === false;
            $leftOut = [];
            if ($this->option('all') && ! $blank) {
                $leftOut = $chosen->filter($outside)->map->displayName()->values()->all();
                $chosen = $chosen->reject($outside)->values();
            }

            if ($chosen === null) {
                $rows = $classes->map(fn ($o) => ['class' => $o->displayName(), 'pupils' => $this->pupils($o)]
                    + ($outside($o) ? ['marks_in_kubo' => false] : $this->ready($o, $term, $readiness, $files)))->all();
                if ($this->option('json')) {
                    return $this->json(['year' => $year->name, 'term' => $term?->name, 'classes' => $rows]);
                }
                $this->line("{$year->name}, ".($term?->name ?? 'no term').':');
                foreach ($rows as $r) {
                    $this->line(sprintf('  %-20s %3d pupils  %s', $r['class'], $r['pupils'], isset($r['marks_in_kubo']) ? 'marks kept outside KUBO' : $this->words($r)));
                }
                if (! $rows) {
                    $this->line('  No classes in this year.');
                }

                return self::SUCCESS;
            }
            if (! $book && ! $term) {
                throw new InvalidArgumentException("{$year->name} has no terms, so there are no term cards or sheets.");
            }

            $folder = $this->option('out') ?: storage_path('app/reports/'.now()->format('Y-m-d-His'));
            if (! is_dir($folder) && ! @mkdir($folder, 0700, true)) {
                throw new RuntimeException("Cannot make the folder {$folder}.");
            }
            if ($this->option('overview')) {
                return $this->overview($overview, $chosen, $leftOut, $year, $term, $folder);
            }
            $written = [];
            foreach ($chosen as $offering) {
                [$pdf, $name, $count] = match (true) {
                    $book => $files->classReportBooks($offering, $blank),
                    $sheet => $files->classTermSheet($offering, $term),
                    default => $files->classTermCards($offering, $term),
                };
                $path = $folder.'/'.str_replace(['/', '\\'], '-', ($book || $sheet ? '' : "{$term->name} - ").$name);
                file_put_contents($path, $pdf->output());
                chmod($path, 0600);
                $entry = ['class' => $offering->displayName(), 'file' => $path, 'pupils' => $count];
                if (! $book) {
                    // Cards and sheets leave out a pupil with no marks for the term: say how many.
                    $entry['left_off'] = max(0, $this->pupils($offering) - $count);
                }
                $written[] = $entry + ($blank ? [] : $this->ready($offering, $term, $readiness, $files, ! $sheet));
            }

            if ($this->option('json')) {
                return $this->json(['year' => $year->name, 'term' => $book ? null : $term->name, 'kind' => $blank ? 'blank report books' : ($book ? 'report books' : ($sheet ? 'term sheets' : 'term cards')), 'folder' => $folder, 'files' => $written] + ($leftOut ? ['left_out' => $leftOut] : []));
            }
            $this->line($book ? "{$year->name}:" : "{$year->name}, {$term->name}:");
            foreach ($written as $w) {
                $this->line(sprintf('%s  (%d pupils)', $w['file'], $w['pupils']));
                if (! $blank && ($words = $this->words($w)) !== 'ready') {
                    $this->line("  not ready for {$term?->name}: {$words}");
                }
            }
            if ($leftOut) {
                $this->line('Left out, marks kept outside KUBO: '.implode(', ', $leftOut).'.');
            }
            $this->line("folder: {$folder}");
            $this->line('These files hold pupils\' names and marks. Keep them local and give them only to the school.');

            return self::SUCCESS;
        } catch (InvalidArgumentException|RuntimeException $e) {
            if ($this->option('json')) {
                $this->line(json_encode(['command' => 'reports', 'ok' => false, 'error' => $e->getMessage(), 'exit' => 1], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            } else {
                $this->error($e->getMessage());
            }

            return self::FAILURE;
        }
    }

    /** One file for the chosen classes, and the same checks as text: counts, so they can be read here. */
    private function overview(MarksOverview $overview, Collection $chosen, array $leftOut, Schoolyear $year, Term $term, string $folder): int
    {
        if ($chosen->isEmpty()) {
            throw new RuntimeException("No classes in {$year->name} have marks in KUBO.");
        }
        $school = School::first();
        $what = $this->option('all') ? 'all classes' : $chosen->first()->displayName();
        $path = $folder.'/'.str_replace(['/', '\\'], '-', "Marks overview {$what} {$term->name}.pdf");
        file_put_contents($path, $overview->pdf($chosen, $term, $school)->output());
        chmod($path, 0600);
        $classes = $chosen->map(fn ($o) => $overview->forClass($o, $term, $school))->values()->all();

        if ($this->option('json')) {
            return $this->json(['year' => $year->name, 'term' => $term->name, 'kind' => 'marks overview', 'folder' => $folder,
                'files' => [['file' => $path]], 'rule' => $overview->rule($school), 'classes' => $classes] + ($leftOut ? ['left_out' => $leftOut] : []));
        }
        $this->line("{$year->name}, {$term->name}:");
        foreach ($classes as $c) {
            $this->line("  {$c['class']}, {$c['pupils']} pupils".($c['checks'] ? '' : ': nothing to check'));
            foreach ($c['checks'] as $check) {
                $this->line("    - {$check}");
            }
        }
        if ($leftOut) {
            $this->line('Left out, marks kept outside KUBO: '.implode(', ', $leftOut).'.');
        }
        $this->line($path);
        $this->line("folder: {$folder}");
        $this->line('Counts only, no names and no marks of a pupil. Give it to the school to check before the reports are made.');

        return self::SUCCESS;
    }

    private function year(): Schoolyear
    {
        $name = $this->option('year');
        if ($name === null) {
            return Schoolyear::orderBy('id', 'desc')->first() ?? throw new RuntimeException('There is no school year yet.');
        }

        return Schoolyear::where('name', $name)->first()
            ?? throw new InvalidArgumentException("No school year {$name}; the years are ".Schoolyear::orderBy('start')->pluck('name')->implode(', ').'.');
    }

    /** By name, else the term staff are working in, as the report screen picks it. */
    private function term(Schoolyear $year): ?Term
    {
        $terms = $year->terms()->orderBy('start')->get();
        if (($name = $this->option('term')) !== null) {
            return $terms->first(fn ($t) => mb_strtolower($t->name) === mb_strtolower(trim($name)))
                ?? throw new InvalidArgumentException("No term {$name} in {$year->name}; its terms are ".($terms->pluck('name')->implode(', ') ?: 'none').'.');
        }
        $now = now();

        return $terms->first(fn ($t) => $t->start <= $now && $t->end >= $now)
            ?? $terms->reverse()->first(fn ($t) => $t->start <= $now)
            ?? $terms->first();
    }

    private function class(Collection $classes, string $name): Offering
    {
        $key = fn ($s) => preg_replace('/[^a-z0-9]/', '', mb_strtolower($s));

        return $classes->first(fn ($o) => $key($o->displayName()) === $key($name))
            ?? throw new InvalidArgumentException("No class {$name} in this year; the classes are ".($classes->map->displayName()->implode(', ') ?: 'none').'.');
    }

    private function pupils(Offering $offering): int
    {
        return $offering->enrollments()->whereHas('student', fn ($q) => $q->where('archived', false))->count();
    }

    /** How ready a class is for its cards, in counts: never which pupils. */
    private function ready(Offering $offering, ?Term $term, ReportReadiness $readiness, ReportFiles $files, bool $remarks = true): array
    {
        if (! $term) {
            return [];
        }
        $school = School::first();
        $out = [
            'incomplete_subjects' => $readiness->incompleteSubjects($offering, $term, $school)->count(),
            'empty_cells' => $readiness->emptyCells($offering, $term)->sum(fn ($a) => count($a['user_ids'])),
            'duplicate_assessments' => $readiness->duplicateAssessments($offering, $term, $school)->count(),
        ];
        // A sheet prints no remarks, so missing ones do not keep it from being ready.
        if ($remarks && $files->cardsCarryRemarks()) {
            $enrollments = $offering->enrollments()->whereHas('student', fn ($q) => $q->where('archived', false))->pluck('id');
            $typed = ReportRemark::where('term_id', $term->id)->whereIn('enrollment_id', $enrollments)
                ->where(fn ($q) => $q->whereNotNull('conduct')->orWhereNotNull('general_remarks'))->count();
            $out['remarks_missing'] = $enrollments->count() - $typed;
        }

        return $out;
    }

    private function words(array $r): string
    {
        $parts = array_filter([
            ($r['incomplete_subjects'] ?? 0) ? "{$r['incomplete_subjects']} ".($r['incomplete_subjects'] === 1 ? 'subject' : 'subjects').' without every mark type' : null,
            ($r['empty_cells'] ?? 0) ? "{$r['empty_cells']} empty ".($r['empty_cells'] === 1 ? 'mark' : 'marks') : null,
            ($r['duplicate_assessments'] ?? 0) ? "{$r['duplicate_assessments']} ".($r['duplicate_assessments'] === 1 ? 'subject' : 'subjects').' with an extra assessment' : null,
            ($r['remarks_missing'] ?? 0) ? "{$r['remarks_missing']} ".($r['remarks_missing'] === 1 ? 'pupil' : 'pupils').' without remarks' : null,
            ($r['left_off'] ?? 0) ? "{$r['left_off']} ".($r['left_off'] === 1 ? 'pupil' : 'pupils').' left off, with no marks for the term' : null,
        ]);

        return $parts ? implode(', ', $parts) : 'ready';
    }

    private function json(array $data): int
    {
        $this->line(json_encode(['command' => 'reports', 'ok' => true] + $data + ['exit' => 0], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
