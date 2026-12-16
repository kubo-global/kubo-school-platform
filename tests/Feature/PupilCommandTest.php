<?php

namespace Tests\Feature;

use App\Livewire\PupilClass;
use App\Models\Assessment;
use App\Models\AssessmentScore;
use App\Models\Attendance;
use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\Offering;
use App\Models\OperationReceipt;
use App\Models\School;
use App\Models\Schoolyear;
use App\Operations\PupilPlacement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;
use Tests\TestCase;

class PupilCommandTest extends TestCase
{
    use RefreshDatabase;

    private Offering $a;

    private Offering $b;

    private Offering $nextYear;

    public function setUp(): void
    {
        parent::setUp();
        $school = School::factory()->create();
        $grade = Grade::factory()->create(['name' => 'Grade 3']);
        $this->a = Offering::factory()->create(['schoolyear_id' => $this->schoolyear->id, 'grade_id' => $grade->id, 'name' => 'A']);
        $this->b = Offering::factory()->create(['schoolyear_id' => $this->schoolyear->id, 'grade_id' => $grade->id, 'name' => 'B']);
        $later = Schoolyear::create(['name' => '2025-2026', 'start' => '2025-09-01', 'end' => '2026-08-31']);
        $this->nextYear = Offering::factory()->create(['schoolyear_id' => $later->id, 'grade_id' => Grade::factory()->create(['name' => 'Grade 4'])->id, 'name' => 'A']);

        $this->student->forceFill(['first_name' => 'Fatou', 'last_name' => 'Jallow', 'archived' => false])->save();
        Enrollment::create(['user_id' => $this->student->id, 'offering_id' => $this->a->id]);

        $assessment = Assessment::factory()->create(['offering_id' => $this->a->id, 'term_id' => $this->term->id]);
        AssessmentScore::factory()->create(['user_id' => $this->student->id, 'assessment_id' => $assessment->id, 'score' => 7]);
        AssessmentScore::factory()->create(['user_id' => $this->student->id, 'assessment_id' => Assessment::factory()->create(['offering_id' => $this->a->id, 'term_id' => $this->term->id])->id, 'score' => null, 'absent' => true]);
        Attendance::factory()->count(2)->create(['school_id' => $school->id, 'user_id' => $this->student->id, 'offering_id' => $this->a->id]);
    }

    private function out(array $args): string
    {
        Artisan::call('kubo:pupil', $args);

        return Artisan::output();
    }

    private function assertNoName(string $out): void
    {
        $this->assertStringNotContainsString('Fatou', $out);
        $this->assertStringNotContainsString('Jallow', $out);
    }

    public function test_a_name_finds_the_pupil_and_the_output_names_only_the_id(): void
    {
        $out = $this->out(['pupil' => 'fatou  JALLOW']);

        $this->assertStringContainsString("Pupil {$this->student->id}: Grade 3 - A, 2024-2025.", $out);
        $this->assertStringContainsString('Classes of that year: Grade 3 - A, Grade 3 - B.', $out);
        $this->assertNoName($out);
    }

    public function test_a_name_two_pupils_share_lists_their_ids(): void
    {
        $twin = \App\Models\User::create(['first_name' => 'Fatou', 'last_name' => 'Jallow', 'email' => 'twin@example.test', 'password' => 'x']);
        Enrollment::create(['user_id' => $twin->id, 'offering_id' => $this->b->id]);

        $this->artisan('kubo:pupil', ['pupil' => 'Fatou Jallow'])
            ->expectsOutputToContain("2 pupils have that name: {$this->student->id} (Grade 3 - A), {$twin->id} (Grade 3 - B). Use the id.")
            ->assertFailed();
    }

    public function test_a_move_preview_counts_what_stays_behind_and_writes_nothing(): void
    {
        $out = $this->out(['pupil' => (string) $this->student->id, 'change' => 'move', 'class' => 'grade 3 b']);

        $this->assertStringContainsString("Pupil {$this->student->id} moves from Grade 3 - A to Grade 3 - B (2024-2025).", $out);
        $this->assertStringContainsString('1 mark and 2 attendance records entered in Grade 3 - A stay with that class.', $out);
        $this->assertMatchesRegularExpression('/digest: [0-9a-f]{64}/', $out);
        $this->assertNoName($out);
        $this->assertSame($this->a->id, Enrollment::where('user_id', $this->student->id)->value('offering_id'));
        $this->assertSame(0, OperationReceipt::count());
    }

