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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * kubo:reports writes the same term cards and report books the report screen
 * downloads, and says how ready each class is in counts, never naming a pupil.
 */
class ReportsCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $out;

    public function setUp(): void
    {
        parent::setUp();
        $this->out = sys_get_temp_dir().'/kubo-reports-test-'.uniqid();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->out);
        parent::tearDown();
    }

    /** Grade 1 A with two scored pupils, Grade 1 B with one pupil and an exam with a gap. */
    private function classes(): array
    {
        $school = School::first() ?? School::factory()->create();
        $exam = AssessmentType::factory()->exam()->create(['school_id' => $school->id]);
        $grade = Grade::factory()->create(['name' => 'Grade 1']);
        $maths = Subject::factory()->create(['name' => 'Mathematics', 'counts_toward_total' => true]);

        $classes = [];
        foreach (['A' => ['Awakening', 'Amadou'], 'B' => ['Bintasunshine', 'Binta']] as $name => $pupils) {
            $offering = Offering::factory()->create(['schoolyear_id' => $this->schoolyear->id, 'grade_id' => $grade->id, 'name' => $name]);
            $offering->subjects($this->term->id)->save($maths, ['term_id' => $this->term->id]);
            $assessment = Assessment::factory()->create(['assessment_type_id' => $exam->id, 'offering_id' => $offering->id,
                'term_id' => $this->term->id, 'subject_id' => $maths->id, 'max_score' => 100]);
            foreach ($pupils as $i => $first) {
                $pupil = Student::factory()->create(['first_name' => $first, 'last_name' => 'Pupil']);
                Enrollment::factory()->create(['user_id' => $pupil->id, 'offering_id' => $offering->id]);
                if ($name === 'A' || $i === 0) {
                    AssessmentScore::factory()->create(['user_id' => $pupil->id, 'assessment_id' => $assessment->id, 'score' => 70]);
                }
            }
            $classes[$name] = $offering;
        }

        return $classes;
    }

    private function reports(array $args): array
    {
        $code = Artisan::call('kubo:reports', $args + ['--json' => true]);

        return ['code' => $code] + json_decode(Artisan::output(), true);
    }

    #[Test]
    public function the_list_says_how_ready_each_class_is_without_naming_pupils(): void
    {
        $this->classes();
        $code = Artisan::call('kubo:reports');
        $text = Artisan::output();

        $this->assertSame(0, $code);
        $this->assertStringContainsString('Grade 1 - A            2 pupils  ready', $text);
        $this->assertStringContainsString('Grade 1 - B            2 pupils  1 empty mark', $text);
        $this->assertStringNotContainsString('Binta', $text);

        $list = $this->reports([]);
        $this->assertSame(['2024-2025', 'Term 1'], [$list['year'], $list['term']]);
        $this->assertSame(1, $list['classes'][1]['empty_cells']);
    }

    #[Test]
    public function a_class_gets_the_same_term_cards_as_the_screen(): void
    {
        $classes = $this->classes();
        $done = $this->reports(['class' => 'grade 1b', '--term' => 'term 1', '--out' => $this->out]);

        $this->assertSame(0, $done['code']);
        $this->assertSame('term cards', $done['kind']);
        $file = $done['files'][0]['file'];
        $this->assertSame($this->out.'/Term 1 - Grade 1 - B-results.pdf', $file);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));
        $text = $this->pdfText(file_get_contents($file));
        $this->assertStringContainsString('Bintasunshine', $text);
        $this->assertStringNotContainsString('Awakening', $text);

        $screen = $this->actingAs($this->headmaster)->get(route('term-report.print-for-class', [$classes['B'], $this->term->id]));
        $this->assertSame($this->pdfText($screen->getContent()), $text);
    }

    #[Test]
    public function a_term_sheet_puts_the_class_term_marks_on_one_page_as_the_screen_does(): void
    {
        $classes = $this->classes();
        $done = $this->reports(['class' => 'Grade 1 - A', '--sheet' => true, '--out' => $this->out]);

        $this->assertSame('term sheets', $done['kind']);
        $this->assertSame(2, $done['files'][0]['pupils']);
        $file = $this->out.'/Term sheet Grade 1 - A Term 1.pdf';
        $this->assertSame($file, $done['files'][0]['file']);
        $text = $this->pdfText(file_get_contents($file));
        foreach (['Termmark', 'Awakening', 'Amadou', '1st', 'Mathematics', 'Total', 'Pos'] as $seen) {
            $this->assertStringContainsString($seen, $text);
        }

        $screen = $this->actingAs($this->headmaster)->get(route('term-grid.term-sheet', [$classes['A'], 'term' => $this->term->id]));
        $screen->assertOk();
        $this->assertSame($this->pdfText($screen->getContent()), $text);

        $this->assertStringContainsString('two kinds of file', $this->reports(['--all' => true, '--sheet' => true, '--book' => true])['error']);

        // Class B has a pupil without marks: left off the sheet, and said so. A sheet prints no remarks.
        $b = $this->reports(['class' => 'Grade 1 - B', '--sheet' => true, '--out' => $this->out])['files'][0];
        $this->assertSame([1, 1], [$b['pupils'], $b['left_off']]);
        $this->assertArrayNotHasKey('remarks_missing', $b);
        Artisan::call('kubo:reports', ['class' => 'Grade 1 - B', '--sheet' => true, '--out' => $this->out]);
        $text = Artisan::output();
        $this->assertStringStartsWith("2024-2025, Term 1:\n", $text);
        $this->assertStringContainsString('1 pupil left off, with no marks for the term', $text);
        $this->assertStringNotContainsString('remarks', $text);
    }

    #[Test]
    public function a_sheet_with_many_subjects_turns_to_landscape_so_total_and_position_stay_on_the_page(): void
    {
        $this->assertSame('portrait', \App\Domain\Reporting\Services\ReportFiles::sheetOrientation(8));
        $this->assertSame('landscape', \App\Domain\Reporting\Services\ReportFiles::sheetOrientation(9));
    }

    #[Test]
    public function every_class_gets_report_books_or_blank_ones(): void
    {
        $this->classes();
        $books = $this->reports(['--all' => true, '--book' => true, '--out' => $this->out]);
        $this->assertSame(['Grade 1 - A', 'Grade 1 - B'], array_column($books['files'], 'class'));
        $this->assertSame([2, 2], array_column($books['files'], 'pupils'));
        $this->assertFileExists($this->out.'/Grade 1 - A - report books.pdf');

        $blank = $this->reports(['--all' => true, '--book' => true, '--blank' => true, '--out' => $this->out]);
        $this->assertSame('blank report books', $blank['kind']);
        $this->assertArrayNotHasKey('empty_cells', $blank['files'][0], 'a blank book needs no marks');
        $this->assertFileExists($this->out.'/Grade 1 - B - blank report books.pdf');
    }

    #[Test]
    public function an_unknown_class_term_or_year_is_refused_and_writes_nothing(): void
    {
        $this->classes();
        $this->assertStringContainsString('No class Grade 9 in this year; the classes are Grade 1 - A, Grade 1 - B', $this->reports(['class' => 'Grade 9', '--out' => $this->out])['error']);
        $this->assertStringContainsString('No term Term 7 in 2024-2025', $this->reports(['--all' => true, '--term' => 'Term 7', '--out' => $this->out])['error']);
        $this->assertStringContainsString('No school year 1999', $this->reports(['--year' => '1999'])['error']);
        $this->assertStringContainsString('--blank goes with --book', $this->reports(['--all' => true, '--blank' => true])['error']);
        $this->assertDirectoryDoesNotExist($this->out);
    }
}
