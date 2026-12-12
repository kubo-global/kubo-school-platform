<?php

namespace Tests\Feature;

use App\Models\OperationReceipt;
use App\Models\School;
use App\Models\SchoolConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The Settings page changes a setting through the same operation as
 * `kubo:setting`: one catalog, a receipt per change, and a refusal when the
 * setting moved after the page was opened.
 */
class SettingsPageReceiptTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    public function setUp(): void
    {
        parent::setUp();
        $this->school = School::factory()->create();
    }

    #[Test]
    public function a_change_from_the_page_leaves_a_receipt_naming_the_user(): void
    {
        $this->actingAs($this->headmaster)
            ->post(route('settings.update-term-mark'), ['term_mark' => 'exam', 'seen' => 'weighted'])
            ->assertSessionHas('success');

        $this->assertTrue($this->school->fresh()->termMarkIsExamOnly());
        $receipt = OperationReceipt::sole();
        $this->assertSame('setting.set', $receipt->operation);
        $this->assertSame(['term_mark', 'weighted', 'exam'], [$receipt->effect['key'], $receipt->effect['from'], $receipt->effect['to']]);
        $this->assertStringStartsWith("user:{$this->headmaster->id} ", $receipt->actor);
    }

    #[Test]
    public function a_stale_page_is_refused_and_nothing_is_written(): void
    {
        SchoolConfig::create(['school_id' => $this->school->id, 'key' => 'report_type', 'value' => 'book']);

        $this->actingAs($this->headmaster)
            ->post(route('settings.update-report-type'), ['report_type' => 'term', 'seen' => 'term'])
            ->assertSessionHas('error');

        $this->assertSame('book', $this->school->fresh()->config('report_type'));
        $this->assertSame(0, OperationReceipt::count());
    }

    #[Test]
    public function every_catalog_form_goes_through_the_operation(): void
    {
        $posts = [
            ['settings.update-report-type', ['report_type' => 'book', 'seen' => 'term']],
            ['settings.update-term-card-layout', ['term_card_layout' => 'albreda', 'seen' => 'default']],
            ['settings.update-period-mode', ['period_mode' => 'tests', 'seen' => 'months']],
            ['settings.update-term-mark', ['term_mark' => 'exam', 'seen' => 'weighted']],
            ['settings.update-gate-by-lesson-plan', ['enabled' => '1', 'seen' => 'off']],
        ];
        foreach ($posts as [$route, $data]) {
            $this->actingAs($this->headmaster)->post(route($route), $data)->assertSessionHas('success');
        }

        $this->assertSame(
            ['report_type', 'term_card_layout', 'scorebook_period_mode', 'term_mark', 'gate_exercises_by_lesson_plan'],
            OperationReceipt::orderBy('id')->get()->map(fn ($r) => $r->effect['key'])->all(),
        );
        $this->assertTrue($this->school->fresh()->config('gate_exercises_by_lesson_plan'));
    }

    #[Test]
    public function the_page_sends_the_value_it_shows(): void
    {
        SchoolConfig::create(['school_id' => $this->school->id, 'key' => 'term_mark', 'value' => 'exam']);

        $this->actingAs($this->headmaster)
            ->get(route('settings.index'))
            ->assertSee('<input type="hidden" name="seen" value="exam">', false)
            ->assertSee('<input type="hidden" name="seen" value="off">', false);
    }
}
