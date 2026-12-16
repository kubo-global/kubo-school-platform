<?php

namespace Tests\Feature;

use App\Models\OperationReceipt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * kubo:roles: the Permissions tab by command. The key to every other permission,
 * so it never applies without an approval, and never leaves the school without
 * someone who can open the tab.
 */
class RolesCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    public function setUp(): void
    {
        parent::setUp();
        $this->file = tempnam(sys_get_temp_dir(), 'roles');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    private function export(): array
    {
        Artisan::call('kubo:roles');

        return json_decode(Artisan::output(), true);
    }

    private function roles(array $file, array $args = []): array
    {
        file_put_contents($this->file, json_encode($file));
        $code = Artisan::call('kubo:roles', ['file' => $this->file, '--json' => true] + $args);

        return ['code' => $code] + json_decode(Artisan::output(), true);
    }

    #[Test]
    public function the_export_lists_each_role_and_reads_back_unchanged(): void
    {
        $file = $this->export();

        $this->assertSame(['headmaster', 'admin', 'system_admin', 'teacher', 'caregiver', 'assistant_coordinator'], array_keys($file['roles']));
        $this->assertArrayNotHasKey('student', $file['roles']);
        $this->assertContains('manage permissions', $file['roles']['headmaster']);
        $this->assertContains('view medical records', $file['permissions']);
        $this->assertSame([], $this->roles($file)['preview']['changes']);
    }

    #[Test]
    public function a_change_is_previewed_in_words_and_applied_only_with_an_approval(): void
    {
        $file = $this->export();
        $file['roles']['teacher'][] = 'view medical records';
        $file['roles']['admin'] = array_values(array_diff($file['roles']['admin'], ['manage users']));
        unset($file['roles']['caregiver']);

        $preview = $this->roles($file)['preview'];
        $this->assertSame([
            'admin (1 active account): loses manage users',
            'teacher (1 active account): gains view medical records',
        ], $preview['changes']);
        $this->assertFalse($this->teacher->fresh()->can('view medical records'));

        $refused = $this->roles($file, ['--apply' => true, '--digest' => $preview['digest'], '--by' => 'agent']);
        $this->assertSame(1, $refused['code']);
        $this->assertStringContainsString('only with an approval', $refused['error']);
        $this->assertSame(0, OperationReceipt::count());

        $done = $this->roles($file, ['--apply' => true, '--digest' => $preview['digest'], '--by' => 'agent', '--approval' => 'ask-12']);
        $this->assertSame(0, $done['code']);
        $receipt = OperationReceipt::findOrFail($done['receipt']);
        $this->assertSame(['roles.permissions', 'agent', 'ask-12'], [$receipt->operation, $receipt->actor, $receipt->approval]);
        $this->assertTrue($this->teacher->fresh()->can('view medical records'), 'the permission cache is cleared');
        $this->assertFalse(Role::findByName('admin')->hasPermissionTo('manage users'));
        $this->assertSame([], $this->roles($this->export())['preview']['changes']);
    }

    #[Test]
    public function someone_at_school_always_keeps_the_key_to_the_permissions_tab(): void
    {
        $file = $this->export();
        $file['roles']['headmaster'] = array_values(array_diff($file['roles']['headmaster'], ['manage permissions']));
        $this->assertSame(['headmaster (1 active account): loses manage permissions'], $this->roles($file)['preview']['changes'],
            'system_admin still holds it');

        $file['roles']['system_admin'] = array_values(array_diff($file['roles']['system_admin'], ['manage permissions']));
        $this->assertStringContainsString('nobody could open the Permissions tab', $this->roles($file)['error']);

        // A role holding it with only archived accounts does not count.
        $file['roles']['system_admin'][] = 'manage permissions';
        $this->systemAdmin->forceFill(['archived' => true])->save();
        $this->assertStringContainsString('nobody could open the Permissions tab', $this->roles($file)['error']);
    }

    #[Test]
    public function unknown_roles_permissions_and_a_stale_digest_are_refused(): void
    {
        $this->assertStringContainsString('No role student here', $this->roles(['roles' => ['student' => []]])['error']);
        $this->assertStringContainsString('teacher: no permission "fly"', $this->roles(['roles' => ['teacher' => ['fly']]])['error']);
        $this->assertStringContainsString('Not a part of a roles file: users', $this->roles(['users' => []])['error']);

        $stale = $this->roles($this->export(), ['--apply' => true, '--digest' => str_repeat('0', 64), '--approval' => 'ask-1']);
        $this->assertStringContainsString('digest differs', $stale['error']);
    }
}
