<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\AssessmentScore;
use App\Models\AssessmentType;
use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\Offering;
use App\Models\School;
use App\Models\Student;
use App\Models\Subject;
use App\Operations\SchoolReadiness;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * A grade whose marks are kept outside KUBO (often nursery): readiness asks
 * no subjects of its classes, usage names it apart from the quiet classes,
 * and term cards for every class leave it out.
 */
class GradeMarksTest extends TestCase
{
    use RefreshDatabase;

    private Grade $nursery;

    private string $out;

    private string $file;

    public function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2024-10-16 10:00');
        $school = School::factory()->create();
        $exam = AssessmentType::factory()->exam()->create(['school_id' => $school->id]);
        $maths = Subject::factory()->create(['name' => 'Mathematics', 'counts_toward_total' => true]);

        $grade1 = Grade::factory()->create(['name' => 'Grade 1']);
        $this->nursery = Grade::factory()->create(['name' => 'Nursery 1', 'marks_in_kubo' => false]);
        $graded = Offering::factory()->create(['schoolyear_id' => $this->schoolyear->id, 'grade_id' => $grade1->id, 'name' => 'A']);
        $graded->subjects($this->term->id)->save($maths, ['term_id' => $this->term->id]);
        $small = Offering::factory()->create(['schoolyear_id' => $this->schoolyear->id, 'grade_id' => $this->nursery->id, 'name' => 'A']);

        $assessment = Assessment::factory()->create(['assessment_type_id' => $exam->id, 'offering_id' => $graded->id,
            'term_id' => $this->term->id, 'subject_id' => $maths->id, 'max_score' => 100]);
        $pupil = Student::factory()->create(['first_name' => 'Awa', 'last_name' => 'Pupil']);
        Enrollment::factory()->create(['user_id' => $pupil->id, 'offering_id' => $graded->id]);
        AssessmentScore::factory()->create(['user_id' => $pupil->id, 'assessment_id' => $assessment->id, 'score' => 70]);
        Enrollment::factory()->create(['user_id' => Student::factory()->create()->id, 'offering_id' => $small->id]);

        $this->out = sys_get_temp_dir().'/kubo-grade-marks-'.uniqid();
        $this->file = tempnam(sys_get_temp_dir(), 'structure');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->out);
        @unlink($this->file);
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function subjectsItem(): array
    {
        return collect(SchoolReadiness::check())->firstWhere('key', 'subjects');
    }

    public function test_readiness_asks_no_subjects_of_a_grade_graded_elsewhere(): void
    {
        $item = $this->subjectsItem();
        $this->assertTrue($item['ok']);
        $this->assertSame('Every class with marks in KUBO has subjects (1 class keeps its marks outside KUBO).', $item['says']);

        $this->nursery->update(['marks_in_kubo' => true]);
        $item = $this->subjectsItem();
        $this->assertFalse($item['ok']);
        $this->assertSame('1 of 2 classes have no subjects: Nursery 1 A.', $item['says']);
    }

    public function test_usage_names_the_grade_apart_from_the_quiet_classes(): void
    {
        Artisan::call('kubo:usage', ['--json' => true]);
        $u = json_decode(Artisan::output(), true);

        $this->assertSame(['Nursery 1 - A'], $u['marks_outside']);
        $this->assertSame([], $u['quiet']);
        $nursery = collect($u['classes'])->firstWhere('class', 'Nursery 1 - A');
        $this->assertFalse($nursery['marks_in_kubo']);
        $this->assertNull($nursery['empty_marks']);

        Artisan::call('kubo:usage');
        $this->assertStringContainsString('Marks kept outside KUBO: Nursery 1 - A.', Artisan::output());
    }

    public function test_term_cards_for_every_class_leave_the_grade_out(): void
    {
        Artisan::call('kubo:reports');
        $this->assertMatchesRegularExpression('/Nursery 1 - A\s+1 pupils  marks kept outside KUBO/', Artisan::output());

        Artisan::call('kubo:reports', ['--all' => true, '--out' => $this->out, '--json' => true]);
        $r = json_decode(Artisan::output(), true);
        $this->assertSame(['Grade 1 - A'], array_column($r['files'], 'class'));
        $this->assertSame(['Nursery 1 - A'], $r['left_out']);

        // Blank books are filled in by hand, so the grade keeps them.
        Artisan::call('kubo:reports', ['--all' => true, '--book' => true, '--blank' => true, '--out' => $this->out.'/blank', '--json' => true]);
        $this->assertSame(['Grade 1 - A', 'Nursery 1 - A'], array_column(json_decode(Artisan::output(), true)['files'], 'class'));
    }

    public function test_the_structure_file_carries_it(): void
    {
        Artisan::call('kubo:structure');
        $s = json_decode(Artisan::output(), true);
        $this->assertSame(['Grade 1' => true, 'Nursery 1' => false], array_column($s['grades'], 'marks', 'name'));

        // Only the grades: a file may hold a part of the structure.
        $s['grades'][1]['marks'] = true;
        file_put_contents($this->file, json_encode(['grades' => $s['grades']]));
        Artisan::call('kubo:structure', ['file' => $this->file]);
        $out = Artisan::output();
        $this->assertStringContainsString('Nursery 1: marks entered in KUBO', $out);
        preg_match('/^digest: (\S+)/m', $out, $m);

        $this->assertSame(0, Artisan::call('kubo:structure', ['file' => $this->file, '--apply' => true, '--digest' => $m[1], '--by' => 'agent']));
        $this->assertTrue($this->nursery->fresh()->marks_in_kubo);
    }

    public function test_settings_turns_it_off_and_on(): void
    {
        $grade = Grade::factory()->create(['name' => 'Nursery 3']);
        $this->assertTrue($grade->fresh()->marks_in_kubo);

        $this->actingAs($this->headmaster)->post(route('settings.grade-marks', $grade), ['enabled' => '0'])->assertRedirect();
        $this->assertFalse($grade->fresh()->marks_in_kubo);

        $this->actingAs($this->headmaster)->post(route('settings.grade-marks', $grade), ['enabled' => '1'])->assertRedirect();
        $this->assertTrue($grade->fresh()->marks_in_kubo);
    }
}
