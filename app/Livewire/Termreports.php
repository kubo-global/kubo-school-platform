<?php

namespace App\Livewire;

use App\Models\Offering;
use App\Models\Schoolyear;
use Livewire\Component;
use Livewire\Attributes\Computed;

class Termreports extends Component
{
    public $selectedSchoolyear = 0;
    public $selectedTerm = 0;
    // A class (offering), not a grade: a grade can have several classes.
    public $selectedOffering = 0;
    

    public function mount()
    {
        $schoolyear = Schoolyear::orderBy('id', 'desc')->first();
        $this->selectedSchoolyear = $schoolyear->id;

        // Default to the term staff are actually working in: the one containing
        // today, else the latest term that has started (between/after terms),
        // else the year's first. Hard-defaulting to Term 1 made every report
        // visit start two clicks away from the current term.
        $terms = $schoolyear->terms()->orderBy('start')->get();
        $now = now();
        $current = $terms->first(fn ($t) => $t->start <= $now && $t->end >= $now)
            ?? $terms->reverse()->first(fn ($t) => $t->start <= $now)
            ?? $terms->first();
        $this->selectedTerm = $current->id ?? 0;

        $this->selectedOffering = $this->offerings->first()?->id ?? 0;
    }

    /** Classes belong to a year: another year starts on its first class. */
    public function updatedSelectedSchoolyear()
    {
        unset($this->offerings);
        $this->selectedOffering = $this->offerings->first()?->id ?? 0;
    }

    /** The selected class, only if it belongs to the selected year. */
    private function offering(): ?Offering
    {
        return Offering::inSchoolyear($this->selectedSchoolyear)->find($this->selectedOffering);
    }

    #[Computed]
    public function schoolyears()
    {
        return Schoolyear::orderBy('id', 'desc')->get();
    }

    #[Computed]
    public function terms()
    {
        return Schoolyear::find($this->selectedSchoolyear)?->terms ?? collect();
    }

    #[Computed]
    public function offerings()
    {
        return Offering::inSchoolyear($this->selectedSchoolyear)->with('grade')->get()
            ->sortBy(fn ($o) => $o->displayName(), SORT_NATURAL)->values();
    }

    public function generateReport()
    {
        $offering = $this->offering();

        if (! $offering) {
            return;
        }

        return $this->redirect(route('term-report.print-for-class', [
            'offering' => $offering->id,
            'termId' => $this->selectedTerm,
        ]));
    }

    public function prepareReports()
    {
        $offering = $this->offering();

        if (! $offering) {
            return;
        }

        return $this->redirect(route('term-report.prepare', [
            'offering' => $offering->id,
            'term' => $this->selectedTerm,
        ]));
    }

    public function render()
    {
        return view('livewire.termreport.index');
    }
}
