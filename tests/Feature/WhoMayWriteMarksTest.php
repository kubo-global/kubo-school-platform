<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\AssessmentScore;
use App\Models\Offering;
use App\Models\Term;
use App\Models\User;
use Database\Seeders\GovernmentSchoolSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Changing, deleting and clearing marks: only in a class you teach, only in an open term. */
class WhoMayWriteMarksTest extends TestCase
{
    use RefreshDatabase;

    private Offering $class;

    private Term $openTerm;

    private Assessment $exam;

    private User $stranger;

    private User $classTeacher;

    public function setUp(): void
    {
        parent::setUp();
        $this->seed(GovernmentSchoolSeeder::class);
        $this->class = Offering::where('name', 'A')->whereHas('grade', fn ($q) => $q->where('name', 'Grade 6'))->firstOrFail();
        $this->openTerm = Term::where('name', 'Term 2')->firstOrFail();
        $this->exam = Assessment::where('offering_id', $this->class->id)->where('term_id', $this->openTerm->id)
            ->whereMonth('date', 4)->whereHas('scores')->firstOrFail();
        // open for as long as the test runs, whatever today is
        $this->openTerm->update(['end' => now()->addMonth(), 'locked_at' => null]);

        $this->stranger = $this->staff('teacher');
        $this->classTeacher = $this->staff('teacher');
        DB::table('teacher_offering')->insert(['user_id' => $this->classTeacher->id, 'offering_id' => $this->class->id, 'principal' => false]);
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function clear(User $user)
    {
        return $this->actingAs($user)->post(route('term-grid.clear', $this->class), ['term' => $this->openTerm->id, 'month' => '2026-04']);
    }

    private function marks(): int
    {
        return AssessmentScore::where('assessment_id', $this->exam->id)->count();
    }

    #[Test]
    public function a_teacher_of_another_class_cannot_change_delete_or_clear_marks(): void
    {
        $marks = $this->marks();
        $score = $this->exam->scores->first();
        $this->assertGreaterThan(0, $marks);

        $this->actingAs($this->stranger);
        $this->get(route('reporting.assessment.scores', $this->exam))->assertForbidden();
        $this->get(route('reporting.assessment.edit', $this->exam))->assertForbidden();
        $this->post(route('reporting.assessment.saveScores', $this->exam), ['scores' => [$score->user_id => 1]])->assertForbidden();
        $this->post(route('reporting.assessment.finalize', $this->exam))->assertForbidden();
        $this->delete(route('reporting.assessment.delete', $this->exam))->assertForbidden();
        $this->clear($this->stranger)->assertForbidden();

        $this->assertSame($marks, $this->marks());
        $this->assertEquals($score->score, $score->fresh()->score);
    }

    #[Test]
    public function a_teacher_with_one_subject_cannot_clear_the_whole_class(): void
    {
        $marks = $this->marks();
        $other = DB::table('subject_term_offering')->where('offering_id', $this->class->id)
            ->where('subject_id', '!=', $this->exam->subject_id)->value('subject_id');
        DB::table('teacher_assignments')->insert(['user_id' => $this->stranger->id, 'offering_id' => $this->class->id,
            'subject_id' => $other, 'is_class_teacher' => false, 'created_at' => now(), 'updated_at' => now()]);

        $this->clear($this->stranger)->assertForbidden();
        $this->assertSame($marks, $this->marks());
    }

    #[Test]
    public function the_class_teacher_and_the_oversight_roles_can_change_marks(): void
    {
        $pupil = $this->exam->scores->first()->user_id;

        foreach ([$this->classTeacher, $this->staff('headmaster'), $this->staff('admin'), $this->staff('assistant_coordinator')] as $i => $user) {
            $this->actingAs($user);
            $this->get(route('reporting.assessment.scores', $this->exam))->assertOk();
            $this->post(route('reporting.assessment.saveScores', $this->exam), ['scores' => [$pupil => 20 + $i]])->assertRedirect();
            $this->assertEquals(20 + $i, AssessmentScore::where('assessment_id', $this->exam->id)->where('user_id', $pupil)->value('score'));
        }
    }

    #[Test]
    public function marks_in_a_closed_term_are_not_cleared_by_a_teacher(): void
    {
        $this->openTerm->update(['locked_at' => now()]);
        $marks = $this->marks();

        $this->clear($this->classTeacher)->assertForbidden();
        $this->assertSame($marks, $this->marks());
    }

    #[Test]
    public function nobody_clears_a_period_on_a_school_server(): void
    {
        // outside the test environment Laravel wants the form's token, which is not what this is about
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
        $this->app['env'] = 'production';
        $marks = $this->marks();

        $this->clear($this->staff('headmaster'))->assertNotFound();
        $this->assertSame($marks, $this->marks());
    }

    #[Test]
    public function on_a_test_school_the_class_teacher_can_clear_a_period(): void
    {
        $this->clear($this->classTeacher)->assertRedirect();
        $this->assertSame(0, $this->marks());
    }
}
