<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\AssessmentScore;
use App\Models\AssessmentType;
use App\Models\Enrollment;
use App\Models\Offering;
use App\Models\School;
use App\Models\Subject;
use App\Models\Term;
use App\Models\User;
use Database\Seeders\GovernmentSchoolSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The "by month" term-marks grid and the result sheet / analysis / histogram it
 * produces, exercised against the seeded example government school's Grade 6A.
 */
class TermResultTest extends TestCase
{
    use RefreshDatabase;

    private Offering $offering;
    private User $head;
    private Term $term2;
    private School $school;

    public function setUp(): void
    {
        parent::setUp();
        $this->seed(GovernmentSchoolSeeder::class);
        $this->school = School::where('name', 'Example Lower Basic School')->firstOrFail();
        $this->offering = Offering::where('name', 'A')->whereHas('grade', fn ($q) => $q->where('name', 'Grade 6'))->firstOrFail();
        $this->head = User::where('first_name', 'Mr')->where('last_name', 'Faal')->firstOrFail();
        $this->term2 = Term::where('name', 'Term 2')->firstOrFail();
    }

    private function params(array $extra = []): array
    {
        return array_merge(['offering' => $this->offering, 'term' => $this->term2->id, 'month' => '2026-04', 'type' => 'Exam'], $extra);
    }

    private function testType(string $name): AssessmentType
    {
        return AssessmentType::where('school_id', $this->school->id)->where('name', $name)->firstOrFail();
    }

    #[Test]
    public function the_month_grid_is_edit_only_and_lands_on_the_results_view(): void
    {
        // Opening the grid without ?edit sends you to the results view.
        $resp = $this->actingAs($this->head)->get(route('term-grid.edit', $this->params()));
        $resp->assertRedirect();
        $this->assertStringContainsString('term-report', $resp->headers->get('Location'));

        // Edit mode shows the score inputs.
        $this->actingAs($this->head)->get(route('term-grid.edit', $this->params(['edit' => 1])))
            ->assertOk()
            ->assertSee('name="scores', false)
            ->assertSee('Done');
    }

    #[Test]
    public function the_grid_never_looks_its_form_up_on_the_page(): void
    {
        // On the demo the role switch in the demo bar puts POST forms on the page
        // ahead of the grid. A script that took "the first POST form" got a role
        // button, so "Fill example marks" filled nothing and unsaved marks went
        // unguarded. The grid now acts from inside its own form.
        config(['app.demo' => true]);

        $html = $this->actingAs($this->head)->get(route('term-grid.edit', $this->params(['edit' => 1])))
            ->assertOk()
            ->assertSee('Fill example marks')
            ->getContent();

        $start = strpos($html, 'action="'.route('term-grid.save', $this->offering).'"');
        $this->assertNotFalse($start);
        $this->assertLessThan($start, strpos($html, 'method="POST"'), 'another POST form comes first');

        $form = substr($html, $start, strpos($html, '</form>', $start) - $start);
        $this->assertStringContainsString('@click="fillExample()"', $form);
        $this->assertStringContainsString('fillExample() {', $form);
        $this->assertStringContainsString("addEventListener('beforeunload'", $form);

        $this->assertStringNotContainsString('document.querySelector', $html);
        $this->assertStringNotContainsString('document.getElementById', $html);
    }

    #[Test]
    public function saving_a_months_marks_stores_them_and_flags_absentees(): void
    {
        $english = Subject::where('name', 'English language')->firstOrFail();
        $ids = Enrollment::where('offering_id', $this->offering->id)->pluck('user_id');
        [$present, $absent] = [$ids[0], $ids[1]];

        $this->actingAs($this->head)->post(route('term-grid.save', $this->offering), [
            'term' => $this->term2->id, 'month' => '2026-02', 'type' => 'Test',
            'scores' => [$english->id => [$present => 72]],
            'absent' => [$english->id => [$absent => 1]],
        ])->assertRedirect();

        // A February Test assessment for English was created (topic-free).
        $exam = Assessment::where('subject_id', $english->id)
            ->where('term_id', $this->term2->id)
            ->where('assessment_type_id', $this->testType('Test')->id)
            ->whereMonth('date', 2)->first();
        $this->assertNotNull($exam);

        $this->assertEquals(72, AssessmentScore::where('assessment_id', $exam->id)->where('user_id', $present)->value('score'));
        $this->assertSame(1, (int) AssessmentScore::where('assessment_id', $exam->id)->where('user_id', $absent)->value('absent'));
    }