    public function test_a_move_applies_once_with_a_receipt_without_a_name(): void
    {
        $digest = PupilPlacement::preview($this->student, 'move', $this->b)['digest'];

        $this->artisan('kubo:pupil', ['pupil' => (string) $this->student->id, 'change' => 'move', 'class' => 'Grade 3 B', '--apply' => true, '--digest' => $digest, '--by' => 'tester'])
            ->expectsOutputToContain('Done: Pupil')
            ->assertSuccessful();

        $this->assertSame($this->b->id, Enrollment::where('user_id', $this->student->id)->value('offering_id'));
        $this->assertSame(1, Enrollment::where('user_id', $this->student->id)->count());
        $receipt = OperationReceipt::sole();
        $this->assertSame('pupil.placement', $receipt->operation);
        $this->assertSame('tester', $receipt->actor);
        $this->assertNoName(json_encode($receipt->effect));

        // The same yes does not move the pupil again.
        $this->artisan('kubo:pupil', ['pupil' => (string) $this->student->id, 'change' => 'move', 'class' => 'Grade 3 A', '--apply' => true, '--digest' => $digest])
            ->expectsOutputToContain('digest differs')
            ->assertFailed();
    }

    public function test_a_move_stays_within_the_school_year(): void
    {
        $this->artisan('kubo:pupil', ['pupil' => (string) $this->student->id, 'change' => 'move', 'class' => 'Grade 4 A'])
            ->expectsOutputToContain('No class "Grade 4 A" in that school year. Classes: Grade 3 - A, Grade 3 - B.')
            ->assertFailed();

        $this->expectExceptionMessage('is not a class of 2024-2025');
        PupilPlacement::preview($this->student, 'move', $this->nextYear);
    }

    public function test_left_and_back(): void
    {
        $left = PupilPlacement::preview($this->student, 'left');
        $this->assertStringContainsString('leaves Grade 3 - A and the school.', $left['lines'][0]);
        PupilPlacement::apply($this->student, 'left', null, $left['digest'], 'tester');
        $this->assertTrue((bool) $this->student->fresh()->archived);

        $this->assertStringContainsString('marked as left already; applying changes nothing', $this->out(['pupil' => (string) $this->student->id, 'change' => 'left']));
        $this->artisan('kubo:pupil', ['pupil' => (string) $this->student->id, 'change' => 'move', 'class' => 'Grade 3 B'])
            ->expectsOutputToContain('Mark them back first')
            ->assertFailed();

        $back = PupilPlacement::preview($this->student->fresh(), 'back');
        PupilPlacement::apply($this->student->fresh(), 'back', null, $back['digest']);
        $this->assertFalse((bool) $this->student->fresh()->archived);
        $this->assertSame(2, OperationReceipt::count());
    }

    public function test_json_preview(): void
    {
        $data = json_decode($this->out(['pupil' => (string) $this->student->id, 'change' => 'left', '--json' => true]), true);

        $this->assertTrue($data['ok']);
        $this->assertSame('left', $data['preview']['change']);
        $this->assertSame(1, $data['preview']['marks']);
        $this->assertSame(0, $data['exit']);
    }

    public function test_the_office_moves_a_pupil_on_the_pupil_page(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(PupilClass::class, ['user' => $this->student])
            ->assertSee('Grade 3 - A, 2024-2025.')
            ->call('ask', 'move')
            ->set('to', $this->b->id)
            ->assertSee('This pupil moves from Grade 3 - A to Grade 3 - B (2024-2025).')
            ->call('confirm')
            ->assertSee('Moved to Grade 3 - B.');

        $this->assertSame($this->b->id, Enrollment::where('user_id', $this->student->id)->value('offering_id'));
        $this->assertStringStartsWith("user:{$this->admin->id} ", OperationReceipt::sole()->actor);
    }

    public function test_a_teacher_cannot_change_a_pupils_class(): void
    {
        $this->actingAs($this->teacher);

        Livewire::test(PupilClass::class, ['user' => $this->student])
            ->assertDontSee('Left the school')
            ->call('ask', 'left')
            ->assertForbidden();
    }
}
