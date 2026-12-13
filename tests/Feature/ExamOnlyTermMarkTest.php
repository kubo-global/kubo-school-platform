<?php

namespace Tests\Feature;

use App\Domain\Reporting\Repositories\NewTermReportRepository;
use App\Domain\Reporting\Services\PositionService;
use App\Domain\Reporting\Services\ReportReadiness;
use App\Domain\Reporting\Services\ResultAnalysis;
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
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A school that tests every month but whose term report carries the exam alone
 * (Ass and Total left empty, the exam mark is the subject's mark, the subject
 * marks add up to the page total). Marks below are invented.
 */
class ExamOnlyTermMarkTest extends TestCase
{
    use RefreshDatabase;

    private School $school;
    private Offering $offering;
    private AssessmentType $test;
    private AssessmentType $exam;

    /** Seven subjects, as on a Grade 1 report book page. */
    private const SUBJECTS = ['English', 'Mathematics', 'Handwriting', 'Integrated', 'I.R.K.', 'Spellings', 'Arts & Craft'];

    public function setUp(): void
    {
        parent::setUp();

        $this->school = School::factory()->create();
        $this->test = AssessmentType::factory()->test()->create(['school_id' => $this->school->id, 'display_order' => 1]);
        $this->exam = AssessmentType::factory()->exam()->create(['school_id' => $this->school->id, 'display_order' => 2]);

        $this->offering = Offering::factory()->create([
            'schoolyear_id' => $this->schoolyear->id,
            'grade_id' => Grade::factory()->create(['name' => 'Grade 1'])->id,
        ]);
        foreach (self::SUBJECTS as $name) {
            $subject = Subject::factory()->create(['name' => $name, 'counts_toward_total' => true]);
            $this->offering->subjects($this->term->id)->save($subject, ['term_id' => $this->term->id]);
        }
    }

    private function examOnly(): void
    {
        SchoolConfig::create(['school_id' => $this->school->id, 'key' => SchoolConfig::TERM_MARK, 'value' => 'exam']);
        $this->school->unsetRelation('configs');
    }

    /** A pupil with the given exam marks per subject (out of 100), and optionally a monthly test in each. */
    private function pupil(string $first, array $examMarks, ?int $testMark = null): Enrollment
    {
        $student = Student::factory()->create(['first_name' => $first, 'last_name' => 'Pupil']);
        $enrollment = Enrollment::factory()->create(['user_id' => $student->id, 'offering_id' => $this->offering->id]);

        foreach (self::SUBJECTS as $i => $name) {
            $subject = Subject::where('name', $name)->first();
            $this->score($this->exam, $subject, 'Exam', $student->id, $examMarks[$i]);
            if ($testMark !== null) {
                $this->score($this->test, $subject, 'October Test', $student->id, $testMark);
            }
        }

        return $enrollment;
    }

    private function score(AssessmentType $type, Subject $subject, string $name, int $userId, int $mark): void
    {
        $assessment = Assessment::firstOrCreate(
            ['assessment_type_id' => $type->id, 'offering_id' => $this->offering->id, 'term_id' => $this->term->id, 'subject_id' => $subject->id, 'name' => $name],
            ['max_score' => 100],
        );
        AssessmentScore::factory()->create(['user_id' => $userId, 'assessment_id' => $assessment->id, 'score' => $mark]);
    }

    private function report(Enrollment $enrollment)
    {
        return (new NewTermReportRepository($enrollment, $this->term, $this->school))->getReportData();
    }

    #[Test]
    public function the_term_mark_is_the_exam_mark_and_the_tests_count_for_nothing(): void
    {
        $this->examOnly();
        // Invented marks; a monthly test of 20 in every subject must not move anything.
        $enrollment = $this->pupil('Awa', [88, 72, 45, 81, 96, 63, 39], testMark: 20);

        $results = $this->report($enrollment)['results'];

        $this->assertEquals(88, $results['subjectResults']['English']['subjectTotal']);
        $this->assertEquals(39, $results['subjectResults']['Arts & Craft']['subjectTotal']);
        $this->assertEquals(484, $results['total']);           // 88+72+45+81+96+63+39
        $this->assertEquals(69, $results['average']);        // 484 / 7 = 69.14
    }

    #[Test]
    public function an_exam_without_tests_still_gives_a_term_mark(): void
    {
        $enrollment = $this->pupil('Awa', [88, 72, 45, 81, 96, 63, 39]);

        // Weighted (the default): no test means no subject total, so the page is empty.
        $this->assertEquals(0, $this->report($enrollment)['results']['total']);

        $this->examOnly();
        $this->assertEquals(484, $this->report($enrollment)['results']['total']);
    }

    #[Test]
    public function the_weighted_term_mark_is_unchanged(): void
    {
        $enrollment = $this->pupil('Awa', [88, 72, 45, 81, 96, 63, 39], testMark: 20);

        // 25% of the test (20 -> 5) plus 75% of the exam (88 -> 66).
        $this->assertEquals(71, $this->report($enrollment)['results']['subjectResults']['English']['subjectTotal']);
    }

