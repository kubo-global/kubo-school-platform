<?php

namespace App\Livewire;

use App\Models\Offering;
use App\Models\Schoolyear;
use App\Operations\ClassImport;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Bulk student import: upload a class list (CSV) -> validate -> preview ->
 * confirm. Nothing is written until the preview is confirmed, and the preview
 * says per row exactly what will happen (add / already enrolled / error), so a
 * school can load a whole class from a prepared list without raw database work.
 *
 * CSV: one pupil per line, "first name(s), last name [, gender [, birth date]]".
 * A header row is detected and skipped. Gender m/f is optional (used by the
 * boy/girl analyses); birth date is optional (YYYY-MM-DD).
 */
class StudentImport extends Component
{
    use WithFileUploads;

    public $file = null;

    public ?int $offeringId = null;

    /** @var array<int, array{line:int,first:string,last:string,gender:?string,birth:?string,status:string,note:string}> */
    public array $rows = [];

    public bool $imported = false;

    public int $importedCount = 0;

    public function updatedFile(): void
    {
        $this->imported = false;
        $this->validate(['file' => 'file|max:2048|mimes:csv,txt']);
        $this->parse();
    }

    public function updatedOfferingId(): void
    {
        // Re-check duplicates against the newly chosen class.
        if ($this->rows) {
            $this->revalidate();
        }
    }

    private function parse(): void
    {
        $this->rows = ClassImport::parse($this->file->get());
        $this->revalidate();
    }

    private function revalidate(): void
    {
        $this->rows = ClassImport::check($this->rows, $this->offeringId);
    }

    public function confirm(): void
    {
        abort_unless(auth()->user()?->hasAnyRole(['headmaster', 'admin']), 403);

        $offering = Offering::findOrFail($this->offeringId);

        // All-or-nothing: any problem line blocks the whole import (the UI says
        // so, and this enforces it server-side) — a typo must never half-land.
        if (array_filter($this->rows, fn ($r) => $r['status'] === 'error')) {
            return;
        }
        $toAdd = array_filter($this->rows, fn ($r) => $r['status'] === 'ok');
        if (! $toAdd) {
            return;
        }

        // The same preview and apply as `kubo:import`, so the screen leaves the
        // same receipt (counts, no names) and the same all-or-nothing rule holds.
        $csv = $this->file->get();
        $user = auth()->user();
        ClassImport::apply($csv, $offering, ClassImport::preview($csv, $offering)['digest'], "user:{$user->id} {$user->first_name} {$user->last_name}");

        $this->importedCount = count($toAdd);
        $this->imported = true;
        $this->rows = [];
        $this->file = null;
    }

    public function render()
    {
        $year = Schoolyear::current() ?? Schoolyear::orderByDesc('id')->first();
        $offerings = $year
            ? Offering::where('schoolyear_id', $year->id)->with('grade')->get()
                ->sortBy(fn ($o) => \App\Models\Grade::sortKey($o->grade?->name).'-'.$o->name)->values()
            : collect();

        return view('livewire.student-import', [
            'offerings' => $offerings,
            'okCount' => count(array_filter($this->rows, fn ($r) => $r['status'] === 'ok')),
            'errorCount' => count(array_filter($this->rows, fn ($r) => $r['status'] === 'error')),
            'skipCount' => count(array_filter($this->rows, fn ($r) => $r['status'] === 'skip')),
        ]);
    }
}
