<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\AssessmentScore;
use App\Models\Attendance;
use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\LessonPlan;
use App\Models\Offering;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class UsageCommandTest extends TestCase
{
    use RefreshDatabase;

    private Offering $a;

    private Offering $b;

    public function setUp(): void
    {
        parent::setUp();
        $school = School::factory()->create(['name' => 'Test Lower Basic']);
        $grade = Grade::factory()->create(['name' => 'Grade 3']);
        $this->a = Offering::factory()->create(['schoolyear_id' => $this->schoolyear->id, 'grade_id' => $grade->id, 'name' => 'A']);
        $this->b = Offering::factory()->create(['schoolyear_id' => $this->schoolyear->id, 'grade_id' => $grade->id, 'name' => 'B']);

        $this->student->forceFill(['first_name' => 'Fatou', 'last_name' => 'Jallow', 'archived' => false])->save();
        $other = User::create(['first_name' => 'Lamin', 'last_name' => 'Ceesay', 'email' => 'lamin@example.test', 'password' => 'x']);
        Enrollment::create(['user_id' => $this->student->id, 'offering_id' => $this->a->id]);
        Enrollment::create(['user_id' => $other->id, 'offering_id' => $this->a->id]);

        $test = Assessment::factory()->create(['offering_id' => $this->a->id, 'term_id' => $this->term->id]);
        $exam = Assessment::factory()->create(['offering_id' => $this->a->id, 'term_id' => $this->term->id]);
        $old = Assessment::factory()->create(['offering_id' => $this->a->id, 'term_id' => $this->term->id]);

        // Two weeks from Monday 7 Oct, "today" Wednesday 16 Oct 2024.
        $this->at('2024-10-01 09:00', fn () => AssessmentScore::factory()->create(['user_id' => $other->id, 'assessment_id' => $old->id, 'score' => 4]));
        $this->at('2024-10-08 09:00', fn () => AssessmentScore::factory()->create(['user_id' => $this->student->id, 'assessment_id' => $test->id, 'score' => 7]));
        $this->at('2024-10-15 09:00', function () use ($exam, $other, $old) {
            AssessmentScore::factory()->create(['user_id' => $this->student->id, 'assessment_id' => $exam->id, 'score' => 5]);
            AssessmentScore::factory()->create(['user_id' => $other->id, 'assessment_id' => $exam->id, 'score' => null, 'absent' => true]);
            // a mark from the week before last, corrected this week
            AssessmentScore::where('user_id', $other->id)->where('assessment_id', $old->id)->update(['score' => 6, 'updated_at' => now()]);
            LessonPlan::create(['user_id' => $this->teacher->id, 'offering_id' => $this->a->id, 'subject_id' => Subject::factory()->create()->id, 'lesson_date' => '2024-10-15', 'topic' => 'Fractions']);
        });
        // One register is a class on a day, however many pupils it holds.
        $this->at('2024-10-15 08:00', function () use ($school, $other) {
            foreach ([$this->student->id, $other->id] as $id) {
                Attendance::factory()->create(['school_id' => $school->id, 'user_id' => $id, 'offering_id' => $this->a->id, 'date' => '2024-10-15']);
            }
            Attendance::factory()->create(['school_id' => $school->id, 'user_id' => $this->student->id, 'offering_id' => $this->a->id, 'date' => '2024-10-09']);
            Attendance::factory()->create(['school_id' => $school->id, 'user_id' => $this->student->id, 'offering_id' => $this->a->id, 'date' => '2024-09-20']);
        });

        Carbon::setTestNow('2024-10-16 10:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function at(string $when, callable $do): void
    {
        Carbon::setTestNow($when);
        $do();
        Carbon::setTestNow();
    }

    private function usage(array $args = []): array
    {
        Artisan::call('kubo:usage', $args + ['--json' => true]);

        return json_decode(Artisan::output(), true);
    }

    public function test_counts_each_week_from_when_records_were_saved(): void
    {
        $u = $this->usage(['--weeks' => 2]);

        $this->assertTrue($u['ok']);
        $this->assertSame(['2024-2025', 'Term 1', '2024-10-07', '2024-10-16'], [$u['year'], $u['term'], $u['from'], $u['to']]);
        $this->assertSame(['from' => '2024-10-07', 'marks' => 1, 'absent' => 0, 'changed' => 0, 'assessments' => 0, 'registers' => 1, 'lesson_plans' => 0, 'remarks' => 0, 'health' => 0], $u['weeks'][0]);
        $this->assertSame(['from' => '2024-10-14', 'marks' => 1, 'absent' => 1, 'changed' => 1, 'assessments' => 0, 'registers' => 1, 'lesson_plans' => 1, 'remarks' => 0, 'health' => 0], $u['weeks'][1]);
        $this->assertSame('2024-10-15', $u['last_entry']);
    }

    public function test_per_class_and_the_quiet_classes(): void
    {
        $u = $this->usage(['--weeks' => 2]);

        $this->assertSame([
            'class' => 'Grade 3 - A', 'marks_in_kubo' => true, 'pupils' => 2, 'marks' => 2, 'last_mark' => '2024-10-15',
            'registers' => 2, 'last_register' => '2024-10-15', 'lesson_plans' => 1, 'empty_marks' => 2,
        ], $u['classes'][0]);
        $this->assertSame(['class' => 'Grade 3 - B', 'marks_in_kubo' => true, 'pupils' => 0, 'marks' => 0, 'last_mark' => null, 'registers' => 0, 'last_register' => null, 'lesson_plans' => 0, 'empty_marks' => 0], $u['classes'][1]);
        $this->assertSame(['Grade 3 - B'], $u['quiet']);
    }

    public function test_the_text_names_classes_and_never_a_pupil(): void
    {
        Artisan::call('kubo:usage', ['--weeks' => 2]);
        $out = Artisan::output();

        $this->assertStringContainsString('Test Lower Basic, 2024-2025, Term 1.', $out);
        $this->assertStringContainsString('Week by week, from Monday 7 Oct to today:', $out);
        $this->assertMatchesRegularExpression('/marks entered\s+1\s+1\n/', $out);
        $this->assertStringContainsString('Nothing entered in 2 weeks: Grade 3 - B.', $out);
        foreach (['Fatou', 'Jallow', 'Lamin', 'Ceesay'] as $name) {
            $this->assertStringNotContainsString($name, $out);
        }
    }

    public function test_brief_is_one_line(): void
    {
        $this->artisan('kubo:usage', ['--brief' => true, '--weeks' => 2])
            ->expectsOutput('this week 1 marks, 1 registers; last 2 weeks 2 marks, 2 registers, 1 lesson plans; last entry 2024-10-15')
            ->assertSuccessful();
    }

    public function test_weeks_must_be_a_number_of_weeks(): void
    {
        $this->artisan('kubo:usage', ['--weeks' => '0'])->assertExitCode(2);
        $this->artisan('kubo:usage', ['--weeks' => 'four'])->assertExitCode(2);
        $this->assertSame(2, $this->usage(['--weeks' => '60'])['exit']);
    }
}
