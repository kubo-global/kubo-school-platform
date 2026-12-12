<?php

namespace Tests\Feature;

use App\Models\Grade;
use App\Models\Offering;
use App\Models\Subject;
use App\Models\Term;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Term::current() was "start <= now and end <= now", the first term that had
 * already ended, never the one running.
 */
class TermCurrentTest extends TestCase
{
    use RefreshDatabase;

    private Term $t2;

    private Term $t3;

    public function setUp(): void
    {
        parent::setUp();
        // TestCase made Term 1: 2024-09-01 to 2024-12-31.
        $this->t2 = Term::create(['name' => 'Term 2', 'start' => '2025-01-06', 'end' => '2025-04-04', 'schoolyear_id' => $this->schoolyear->id]);
        $this->t3 = Term::create(['name' => 'Term 3', 'start' => '2025-04-22', 'end' => '2025-07-18', 'schoolyear_id' => $this->schoolyear->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_it_is_the_term_running_today(): void
    {
        Carbon::setTestNow('2025-02-10');
        $this->assertSame($this->t2->id, Term::current()->id);

        Carbon::setTestNow('2025-07-18 10:00');
        $this->assertSame($this->t3->id, Term::current()->id);
    }

    public function test_in_a_holiday_it_is_the_term_that_ended_last(): void
    {
        Carbon::setTestNow('2025-04-10');
        $this->assertSame($this->t2->id, Term::current()->id);

        Carbon::setTestNow('2025-08-15');
        $this->assertSame($this->t3->id, Term::current()->id);
    }

    public function test_before_any_term_it_is_the_first(): void
    {
        Carbon::setTestNow('2024-08-01');
        $this->assertSame($this->term->id, Term::current()->id);
    }

    public function test_without_terms_it_is_null(): void
    {
        Term::query()->delete();
        $this->assertNull(Term::current());
    }

    public function test_a_class_lists_the_subjects_of_the_term_running_today(): void
    {
        $class = Offering::factory()->create(['schoolyear_id' => $this->schoolyear->id, 'grade_id' => Grade::factory()->create(['name' => 'Grade 1'])->id]);
        $english = Subject::create(['name' => 'English']);
        $french = Subject::create(['name' => 'French']);
        $class->subjects($this->term)->attach($english->id, ['term_id' => $this->term->id]);
        $class->subjects($this->t2)->attach($french->id, ['term_id' => $this->t2->id]);

        Carbon::setTestNow('2025-02-10');
        $this->assertSame(['French'], $class->subjects()->pluck('name')->all());
    }
}
