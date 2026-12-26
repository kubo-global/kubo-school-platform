<?php

namespace Tests\Feature;

use App\Models\OperationReceipt;
use App\Models\School;
use App\Models\SchoolConfig;
use App\Operations\SchoolSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SchoolSettingCommandTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    public function setUp(): void
    {
        parent::setUp();
        $this->school = School::factory()->create();
    }

    private function previewDigest(string $key, string $value): string
    {
        return SchoolSettings::forSchool()->preview($key, $value)['digest'];
    }

    public function test_lists_settings_with_defaults(): void
    {
        $this->artisan('kubo:setting', ['--json' => true])
            ->expectsOutputToContain('"term_mark":"weighted"')
            ->assertSuccessful();
    }

    public function test_preview_writes_nothing(): void
    {
        $this->artisan('kubo:setting', ['key' => 'term_mark', 'value' => 'exam'])
            ->expectsOutputToContain('term_mark: weighted -> exam')
            ->assertSuccessful();

        $this->assertFalse($this->school->fresh()->termMarkIsExamOnly());
        $this->assertSame(0, OperationReceipt::count());
    }

    public function test_apply_with_the_preview_digest_sets_it_and_leaves_a_receipt(): void
    {
        $digest = $this->previewDigest('term_mark', 'exam');

        $this->artisan('kubo:setting', [
            'key' => 'term_mark', 'value' => 'exam', '--apply' => true, '--digest' => $digest, '--by' => 'tester',
        ])->assertSuccessful();

        $this->assertTrue($this->school->fresh()->termMarkIsExamOnly());
        $receipt = OperationReceipt::sole();
        $this->assertSame('setting.set', $receipt->operation);
        $this->assertSame($digest, $receipt->digest);
        $this->assertSame('tester', $receipt->actor);
        $this->assertSame(['weighted', 'exam'], [$receipt->effect['from'], $receipt->effect['to']]);
    }

    public function test_apply_is_refused_when_the_setting_changed_since_the_preview(): void
    {
        $digest = $this->previewDigest('term_mark', 'exam');
        SchoolConfig::create(['school_id' => $this->school->id, 'key' => 'term_mark', 'value' => 'exam']);

        $this->artisan('kubo:setting', ['key' => 'term_mark', 'value' => 'exam', '--apply' => true, '--digest' => $digest])
            ->expectsOutputToContain('Preview again')
            ->assertFailed();
        $this->assertSame(0, OperationReceipt::count());
    }

    public function test_apply_is_refused_with_another_requests_digest(): void
    {
        $digest = $this->previewDigest('report_type', 'book');

        $this->artisan('kubo:setting', ['key' => 'term_mark', 'value' => 'exam', '--apply' => true, '--digest' => $digest])
            ->assertFailed();
        $this->assertFalse($this->school->fresh()->termMarkIsExamOnly());
    }

    public function test_apply_without_digest_is_refused(): void
    {
        $this->artisan('kubo:setting', ['key' => 'term_mark', 'value' => 'exam', '--apply' => true])
            ->expectsOutputToContain('--apply needs --digest')
            ->assertFailed();
    }

    public function test_unknown_keys_and_values_are_refused(): void
    {
        $this->artisan('kubo:setting', ['key' => 'enabled_modules', 'value' => 'x'])
            ->expectsOutputToContain('Unknown setting')->assertFailed();
        $this->artisan('kubo:setting', ['key' => 'term_mark', 'value' => 'average'])
            ->expectsOutputToContain('Allowed: weighted, exam')->assertFailed();
    }

    public function test_boolean_setting_uses_on_and_off(): void
    {
        $digest = $this->previewDigest('gate_exercises_by_lesson_plan', 'on');
        $this->artisan('kubo:setting', [
            'key' => 'gate_exercises_by_lesson_plan', 'value' => 'on', '--apply' => true, '--digest' => $digest,
        ])->assertSuccessful();

        $this->assertTrue($this->school->fresh()->config('gate_exercises_by_lesson_plan'));
        $this->assertSame('on', SchoolSettings::forSchool()->current()['gate_exercises_by_lesson_plan']);
    }

    public function test_applying_the_current_value_changes_nothing_but_is_recorded(): void
    {
        $digest = $this->previewDigest('term_mark', 'weighted');
        $this->artisan('kubo:setting', ['key' => 'term_mark', 'value' => 'weighted', '--apply' => true, '--digest' => $digest])
            ->expectsOutputToContain('(it already was)')
            ->assertSuccessful();

        $this->assertSame(0, SchoolConfig::where('key', 'term_mark')->count());
        $this->assertFalse(OperationReceipt::sole()->effect['changes']);
    }

    public function test_the_backup_contact_is_a_text_set_and_removed_like_any_setting(): void
    {
        $this->artisan('kubo:setting', ['key' => 'backup_contact', 'value' => 'Alpha, +220 000 0000'])
            ->expectsOutputToContain('backup_contact: none -> Alpha, +220 000 0000')
            ->assertSuccessful();
        $this->assertNull($this->school->fresh()->config(SchoolConfig::BACKUP_CONTACT));

        $digest = $this->previewDigest('backup_contact', '  Alpha, +220 000 0000 ');
        $this->artisan('kubo:setting', [
            'key' => 'backup_contact', 'value' => 'Alpha, +220 000 0000', '--apply' => true, '--digest' => $digest, '--by' => 'tester',
        ])->assertSuccessful();
        $this->assertSame('Alpha, +220 000 0000', \App\Support\BackupStatus::contact());

        $this->artisan('kubo:setting', ['--json' => true])
            ->expectsOutputToContain('"backup_contact":"Alpha, +220 000 0000"')
            ->assertSuccessful();

        $digest = $this->previewDigest('backup_contact', 'none');
        $this->artisan('kubo:setting', [
            'key' => 'backup_contact', 'value' => 'none', '--apply' => true, '--digest' => $digest,
        ])->assertSuccessful();
        $this->assertNull(\App\Support\BackupStatus::contact());
        $this->assertSame(2, OperationReceipt::count());
    }

    public function test_a_text_setting_refuses_an_empty_or_too_long_value(): void
    {
        $this->artisan('kubo:setting', ['key' => 'backup_contact', 'value' => '   '])
            ->expectsOutputToContain('backup_contact takes a text of 1 to 200 characters')
            ->assertFailed();
        $this->artisan('kubo:setting', ['key' => 'backup_contact', 'value' => str_repeat('x', 201)])
            ->assertFailed();
    }

    public function test_the_receipt_keeps_the_approval_the_apply_carries_out(): void
    {
        $digest = $this->previewDigest('term_mark', 'exam');

        $this->artisan('kubo:setting', [
            'key' => 'term_mark', 'value' => 'exam', '--apply' => true, '--digest' => $digest,
            '--by' => 'agent@mac', '--approval' => 'bextrust:ask-7f3a',
        ])->assertSuccessful();

        $receipt = OperationReceipt::sole();
        $this->assertSame('agent@mac', $receipt->actor);
        $this->assertSame('bextrust:ask-7f3a', $receipt->approval);
    }

    public function test_a_digest_holds_on_its_own_server_only(): void
    {
        \App\Support\Server::fake('rpi-kubo-riverside');
        $riverside = $this->previewDigest('backup_contact', 'Alpha');
        $this->artisan('kubo:setting', ['key' => 'backup_contact', 'value' => 'Alpha'])
            ->expectsOutputToContain('server: rpi-kubo-riverside')
            ->assertSuccessful();

        // The same change, previewed on another school's server, gets another digest,
        // and that server refuses the one approved for Riverside.
        \App\Support\Server::fake('rpi-kubo-lakeside');
        $this->assertNotSame($riverside, $this->previewDigest('backup_contact', 'Alpha'));
        $this->artisan('kubo:setting', [
            'key' => 'backup_contact', 'value' => 'Alpha', '--apply' => true, '--digest' => $riverside,
        ])->assertFailed();
        $this->assertSame(0, OperationReceipt::count());

        \App\Support\Server::fake(null);
    }
}