    #[Test]
    public function the_autosave_is_told_which_marks_were_refused(): void
    {
        // The autosave stays on the grid. Before, it followed the redirect and
        // showed "Saved" for marks the server had left out.
        [$english, $other] = $this->offering->subjects($this->term2)->get()->take(2)->values()->all();
        $pupil = Enrollment::where('offering_id', $this->offering->id)->value('user_id');
        $name = $this->pupilName($pupil);

        $this->actingAs($this->head)->postJson(route('term-grid.save', $this->offering), [
            'term' => $this->term2->id, 'month' => '2026-02', 'type' => 'Test',
            'max' => [$english->id => 25],
            'scores' => [$english->id => [$pupil => 72], $other->id => [$pupil => 20]],
        ])->assertOk()->assertExactJson(['not_saved' => ["{$english->name} ({$name}: 72 is over 25)"]]);

        // The other column is saved all the same.
        $saved = Assessment::where('term_id', $this->term2->id)->whereMonth('date', 2)->pluck('id', 'subject_id');
        $this->assertArrayNotHasKey($english->id, $saved->all());
        $this->assertEquals(20, AssessmentScore::where('assessment_id', $saved[$other->id])->where('user_id', $pupil)->value('score'));
    }

    private function pupilName(int $id): string
    {
        $pupil = User::findOrFail($id);

        return "{$pupil->first_name} {$pupil->last_name}";
    }