    #[Test]
    public function positions_and_the_term_analysis_follow_the_exam(): void
    {
        $this->examOnly();
        // Bintu has the better tests but the weaker exam: with the exam alone she is second.
        $this->pupil('Awa', [88, 72, 45, 81, 96, 63, 39], testMark: 10);
        $this->pupil('Bintu', [80, 70, 40, 80, 90, 60, 30], testMark: 100);

        $ranked = (new PositionService)->rankedReports($this->offering, $this->term, $this->school);
        $this->assertSame(['Awa', 'Bintu'], $ranked->pluck('student.first_name')->all());
        $this->assertSame([1, 2], $ranked->pluck('position')->all());

        // English: 88 and 80, both mastery on the exam marks (the tests would pull Awa down).
        $english = (new ResultAnalysis)->forTerm($this->offering, $this->term, $this->school)['analysis']
            ->first(fn ($row) => $row['subject']->name === 'English');
        $this->assertSame(2, $english['overall']['mastery']);
        $this->assertSame(84, $english['overall']['average']);
    }

    #[Test]
    public function a_subject_without_tests_is_not_flagged_as_incomplete(): void
    {
        $this->pupil('Awa', [88, 72, 45, 81, 96, 63, 39]);
        $readiness = new ReportReadiness;

        $this->assertCount(7, $readiness->incompleteSubjects($this->offering, $this->term, $this->school));

        $this->examOnly();
        $this->assertCount(0, $readiness->incompleteSubjects($this->offering, $this->term, $this->school));
    }

    #[Test]
    public function the_albreda_card_writes_the_exam_mark_under_exam_and_the_total_at_its_foot(): void
    {
        $this->examOnly();
        $enrollment = $this->pupil('Awa', [88, 72, 45, 81, 96, 63, 39], testMark: 20);

        $html = view('print.termReport-albreda', ['reports' => [$this->report($enrollment)]])->render();

        $this->assertStringNotContainsString('Ass (25)', $html);
        $this->assertStringNotContainsString('Exam (75)', $html);
        // English row: blank Ass, 88 under Exam, blank Total.
        $this->assertMatchesRegularExpression('#English</td>\s*<td></td>\s*<td[^>]*>88</td>\s*<td></td>#', $html);
        // Foot: the page total under Exam.
        $this->assertMatchesRegularExpression('#Total</td>\s*<td></td>\s*<td[^>]*>484</td>\s*<td></td>#', $html);
    }

    #[Test]
    public function the_albreda_card_prints_the_position_and_the_class_size(): void
    {
        $this->examOnly();
        // Invented marks. Totals: Awa 484, Binta 490, Ebrima 484 (tied with Awa).
        $awa = $this->pupil('Awa', [88, 72, 45, 81, 96, 63, 39], testMark: 20);
        $this->pupil('Binta', [90, 70, 50, 80, 90, 60, 50], testMark: 99);
        $ebrima = $this->pupil('Ebrima', [80, 80, 45, 81, 96, 63, 39]);

        $ranked = (new PositionService())->rankedReports($this->offering, $this->term, $this->school)->keyBy('student_id');
        $html = view('print.termReport-albreda', [
            'reports' => [$this->report($awa), $this->report($ebrima)],
            'positions' => $ranked,
            'classSize' => $ranked->count(),
        ])->render();

        // Binta first on the exam alone (her test of 99 counts for nothing); Awa and Ebrima share second.
        $this->assertSame(2, substr_count($html, 'Position:</strong> 2'));
        $this->assertSame(2, substr_count($html, 'No. of Students:</strong> 3'));
    }

    #[Test]
    public function the_albreda_card_prints_through_the_print_route(): void
    {
        $this->examOnly();
        SchoolConfig::create(['school_id' => $this->school->id, 'key' => SchoolConfig::TERM_CARD_LAYOUT, 'value' => 'albreda']);
        $awa = $this->pupil('Awa', [88, 72, 45, 81, 96, 63, 39]);

        $this->actingAs($this->admin)
            ->get(route('term-report.print', [$awa->id, $this->term->id]))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    #[Test]
    public function the_headmaster_sets_the_term_mark_in_settings(): void
    {
        $this->actingAs($this->headmaster)
            ->post(route('settings.update-term-mark'), ['term_mark' => 'exam'])
            ->assertRedirect();
        $this->assertTrue(School::first()->termMarkIsExamOnly());

        $this->actingAs($this->headmaster)
            ->post(route('settings.update-term-mark'), ['term_mark' => 'weighted'])
            ->assertRedirect();
        $this->assertFalse(School::first()->fresh()->termMarkIsExamOnly());

        $this->actingAs($this->headmaster)
            ->post(route('settings.update-term-mark'), ['term_mark' => 'tests'])
            ->assertSessionHasErrors('term_mark');
    }
}
