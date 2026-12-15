<?php

namespace Tests\Feature;

use App\Models\Enrollment;
use App\Models\OperationReceipt;
use App\Models\School;
use App\Models\StaffStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StaffAccountsCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    public function setUp(): void
    {
        parent::setUp();
        $school = School::factory()->create();
        StaffStatus::create(['school_id' => $school->id, 'label' => 'Permanent', 'display_order' => 1]);
        $this->file = tempnam(sys_get_temp_dir(), 'staff');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    private function export(): array
    {
        Artisan::call('kubo:staff');

        return json_decode(Artisan::output(), true);
    }

    private function preview(array $file): array
    {
        file_put_contents($this->file, json_encode($file));
        $code = Artisan::call('kubo:staff', ['file' => $this->file, '--json' => true]);

        return ['code' => $code] + json_decode(Artisan::output(), true);
    }

    private function apply(array $file, ?string $digest = null): array
    {
        $digest ??= $this->preview($file)['preview']['digest'];
        $code = Artisan::call('kubo:staff', ['file' => $this->file, '--apply' => true, '--digest' => $digest, '--by' => 'agent', '--approval' => 'ask-1', '--json' => true]);

        return ['code' => $code] + json_decode(Artisan::output(), true);
    }

    #[Test]
    public function the_export_lists_staff_and_previews_as_no_change(): void
    {
        $export = $this->export();
        $ids = array_column($export['staff'], 'id');

        $this->assertContains($this->teacher->id, $ids);
        $this->assertContains($this->headmaster->id, $ids);
        $this->assertNotContains($this->student->id, $ids);
        $this->assertSame(['Permanent'], $export['statuses']);
        $this->assertArrayNotHasKey('password', $export['staff'][0]);

        // An address stored before this check existed still reads back.
        $this->teacher->forceFill(['email' => 'aji fatou.jabang@example.test'])->save();
        $export = $this->export();

        $head = collect($export['staff'])->firstWhere('id', $this->headmaster->id);
        $this->assertSame('role', $head['health_access']);

        $preview = $this->preview($export);
        $this->assertSame(0, $preview['code']);
        $this->assertSame([], $preview['preview']['changes']);

        $bad = $this->preview(['staff' => [['id' => $this->teacher->id, 'email' => 'not an address']]]);
        $this->assertSame(1, $bad['code']);
        $this->assertStringContainsString('not an email address', $bad['error']);
    }

    #[Test]
    public function a_changed_file_is_applied_with_one_receipt(): void
    {
        $result = $this->apply(['staff' => [
            ['id' => $this->teacher->id, 'roles' => ['caregiver', 'teacher'], 'health_access' => true, 'status' => 'permanent', 'prn' => 'PRN-77', 'appointed' => '2020-09-01', 'phone' => '7001234'],
            ['id' => $this->admin->id, 'archived' => true],
            ['first' => 'Fatou', 'last' => 'Ceesay', 'roles' => ['teacher'], 'email' => 'fatou@example.test'],
        ]]);

        $this->assertSame(0, $result['code']);
        $teacher = $this->teacher->fresh();
        $this->assertTrue($teacher->hasRole('caregiver'));
        $this->assertTrue($teacher->hasDirectPermission('view medical records'));
        $this->assertSame('PRN-77', $teacher->staffProfile->prn);
        $this->assertSame('Permanent', $teacher->staffProfile->status->label);
        $this->assertSame('2020-09-01', $teacher->staffProfile->appointed_on->format('Y-m-d'));
        $this->assertSame('7001234', $teacher->profile->primary_phone);
        $this->assertEquals(1, $this->admin->fresh()->archived);

        $fatou = User::where('email', 'fatou@example.test')->first();
        $this->assertTrue($fatou->hasRole('teacher'));
        $this->assertTrue($fatou->uses_pin);
        $this->assertTrue($fatou->sign_in_pending);
        $this->assertSame([['id' => $fatou->id, 'name' => 'Fatou Ceesay']], $result['new']);

        $receipt = OperationReceipt::where('operation', 'staff.accounts')->sole();
        $this->assertSame('agent', $receipt->actor);
        $this->assertSame('ask-1', $receipt->approval);
        $words = json_encode($receipt->effect);
        $this->assertStringContainsString('PRN set', $words);
        $this->assertStringNotContainsString('PRN-77', $words);
        $this->assertStringNotContainsString('7001234', $words);

        $this->assertSame([], $this->preview($this->export())['preview']['changes']);
    }

    #[Test]
    public function passwords_stay_out_of_the_file(): void
    {
        $preview = $this->preview(['staff' => [['first' => 'Lamin', 'last' => 'Touray', 'roles' => ['teacher'], 'password' => 'secret']]]);

        $this->assertSame(1, $preview['code']);
        $this->assertStringContainsString('passwords and PINs stay out of the file', $preview['error']);
        $this->assertFalse(User::where('first_name', 'Lamin')->exists());
    }

    #[Test]
    public function an_account_with_data_cannot_be_removed_but_an_empty_one_can(): void
    {
        Enrollment::factory()->create(['user_id' => $this->teacher->id]);
        $refused = $this->preview(['staff' => [['id' => $this->teacher->id, 'remove' => true]]]);
        $this->assertSame(1, $refused['code']);
        $this->assertStringContainsString('enrolments', $refused['error']);
        $this->assertStringContainsString('Archive it instead', $refused['error']);

        $spare = User::create(['first_name' => 'Spare', 'last_name' => 'Account', 'password' => bcrypt('x')]);
        $spare->assignRole('teacher');
        $result = $this->apply(['staff' => [['id' => $spare->id, 'remove' => true]]]);
        $this->assertSame(0, $result['code']);
        $this->assertNull(User::find($spare->id));
    }

    #[Test]
    public function someone_must_still_manage_the_school(): void
    {
        $preview = $this->preview(['staff' => [
            ['id' => $this->headmaster->id, 'archived' => true],
            ['id' => $this->admin->id, 'roles' => ['teacher']],
        ]]);

        $this->assertSame(1, $preview['code']);
        $this->assertStringContainsString('no active headmaster or admin', $preview['error']);
    }

    #[Test]
    public function health_access_through_a_role_is_changed_with_the_role(): void
    {
        $preview = $this->preview(['staff' => [['id' => $this->headmaster->id, 'health_access' => false]]]);

        $this->assertSame(1, $preview['code']);
        $this->assertStringContainsString('through their role', $preview['error']);
    }

    #[Test]
    public function a_second_account_with_the_same_name_needs_new(): void
    {
        $same = ['first' => $this->teacher->first_name, 'last' => $this->teacher->last_name, 'roles' => ['teacher']];

        $refused = $this->preview(['staff' => [$same]]);
        $this->assertSame(1, $refused['code']);
        $this->assertStringContainsString("id {$this->teacher->id}", $refused['error']);

        $this->assertSame(0, $this->apply(['staff' => [$same + ['new' => true]]])['code']);
        $this->assertSame(2, User::where('first_name', $this->teacher->first_name)->where('last_name', $this->teacher->last_name)->count());
    }

    #[Test]
    public function pupils_and_stale_previews_are_refused(): void
    {
        $pupil = $this->preview(['staff' => [['id' => $this->student->id, 'archived' => true]]]);
        $this->assertSame(1, $pupil['code']);
        $this->assertStringContainsString('is a pupil', $pupil['error']);

        $file = ['staff' => [['id' => $this->teacher->id, 'archived' => true]]];
        $digest = $this->preview($file)['preview']['digest'];
        $this->teacher->forceFill(['email' => 'moved@example.test'])->save();
        $stale = $this->apply($file, $digest);
        $this->assertSame(1, $stale['code']);
        $this->assertStringContainsString('digest differs', $stale['error']);
        $this->assertEquals(0, $this->teacher->fresh()->archived);
    }
}
