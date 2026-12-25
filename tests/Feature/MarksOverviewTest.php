<?php

namespace Tests\Feature;

use App\Domain\Reporting\Services\MarksOverview;
use App\Models\Assessment;
use App\Models\AssessmentScore;
use App\Models\AssessmentType;
use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\Offering;
use App\Models\School;
use App\Models\SchoolConfig;
use App\Models\Student;
use App\Models\Subject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** What the reports will be made of, in counts, for the school to check before they are made. */
class MarksOverviewTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private Offering $class;

    private array $pupils = [];

    private array $types = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->school = School::first() ?? School::factory()->create();
        AssessmentType::where('school_id', $this->school->id)->delete();
        foreach (['Test' => 0.25, 'Exam' => 0.75, 'NAT' => 0] as $name => $weight) {
            $this->types[$name] = AssessmentType::factory()->create(['school_id' => $this->school->id, 'name' => $name, 'weight' => $weight, 'display_order' => count($this->types)]);
        }
        $this->class = $this->newClass('A');
        foreach (['Awakening', 'Bintasunshine', 'Chernomorning'] as $name) {
            $this->pupils[] = $pupil = Student::factory()->create(['first_name' => $name, 'last_name' => 'Pupil']);
            Enrollment::factory()->create(['user_id' => $pupil->id, 'offering_id' => $this->class->id]);
        }
    }

    private function newClass(string $name): Offering
    {
        $grade = Grade::firstWhere('name', 'Grade 3') ?? Grade::factory()->create(['name' => 'Grade 3']);

        return Offering::factory()->create(['schoolyear_id' => $this->schoolyear->id, 'grade_id' => $grade->id, 'name' => $name]);
    }

    private function subject(string $name, bool $counts = true): Subject
    {
        $subject = Subject::factory()->create(['name' => $name, 'counts_toward_total' => $counts]);
        $this->class->subjects($this->term->id)->save($subject, ['term_id' => $this->term->id]);

        return $subject;
    }

    /** A mark per pupil: a number, 'x' for absent, null for an empty cell. */
    private function marks(Subject $subject, string $type, string $name, array $marks): void
    {
        $assessment = Assessment::factory()->create(['assessment_type_id' => $this->types[$type]->id, 'offering_id' => $this->class->id,
            'term_id' => $this->term->id, 'subject_id' => $subject->id, 'max_score' => 100, 'name' => $name]);
        foreach ($marks as $i => $mark) {
            if ($mark !== null) {
                AssessmentScore::factory()->create(['user_id' => $this->pupils[$i]->id, 'assessment_id' => $assessment->id,
                    'score' => $mark === 'x' ? null : $mark, 'absent' => $mark === 'x']);
            }
        }
    }

    private function overview(): array
    {
        return app(MarksOverview::class)->forClass($this->class, $this->term, $this->school->fresh());
    }

    private function row(array $overview, string $subject): array
    {
        return collect($overview['subjects'])->firstWhere('subject', $subject);
    }

    #[Test]
    public function it_counts_tests_exams_empty_and_absent_marks_per_subject(): void
    {
        $maths = $this->subject('Mathematics');
        $this->marks($maths, 'Test', 'Test 1', [50, 'x', 70]);
        $this->marks($maths, 'Test', 'Test 2', [50, 60, null]);
        $this->marks($maths, 'Exam', 'Exam', [50, 60, 70]);
        $this->marks($maths, 'NAT', 'NAT', [50, 60, 70]);

        $overview = $this->overview();
        $row = $this->row($overview, 'Mathematics');

        $this->assertSame(['Test', 'Exam'], array_keys($row['types']), 'the national test is no part of a term');
        $this->assertSame(['Test 1', 'Test 2'], array_column($row['types']['Test'], 'name'));
        $this->assertSame([1, 1, 3], [$row['empty'], $row['absent'], $row['term_marks']]);
        $this->assertSame(['Mathematics: Test 2 has 1 empty mark.'], $overview['checks']);
    }

    #[Test]
    public function it_points_at_what_would_fall_off_the_report(): void
    {
        foreach (['English', 'Mathematics'] as $name) {
            $s = $this->subject($name);
            $this->marks($s, 'Test', 'Test 1', [50, 60, 70]);
            $this->marks($s, 'Test', 'Test 2', [50, 60, 70]);
            $this->marks($s, 'Exam', 'Exam', [50, 60, 70]);
        }
        $science = $this->subject('Science');
        $this->marks($science, 'Test', 'Test 1', [50, 60, 70]);
        $this->subject('Verbal');
        $this->subject('Art', false);
        $french = Subject::factory()->create(['name' => 'French']);
        $this->marks($french, 'Exam', 'Exam', [50, 60, 70]);

        $overview = $this->overview();

        $this->assertSame([
            'Science has no exam, so it gets no term mark.',
            'Verbal has no marks this term.',
            'Science has 1 test, where 2 is usual in this class.',
            "French has marks, but is not on this class's list for the term, so it is not on the report.",
        ], $overview['checks'], 'a subject filled in by hand, such as Art, is not a gap');
        $this->assertSame(0, $this->row($overview, 'Science')['term_marks']);
    }

    /** The number of term marks is the report's own: a pupil without a test or an exam gets none. */
    #[Test]
    public function the_term_marks_are_the_ones_the_report_gives(): void
    {
        $maths = $this->subject('Mathematics');
        $this->marks($maths, 'Test', 'Test 1', [50, null, 'x']);
        $this->marks($maths, 'Exam', 'Exam', [50, 60, 70]);

        $given = fn () => $this->class->enrollments()->get()->filter(fn ($e) => (new \App\Domain\Reporting\Repositories\NewTermReportRepository($e, $this->term, $this->school->fresh()))
            ->getReportData()['results']['subjectResults']['Mathematics']['hasScores'])->count();

        $this->assertSame(2, $given());
        $this->assertSame(2, $this->row($this->overview(), 'Mathematics')['term_marks']);

        // With the exam alone as the term mark, the missing test no longer matters.
        SchoolConfig::updateOrCreate(['school_id' => $this->school->id, 'key' => SchoolConfig::TERM_MARK], ['value' => 'exam']);
        $this->assertSame(3, $given());
        $this->assertSame(3, $this->row($this->overview(), 'Mathematics')['term_marks']);
        $this->assertStringStartsWith('The exam alone.', app(MarksOverview::class)->rule($this->school->fresh()));
    }

    #[Test]
    public function a_pupil_who_left_is_not_counted(): void
    {
        $maths = $this->subject('Mathematics');
        $this->marks($maths, 'Test', 'Test 1', [50, 60, null]);
        $this->marks($maths, 'Exam', 'Exam', [50, 60, null]);
        $this->pupils[2]->forceFill(['archived' => true])->save();

        $overview = $this->overview();
        $this->assertSame([2, [], 0], [$overview['pupils'], $overview['checks'], $this->row($overview, 'Mathematics')['empty']]);
    }

    #[Test]
    public function the_screen_and_the_command_give_the_file_without_names(): void
    {
        $maths = $this->subject('Mathematics');
        $this->marks($maths, 'Test', 'Test 1', [50, 60, null]);
        $this->marks($maths, 'Exam', 'Exam', [50, 60, 70]);
        $this->newClass('B');
        $out = sys_get_temp_dir().'/kubo-overview-test-'.uniqid();

        $screen = $this->actingAs($this->headmaster)->get(route('term-grid.marks-overview', [$this->class, 'term' => $this->term->id]));
        $screen->assertOk();
        $text = $this->pdfText($screen->getContent());
        $this->assertStringContainsString('Mathematics', $text);
        $this->assertStringNotContainsString('Bintasunshine', $text);
        $this->actingAs($this->headmaster)->get(route('term-report.prepare', ['offering' => $this->class, 'term' => $this->term->id]))->assertSee('Marks overview (PDF)');
        $this->actingAs($this->headmaster)->get(route('term-grid.overview', ['offering' => $this->class, 'term' => $this->term->id]))->assertSee('Marks overview (PDF)');

        $this->assertSame(0, Artisan::call('kubo:reports', ['--all' => true, '--overview' => true, '--out' => $out]));
        $said = Artisan::output();
        $this->assertStringContainsString('    - Mathematics: Test 1 has 1 empty mark.', $said);
        $this->assertStringContainsString("folder: {$out}\n", $said);
        $file = $out.'/Marks overview all classes Term 1.pdf';
        $this->assertFileExists($file);
        $this->assertStringNotContainsString('Bintasunshine', $said.$this->pdfText(file_get_contents($file)));

        Artisan::call('kubo:reports', ['class' => 'Grade 3 - A', '--overview' => true, '--out' => $out, '--json' => true]);
        $json = json_decode(Artisan::output(), true);
        $this->assertSame(['marks overview', 3], [$json['kind'], $json['classes'][0]['pupils']]);
        $this->assertSame(1, Artisan::call('kubo:reports', ['--all' => true, '--overview' => true, '--book' => true]));
        File::deleteDirectory($out);
    }
}
