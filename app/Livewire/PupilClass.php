<?php

namespace App\Livewire;

use App\Models\Offering;
use App\Models\User;
use App\Operations\PupilPlacement;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Livewire\Component;
use RuntimeException;

/**
 * The pupil's class on their page, for the office: move to another class of the
 * same year, mark as left the school, or back. Each change is first said in
 * words (the preview of kubo:pupil) and done only on a second click, through
 * the same operation, so it leaves the same receipt.
 */
class PupilClass extends Component
{
    public User $user;

    /** move | left | back while a change waits for its confirmation. */
    public ?string $change = null;

    public ?int $to = null;

    public ?string $digest = null;

    public array $lines = [];

    public ?string $done = null;

    public ?string $problem = null;

    public function mount(User $user): void
    {
        $this->user = $user;
    }

    public function ask(string $change): void
    {
        $this->authorizeOffice();
        $this->reset('lines', 'digest', 'done', 'problem', 'to');
        $this->change = in_array($change, PupilPlacement::CHANGES, true) ? $change : null;
        if ($this->change !== 'move') {
            $this->check();
        }
    }

    /** Say what the change would do; for a move, once a class is chosen. */
    public function check(): void
    {
        $this->authorizeOffice();
        $this->reset('lines', 'digest', 'problem');
        if (! $this->change || ($this->change === 'move' && ! $this->to)) {
            return;
        }
        try {
            $e = PupilPlacement::preview($this->user->fresh(), $this->change, $this->target());
            $this->lines = PupilPlacement::lines($e, 'This pupil');
            $this->digest = $e['nothing'] ? null : $e['digest'];
        } catch (InvalidArgumentException $e) {
            $this->problem = $e->getMessage();
        }
    }

    public function updatedTo(): void
    {
        $this->check();
    }

    public function confirm(): void
    {
        $this->authorizeOffice();
        if (! $this->change || ! $this->digest) {
            return;
        }
        $me = Auth::user();
        try {
            $receipt = PupilPlacement::apply($this->user->fresh(), $this->change, $this->target(), $this->digest, "user:{$me->id} {$me->first_name} {$me->last_name}");
            $this->done = match ($this->change) {
                'move' => "Moved to {$receipt->effect['to']}.",
                'left' => 'Marked as left the school.',
                'back' => "Back in school, in {$receipt->effect['class']}.",
            };
            $this->user->refresh();
            $this->reset('change', 'to', 'digest', 'lines');
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->problem = $e->getMessage();
        }
    }

    public function cancel(): void
    {
        $this->reset('change', 'to', 'digest', 'lines', 'problem');
    }

    public function render()
    {
        $enrollment = PupilPlacement::enrollment($this->user);
        $class = $enrollment?->offering()->with('grade', 'schoolyear')->first();

        return view('livewire.pupil-class', [
            'office' => (bool) Auth::user()?->hasAnyRole(['headmaster', 'admin']),
            'class' => $class,
            'classes' => $class ? PupilPlacement::classes($class->schoolyear_id)->reject(fn ($o) => $o->id === $class->id) : collect(),
        ]);
    }

    private function target(): ?Offering
    {
        return $this->change === 'move' && $this->to ? Offering::find($this->to) : null;
    }

    private function authorizeOffice(): void
    {
        abort_unless(Auth::user()?->hasAnyRole(['headmaster', 'admin']), 403);
    }
}
