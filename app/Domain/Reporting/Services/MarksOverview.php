<?php

namespace App\Domain\Reporting\Services;

use App\Models\Assessment;
use App\Models\Offering;
use App\Models\School;
use App\Models\Term;
use Barryvdh\DomPDF\Facade\Pdf as PDF;
use Barryvdh\DomPDF\PDF as PdfDocument;
use Illuminate\Support\Collection;

/**
 * What a term's reports will be made of, for the school to hold next to its own
 * mark books before anything is printed: per class and subject how many tests and
 * exams there are, how many marks are empty or absent, and how many pupils get a
 * term mark. It follows the rules of the report itself (NewTermReportRepository).
 *
 * Counts only: never a pupil's name or mark, so it can be shared freely.
 */
class MarksOverview
{
    public function __construct(private ResultAnalysis $analysis) {}

    /**
     * One class: its subjects in the school's own order, and what to check.
     *
     * @return array{class:string, pupils:int, subjects:array<int,array>, checks:array<int,string>}
     */
    public function forClass(Offering $offering, Term $term, School $school): array
    {
        $pupils = $this->analysis->students($offering)->pluck('id');
        $types = $this->types($school);
        $markTypes = $school->termMarkTypes()->pluck('id');
        $bySubject = Assessment::where('offering_id', $offering->id)->where('term_id', $term->id)
            ->whereIn('assessment_type_id', $types->pluck('id'))
            ->with(['scores', 'subject'])->orderBy('date')->orderBy('id')->get()->toBase()
            ->groupBy('subject_id');
        $subjects = $this->analysis->subjects($offering, $term)->unique('id')->values();

        $checks = [];
        $rows = $subjects->map(function ($subject) use ($bySubject, $types, $markTypes, $pupils, &$checks) {
            $row = [
                'subject' => $subject->name, 'in_total' => $subject->countsTowardTotalResolved(),
                'types' => [], 'empty' => 0, 'absent' => 0, 'term_marks' => 0,
            ];
            $withMark = [];
            foreach ($types as $type) {
                $items = [];
                $having = collect();
                foreach (($bySubject[$subject->id] ?? collect())->where('assessment_type_id', $type->id) as $a) {
                    $scores = $a->scores->whereIn('user_id', $pupils);
                    if ($scores->isEmpty()) {
                        $checks[] = "{$subject->name}: {$a->name} has no marks yet.";

                        continue;
                    }
                    $absent = $scores->whereNull('score')->count();
                    $empty = $pupils->count() - $scores->count();
                    if ($empty) {
                        $checks[] = "{$subject->name}: {$a->name} has {$empty} empty ".($empty === 1 ? 'mark' : 'marks').'.';
                    }
                    if ($absent === $scores->count()) {
                        $checks[] = "{$subject->name}: in {$a->name} every pupil is absent.";
                    }
                    $row['empty'] += $empty;
                    $row['absent'] += $absent;
                    $having = $having->merge($scores->pluck('user_id'));
                    $items[] = ['name' => $a->name, 'out_of' => $a->max_score + 0];
                }
                $row['types'][$type->name] = $items;
                if ($markTypes->contains($type->id)) {
                    $withMark[] = $having->unique();
                }
            }
            // As on the report: a term mark needs a mark in every type it is made of.
            $row['term_marks'] = $withMark ? $pupils->filter(fn ($id) => collect($withMark)->every(fn ($ids) => $ids->contains($id)))->count() : 0;

            return $row;
        });

        $checks = [...$this->missing($rows, $types, $markTypes), ...$this->unusual($rows, $types), ...$checks];
        foreach ($bySubject->except($subjects->pluck('id')) as $other) {
            if ($other->contains(fn ($a) => $a->scores->isNotEmpty())) {
                $checks[] = ($other->first()->subject->name ?? 'A subject').' has marks, but is not on this class\'s list for the term, so it is not on the report.';
            }
        }

        return ['class' => $offering->displayName(), 'pupils' => $pupils->count(), 'subjects' => $rows->all(), 'checks' => $checks];
    }

    /** How this school makes the term mark, in words. */
    public function rule(School $school): string
    {
        $made = $school->termMarkTypes();
        if ($school->termMarkIsExamOnly() && $made->isNotEmpty()) {
            return "The {$this->lower($made->first()->name)} alone. Other marks are shown here but do not count for the report.";
        }

        return $made->map(fn ($t) => $t->name.' '.round($t->weight * 100, 1).'%')->implode(', ')
            .'. With more than one of a kind, their average counts.';
    }

    /** One PDF: with several classes a first page that puts them side by side, then a page per class. */
    public function pdf(Collection $offerings, Term $term, School $school): PdfDocument
    {
        $classes = $offerings->map(fn ($o) => $this->forClass($o, $term, $school))->values();

        return PDF::loadView('print.marks-overview', [
            'school' => $school, 'term' => $term, 'classes' => $classes,
            'year' => $offerings->first()?->schoolyear?->name,
            'types' => $this->types($school)->pluck('name'),
            'rule' => $this->rule($school),
        ])->setPaper('a4', 'landscape');
    }

    /** Every weighted type, also the ones that do not reach the term mark: the school did hold those tests. */
    private function types(School $school): Collection
    {
        return $school->assessmentTypes->where('weight', '>', 0)->values();
    }

    /** Subjects in the total that will have no term mark at all. */
    private function missing(Collection $rows, Collection $types, Collection $markTypes): array
    {
        $needed = $types->whereIn('id', $markTypes)->pluck('name');

        return $rows->flatMap(function ($row) use ($needed) {
            $gone = $needed->filter(fn ($name) => ! $row['types'][$name]);
            $any = collect($row['types'])->contains(fn ($items) => (bool) $items);
            if ($gone->isEmpty() || (! $any && ! $row['in_total'])) {
                return []; // complete, or a subject that is filled in by hand
            }

            return [$any
                ? "{$row['subject']} has no ".$gone->map(fn ($n) => $this->lower($n))->implode(' and no ').', so it gets no term mark.'
                : "{$row['subject']} has no marks this term."];
        })->all();
    }

    /** Subjects with fewer or more of a type than is usual in this class. */
    private function unusual(Collection $rows, Collection $types): array
    {
        $checks = [];
        foreach ($types as $type) {
            $counts = $rows->mapWithKeys(fn ($r) => [$r['subject'] => count($r['types'][$type->name])])->filter();
            // The number most subjects have; on a tie the higher one, so a missing test is what stands out.
            $usual = $counts->countBy()->sortKeysDesc()->sortDesc()->keys()->first();
            foreach ($counts->reject(fn ($n) => $n === $usual) as $subject => $n) {
                $checks[] = "{$subject} has {$n} {$this->lower($type->name)}".($n === 1 ? '' : 's').", where {$usual} is usual in this class.";
            }
        }

        return $checks;
    }

    private function lower(string $name): string
    {
        return mb_strtolower($name);
    }
}