    /** Post one column of February's test out of 25, as the grid's autosave does. */
    private function saveColumn(Subject $subject, array $marks, array $more = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->head)->postJson(route('term-grid.save', $this->offering), array_replace_recursive([
            'term' => $this->term2->id, 'month' => '2026-02', 'type' => 'Test',
            'max' => [$subject->id => 25], 'scores' => [$subject->id => $marks],
        ], $more))->assertOk();
    }

    /** What is stored for February's test: pupil id => mark, or 'absent'. */
    private function storedColumn(Subject $subject): array
    {
        return AssessmentScore::whereHas('assessment', fn ($q) => $q->where('subject_id', $subject->id)
            ->where('term_id', $this->term2->id)->whereMonth('date', 2))->get()
            ->mapWithKeys(fn ($s) => [$s->user_id => $s->absent ? 'absent' : (int) $s->score])->all();
    }

    #[Test]
    public function one_impossible_mark_does_not_hold_up_the_rest_of_the_class(): void
    {
        $english = Subject::where('name', 'English language')->firstOrFail();
        [$a, $b, $c] = Enrollment::where('offering_id', $this->offering->id)->pluck('user_id')->all();
        $this->saveColumn($english, [$b => '9']);

        $this->saveColumn($english, [$a => '18', $b => '31', $c => '24'])
            ->assertExactJson(['not_saved' => ["{$english->name} ({$this->pupilName($b)}: 31 is over 25)"]]);

        // The refused mark leaves the pupil's earlier mark as it was.
        $this->assertEquals([$a => 18, $b => 9, $c => 24], $this->storedColumn($english));
    }

    #[Test]
    public function only_whole_marks_are_saved_and_nothing_is_rounded(): void
    {
        $english = Subject::where('name', 'English language')->firstOrFail();
        $pupils = Enrollment::where('offering_id', $this->offering->id)->pluck('user_id')->all();

        foreach (['12.5', '7,5', '-3', '1e1', 'ab', '310'] as $wrong) {
            $answer = $this->saveColumn($english, [$pupils[0] => $wrong, $pupils[1] => '0'])->json('not_saved');
            $this->assertCount(1, $answer, $wrong);
            $this->assertStringContainsString($wrong, $answer[0]);
            $this->assertEquals([$pupils[1] => 0], $this->storedColumn($english), $wrong);
        }

        // More than three in one column: three by name, the rest as a count.
        $answer = $this->saveColumn($english, array_fill_keys(array_slice($pupils, 0, 5), '99'))->json('not_saved.0');
        $this->assertSame(3, substr_count($answer, '99 is over 25'));
        $this->assertStringEndsWith(' and 2 more)', $answer);
    }

    #[Test]
    public function a_column_with_only_impossible_marks_leaves_no_trace(): void
    {
        $english = Subject::where('name', 'English language')->firstOrFail();
        $pupil = Enrollment::where('offering_id', $this->offering->id)->value('user_id');
        $before = Assessment::count();

        $this->saveColumn($english, [$pupil => '12.5']);

        $this->assertSame($before, Assessment::count());
    }

    #[Test]
    public function a_mark_the_teacher_empties_is_taken_away(): void
    {
        $english = Subject::where('name', 'English language')->firstOrFail();
        [$a, $b, $c] = Enrollment::where('offering_id', $this->offering->id)->pluck('user_id')->all();
        $this->saveColumn($english, [$a => '18', $b => '9'], ['absent' => [$english->id => [$c => 1]]]);
        $this->assertEquals([$a => 18, $b => 9, $c => 'absent'], $this->storedColumn($english));

        // An emptied mark, and a pupil who was not absent after all.
        $this->saveColumn($english, [$a => '18', $b => '', $c => ''], ['cleared' => [$english->id => [$b => 1, $c => 1]]])
            ->assertExactJson(['not_saved' => []]);
        $this->assertEquals([$a => 18], $this->storedColumn($english));

        // The very last one too. The column keeps its maximum for the next mark.
        $this->saveColumn($english, [$a => ''], ['cleared' => [$english->id => [$a => 1]]]);
        $this->assertSame([], $this->storedColumn($english));
        $this->assertSame(25, (int) Assessment::where('subject_id', $english->id)->where('term_id', $this->term2->id)->whereMonth('date', 2)->value('max_score'));
    }

    #[Test]
    public function a_blank_cell_that_nobody_emptied_never_takes_a_mark_away(): void
    {
        // The form posts every cell. A page that was open before a colleague
        // entered a mark is blank there, and must not wipe it.
        $english = Subject::where('name', 'English language')->firstOrFail();
        [$a, $b] = Enrollment::where('offering_id', $this->offering->id)->pluck('user_id')->all();
        $this->saveColumn($english, [$a => '18']);

        $this->saveColumn($english, [$a => '', $b => '9']);

        $this->assertEquals([$a => 18, $b => 9], $this->storedColumn($english));
    }

    #[Test]
    public function a_subject_teacher_cannot_empty_another_subject(): void
    {
        [$english, $other] = $this->offering->subjects($this->term2)->get()->take(2)->values()->all();
        $pupil = Enrollment::where('offering_id', $this->offering->id)->value('user_id');
        $this->saveColumn($english, [$pupil => '18']);

        $teacher = User::create(['first_name' => 'Example', 'last_name' => 'Teacher', 'password' => bcrypt('secret'), 'archived' => false]);
        $teacher->assignRole('teacher');
        \Illuminate\Support\Facades\DB::table('teacher_offering')->insert(['user_id' => $teacher->id, 'offering_id' => $this->offering->id, 'principal' => 0]);
        \Illuminate\Support\Facades\DB::table('teacher_assignments')->insert(['user_id' => $teacher->id, 'offering_id' => $this->offering->id, 'subject_id' => $other->id, 'is_class_teacher' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $this->term2->update(['start' => now()->subMonth(), 'end' => now()->addMonth()]);

        $this->actingAs($teacher)->postJson(route('term-grid.save', $this->offering), [
            'term' => $this->term2->id, 'month' => '2026-02', 'type' => 'Test',
            'scores' => [$english->id => [$pupil => '']], 'cleared' => [$english->id => [$pupil => 1]],
        ])->assertOk();

        $this->assertSame(1, AssessmentScore::whereHas('assessment', fn ($q) => $q->where('subject_id', $english->id)->where('term_id', $this->term2->id))->where('user_id', $pupil)->where('score', 18)->count());
    }

    #[Test]
    public function the_autosave_of_a_signed_out_teacher_is_refused_and_not_redirected(): void
    {
        $this->postJson(route('term-grid.save', $this->offering), [])->assertUnauthorized();
    }

    #[Test]
    public function a_pupil_absent_earlier_can_be_marked_later(): void
    {
        $english = Subject::where('name', 'English language')->firstOrFail();
        $pupil = Enrollment::where('offering_id', $this->offering->id)->value('user_id');
        $base = ['term' => $this->term2->id, 'month' => '2026-03', 'type' => 'Test'];

        // Marked absent when the test is first entered.
        $this->actingAs($this->head)->post(route('term-grid.save', $this->offering), $base + ['absent' => [$english->id => [$pupil => 1]]]);
        // Sits it later; the teacher fills the mark in.
        $this->actingAs($this->head)->post(route('term-grid.save', $this->offering), $base + ['scores' => [$english->id => [$pupil => 64]]]);

        $exam = Assessment::where('subject_id', $english->id)
            ->where('term_id', $this->term2->id)
            ->where('assessment_type_id', $this->testType('Test')->id)
            ->whereMonth('date', 3)->first();
        $score = AssessmentScore::where('assessment_id', $exam->id)->where('user_id', $pupil)->first();

        $this->assertEquals(64, $score->score);
        $this->assertSame(0, (int) $score->absent);   // no longer absent
    }

    #[Test]
    public function clearing_a_period_removes_its_marks(): void
    {
        $countApril = fn () => Assessment::where('offering_id', $this->offering->id)
            ->where('term_id', $this->term2->id)->whereMonth('date', 4)->count();
        $this->assertGreaterThan(0, $countApril());

        $this->actingAs($this->head)->post(route('term-grid.clear', $this->offering), [
            'term' => $this->term2->id, 'month' => '2026-04',
        ])->assertRedirect();

        $this->assertSame(0, $countApril());
    }

    #[Test]
    public function the_report_page_shows_the_three_sections_on_screen(): void
    {
        $this->actingAs($this->head)->get(route('term-grid.report', $this->params()))
            ->assertOk()
            ->assertSee('Result sheet')
            ->assertSee('Analysis')
            ->assertSee('Histogram')
            ->assertSee('Ndey'); // top pupil, in the result sheet tab
    }

    #[Test]
    public function the_result_bundle_and_each_part_generate_as_pdf(): void
    {
        foreach (['term-grid.bundle', 'term-grid.result-sheet', 'term-grid.analysis', 'term-grid.histogram'] as $route) {
            $response = $this->actingAs($this->head)->get(route($route, $this->params()));
            $response->assertOk();
            $this->assertStringStartsWith('%PDF', $response->getContent());
        }
    }

    #[Test]
    public function students_sat_counts_pupils_with_a_real_mark_not_the_class_size(): void
    {
        $english = Subject::where('name', 'English language')->firstOrFail();
        $ids = Enrollment::where('offering_id', $this->offering->id)->pluck('user_id');

        // Rebuild the April exam period from scratch: three pupils sat English,
        // one was absent, the rest have no marks at all.
        $this->actingAs($this->head)->post(route('term-grid.clear', $this->offering), [
            'term' => $this->term2->id, 'month' => '2026-04',
        ]);
        $this->actingAs($this->head)->post(route('term-grid.save', $this->offering), [
            'term' => $this->term2->id, 'month' => '2026-04', 'type' => 'Exam',
            'scores' => [$english->id => [$ids[0] => 55, $ids[1] => 60, $ids[2] => 65]],
            'absent' => [$english->id => [$ids[3] => 1]],
        ]);

        foreach (['term-grid.histogram', 'term-grid.bundle'] as $route) {
            $text = $this->pdfText($this->actingAs($this->head)->get(route($route, $this->params()))->getContent());
            $this->assertStringContainsString("NUMBEROFSTUDENTSINTHECLASS:\n{$ids->count()}\n", $text, $route);
            $this->assertStringContainsString("NUMBEROFSTUDENTSSAT:\n3\n", $text, $route);
        }
    }

    #[Test]
    public function subject_columns_follow_the_pivot_sort_order_when_set(): void
    {
        $pivots = \DB::table('subject_term_offering')
            ->where('offering_id', $this->offering->id)->where('term_id', $this->term2->id)
            ->orderBy('subject_id')->get();
        $names = Subject::whereIn('id', $pivots->pluck('subject_id'))->orderBy('id')->pluck('name')->all();

        // Reverse the configured order; the result-sheet columns must follow it.
        foreach ($pivots as $i => $p) {
            \DB::table('subject_term_offering')->where('id', $p->id)->update(['sort_order' => count($pivots) - $i]);
        }
        $this->actingAs($this->head)->get(route('term-grid.report', $this->params()))
            ->assertSeeInOrder(array_reverse($names));

        // Without sort_order the historic subject-id order still applies.
        \DB::table('subject_term_offering')->where('offering_id', $this->offering->id)->update(['sort_order' => null]);
        $this->actingAs($this->head)->get(route('term-grid.report', $this->params()))
            ->assertSeeInOrder($names);
    }

    #[Test]
    public function pass_band_excludes_mastery_so_the_bands_total_100(): void
    {
        $english = Subject::where('name', 'English language')->firstOrFail();
        $ids = Enrollment::where('offering_id', $this->offering->id)->pluck('user_id');

        // One fail (30), one plain pass (50), one mastery (85).
        $this->actingAs($this->head)->post(route('term-grid.clear', $this->offering), [
            'term' => $this->term2->id, 'month' => '2026-04',
        ]);
        $this->actingAs($this->head)->post(route('term-grid.save', $this->offering), [
            'term' => $this->term2->id, 'month' => '2026-04', 'type' => 'Exam',
            'scores' => [$english->id => [$ids[0] => 30, $ids[1] => 50, $ids[2] => 85]],
        ]);

        $text = $this->pdfText($this->actingAs($this->head)->get(route('term-grid.analysis', $this->params()))->getContent());
        // Overall row: students 30 (class), sat 3, fail 1, pass 1 — NOT 2 — mastery 1, average 55.
        // Largest-remainder rounding makes the three percentages total exactly 100 (34+33+33).
        $this->assertStringContainsString("Overall\n30\n3\n1\n34%\n1\n33%\n1\n33%\n55\n", $text);
        $this->assertStringNotContainsString("(includes mastery)", $text);
    }

    #[Test]
    public function analysis_covers_only_core_subjects_when_flagged(): void
    {
        $english = Subject::where('name', 'English language')->firstOrFail();
        $maths = Subject::where('name', 'Mathematics')->firstOrFail();
        \DB::table('subject_term_offering')
            ->where('offering_id', $this->offering->id)->where('term_id', $this->term2->id)
            ->whereIn('subject_id', [$english->id, $maths->id])
            ->update(['core' => 1]);

        $sheet = $this->pdfText($this->actingAs($this->head)->get(route('term-grid.result-sheet', $this->params()))->getContent());
        $analysis = $this->pdfText($this->actingAs($this->head)->get(route('term-grid.analysis', $this->params()))->getContent());

        // The result sheet keeps every counting subject; the analysis shrinks to core.
        $this->assertStringContainsString('Science', $sheet);
        $this->assertStringContainsString('S.E.S.', $sheet);
        $this->assertStringContainsString('English', $analysis);
        $this->assertStringContainsString('Mathematics', $analysis);
        $this->assertStringNotContainsString('Science', $analysis);
        $this->assertStringNotContainsString('S.E.S.', $analysis);

        // Without flags the analysis covers everything (other offerings untouched).
        \DB::table('subject_term_offering')->update(['core' => null]);
        $analysis = $this->pdfText($this->actingAs($this->head)->get(route('term-grid.analysis', $this->params()))->getContent());
        $this->assertStringContainsString('Science', $analysis);
    }

    #[Test]
    public function graded_subjects_appear_as_blank_columns_on_the_result_sheet(): void
    {
        // A hand-graded subject (no marks in KUBO, excluded from totals) must
        // still get a blank column on the master list, and stay out of the analysis.
        $irk = Subject::create(['name' => 'I.R.K', 'school_id' => $this->school->id, 'counts_toward_total' => false]);
        \DB::table('subject_term_offering')->insert([
            'offering_id' => $this->offering->id, 'term_id' => $this->term2->id,
            'subject_id' => $irk->id, 'sort_order' => 9,
        ]);

        $before = $this->pdfText($this->actingAs($this->head)->get(route('term-grid.result-sheet', $this->params()))->getContent());
        $this->assertStringContainsString('I.R.K', $before);

        $analysis = $this->pdfText($this->actingAs($this->head)->get(route('term-grid.analysis', $this->params()))->getContent());
        $this->assertStringNotContainsString('I.R.K', $analysis);
    }

    #[Test]
    public function the_bw_bundle_marks_fails_without_relying_on_colour(): void
    {
        $coloured = $this->pdfText($this->actingAs($this->head)->get(route('term-grid.bundle', $this->params()))->getContent());
        $bw = $this->pdfText($this->actingAs($this->head)->get(route('term-grid.bundle', $this->params(['outline' => 1])))->getContent());

        // The colour version explains "Red = fail"; on a mono printer red is just
        // grey, so the B&W version must switch to an ink-only marker.
        $this->assertStringContainsString("Red\n", $coloured);
        $this->assertStringContainsString("Underlined\n", $bw);
        $this->assertStringNotContainsString("Red\n", $bw);
    }
}
