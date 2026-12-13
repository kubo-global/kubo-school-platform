<?php

namespace Tests\Feature;

use App\Models\BackupLog;
use App\Models\School;
use App\Models\User;
use App\Support\BackupStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The school sees its backups itself: the copy on its own server and the copy
 * away from it, each late after its own number of days, and whom to call. So a
 * stopped backup job is noticed at the school, whoever looks after its server.
 */
class BackupStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function backup(string $copy, string $at): BackupLog
    {
        $log = BackupLog::recordSuccess('scheduled', 'test', 1000, null, null, $copy);
        $log->forceFill(['created_at' => Carbon::parse($at), 'updated_at' => Carbon::parse($at)])->save();

        return $log;
    }

    #[Test]
    public function without_any_backup_both_copies_are_late(): void
    {
        $this->assertSame(
            "No backup on the school's server yet. No backup away from the school yet",
            BackupStatus::summary(),
        );
    }

    #[Test]
    public function recent_copies_of_both_kinds_read_as_backed_up(): void
    {
        Carbon::setTestNow('2026-12-13 15:00:00');
        $this->backup(BackupLog::LOCAL, '2026-12-13 02:05:00');
        $this->backup(BackupLog::OFFSITE, '2026-12-11 14:00:00');

        $this->assertFalse(BackupStatus::anyLate());
        $this->assertSame('Backups up to date', BackupStatus::summary());
        $this->assertSame(
            "On the school's server: last night. Away from the school: 2 days ago.",
            BackupStatus::detail(),
        );
    }

    #[Test]
    public function each_kind_is_late_after_its_own_days(): void
    {
        Carbon::setTestNow('2026-12-13 15:00:00');
        $this->backup(BackupLog::LOCAL, '2026-12-10 02:05:00');   // 3 days: late (2)
        $this->backup(BackupLog::OFFSITE, '2026-12-08 14:00:00'); // 5 days: fine (7)

        $this->assertSame("No backup on the school's server for 3 days", BackupStatus::summary());

        $this->backup(BackupLog::LOCAL, '2026-12-13 02:05:00');
        $this->backup(BackupLog::OFFSITE, '2026-12-04 14:00:00');
        // The newest offsite copy still counts, not the older one.
        $this->assertFalse(BackupStatus::anyLate());

        Carbon::setTestNow('2026-12-17 15:00:00');
        $this->backup(BackupLog::LOCAL, '2026-12-17 02:05:00');
        $this->assertSame('No backup away from the school for 9 days', BackupStatus::summary());
    }

    #[Test]
    public function a_failed_backup_does_not_count(): void
    {
        BackupLog::recordFailure('scheduled', 'test', 'disk full', null, BackupLog::OFFSITE);

        $this->assertNull(BackupLog::lastSuccessful(BackupLog::OFFSITE));
    }

    #[Test]
    public function a_report_says_which_copy_it_is_and_counts_as_local_without(): void
    {
        $this->postJson(route('backup.report'), ['method' => 'scheduled', 'destination' => 'vm', 'copy' => 'offsite', 'status' => 'success'])->assertOk();
        $this->postJson(route('backup.report'), ['method' => 'scheduled', 'destination' => '/var/backups/kubo', 'status' => 'success'])->assertOk();
        $this->postJson(route('backup.report'), ['method' => 'scheduled', 'destination' => 'x', 'copy' => 'cloud', 'status' => 'success'])->assertUnprocessable();

        $this->assertSame('offsite', BackupLog::where('destination', 'vm')->value('copy'));
        $this->assertSame('local', BackupLog::where('destination', '/var/backups/kubo')->value('copy'));
    }

    #[Test]
    public function the_headmaster_sees_the_status_on_the_dashboard_and_a_teacher_does_not(): void
    {
        $this->actingAs($this->headmaster)->get(route('home'))
            ->assertOk()->assertSee('No backup away from the school yet');

        $this->actingAs($this->teacher)->get(route('home'))
            ->assertOk()->assertDontSee('away from the school');
    }

    #[Test]
    public function the_headmaster_sees_the_two_copies_and_nothing_technical(): void
    {
        // A school system admin exists (TestCase), so downloading is theirs.
        BackupLog::recordSuccess('scheduled', '/var/backups/kubo on the Pi', 1000);

        // The headmaster: the two copies, nothing technical.
        $this->actingAs($this->headmaster)->get(route('backup.index'))
            ->assertOk()
            ->assertSee('No backup away from the school yet')
            ->assertDontSee('Download backup now')
            ->assertDontSee('Recent backups')
            ->assertDontSee('/var/backups/kubo on the Pi')
            ->assertDontSee('For IT administrators');

        // Whoever looks after the server: the list, the download, the IT notes.
        $this->actingAs($this->systemAdmin)->get(route('backup.index'))
            ->assertOk()
            ->assertSee('Download backup now')
            ->assertSee('Recent backups')
            ->assertSee('/var/backups/kubo on the Pi')
            ->assertSee('For IT administrators');

        $this->actingAs($this->teacher)->get(route('backup.index'))->assertForbidden();
    }

    #[Test]
    public function a_late_backup_says_whom_to_call(): void
    {
        School::factory()->create();

        $this->actingAs($this->headmaster)
            ->post(route('backup.contact'), ['contact' => 'Robby, +220 1234567'])
            ->assertRedirect(route('backup.index'));

        $this->actingAs($this->headmaster)->get(route('backup.index'))
            ->assertSee('Call', false)->assertSee('Robby, +220 1234567');

        $this->actingAs($this->teacher)
            ->post(route('backup.contact'), ['contact' => 'someone else'])
            ->assertForbidden();
        $this->assertSame('Robby, +220 1234567', BackupStatus::contact());
    }

    #[Test]
    public function the_support_account_does_not_take_backups_from_the_headmaster(): void
    {
        // A school without its own system admin: the headmaster stands in.
        $this->systemAdmin->removeRole('system_admin');
        $this->artisan('kubo:support', ['--path' => true])->assertSuccessful();
        app()->forgetInstance('fallback.system_admin_exists');

        $this->assertTrue(User::find($this->headmaster->id)->can('manage backups'));
    }

    #[Test]
    public function kubo_backups_recorded_in_lower_case_read_as_kubo_in_capitals(): void
    {
        BackupLog::recordSuccess('external', 'kubo backup, copied off the server', 1000, null, null, BackupLog::OFFSITE);

        (include database_path('migrations/2026_12_13_000002_kubo_in_capitals_in_backup_logs.php'))->up();

        $this->assertSame('KUBO backup, copied off the server', BackupLog::value('destination'));
    }
}
