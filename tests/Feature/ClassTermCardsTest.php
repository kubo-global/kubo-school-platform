<?php

namespace Tests\Feature;

use App\Livewire\Termreports;
use App\Models\Assessment;
use App\Models\AssessmentScore;
use App\Models\AssessmentType;
use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\Offering;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Term;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The class bundle of term cards is printed per class. A grade with several
 * classes (1A, 1B, ...) used to print the first class's cards for every class.
 */
class ClassTermCardsTest extends TestCase
{
    use RefreshDatabase;

    /** Grade 1 with classes A and B, one scored pupil each. */
    private function twoClasses(): array
    {
        $school = School::first() ?? School::factory()->create();
        $exam = AssessmentType::factory()->exam()->create(['school_id' => $school->id]);
        $grade = Grade::factory()->create(['name' => 'Grade 1']);
        $maths = Subject::factory()->create(['name' => 'Mathematics', 'counts_toward_total' => true]);

        $classes = [];
        foreach (['A' => 'Awakening', 'B' => 'Bintasunshine'] as $name => $first) {
            $offering = Offering::factory()->create([
                'schoolyear_id' => $this->schoolyear->id,
                'grade_id' => $grade->id,
                'name' => $name,
            ]);
            $offering->subjects($this->term->id)->save($maths, ['term_id' => $this->term->id]);
            $assessment = Assessment::factory()->create([
                'assessment_type_id' => $exam->id, 'offering_id' => $offering->id,
                'term_id' => $this->term->id, 'subject_id' => $maths->id, 'max_score' => 100,
            ]);
            $pupil = Student::factory()->create(['first_name' => $first, 'last_name' => 'Pupil']);
            Enrollment::factory()->create(['user_id' => $pupil->id, 'offering_id' => $offering->id]);
            AssessmentScore::factory()->create(['user_id' => $pupil->id, 'assessment_id' => $assessment->id, 'score' => 70]);
            $classes[$name] = $offering;
        }

        return $classes;
    }

    #[Test]
    public function the_second_class_of_a_grade_prints_its_own_cards(): void
    {
        $classes = $this->twoClasses();

        $res = $this->actingAs($this->headmaster)
            ->get(route('term-report.print-for-class', [$classes['B'], $this->term->id]));

        $res->assertOk();
        $this->assertStringContainsString('application/pdf', $res->headers->get('content-type'));
        $this->assertStringContainsString('Grade 1 - B-results.pdf', $res->headers->get('content-disposition'));
        $text = $this->pdfText($res->getContent());
        $this->assertStringContainsString('Bintasunshine', $text);
        $this->assertStringNotContainsString('Awakening', $text);
    }

    #[Test]
    public function a_term_of_another_year_is_not_found(): void
    {
        $classes = $this->twoClasses();
        $other = Schoolyear::factory()->create();
        $term = Term::create(['name' => 'Term 1', 'start' => '2030-09-01', 'end' => '2030-12-20', 'schoolyear_id' => $other->id]);

        $this->actingAs($this->headmaster)
            ->get(route('term-report.print-for-class', [$classes['A'], $term->id]))
            ->assertNotFound();
    }

    #[Test]
    public function the_report_form_lists_each_class_and_prints_the_one_chosen(): void
    {
        $classes = $this->twoClasses();

        Livewire::actingAs($this->headmaster)
            ->test(Termreports::class)
            ->set('selectedSchoolyear', $this->schoolyear->id)
            ->assertSee('Grade 1 - A')
            ->assertSee('Grade 1 - B')
            ->set('selectedOffering', $classes['B']->id)
            ->set('selectedTerm', $this->term->id)
            ->call('generateReport')
            ->assertRedirect(route('term-report.print-for-class', [$classes['B'], $this->term->id]));
    }

    #[Test]
    public function the_class_pages_link_to_their_own_bundle(): void
    {
        $classes = $this->twoClasses();

        $this->actingAs($this->headmaster)
            ->get(route('term-report.prepare', ['offering' => $classes['B'], 'term' => $this->term->id]))
            ->assertOk()
            ->assertSee(route('term-report.print-for-class', [$classes['B'], $this->term->id]), false);
    }
}
