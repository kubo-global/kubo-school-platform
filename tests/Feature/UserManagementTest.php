<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Ports the legacy admin UsersTest coverage onto the new User Management
 * interface. All routes are gated by auth + permission:manage users; the
 * headmaster role holds it.
 */
class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_user_can_be_created_with_a_role(): void
    {
        $this->actingAs($this->headmaster)
            ->post(route('users.store'), [
                'first_name' => 'Amie',
                'last_name' => 'Jallow',
                'email' => 'amie@example.com',
                'password' => 'secret',
                'roles' => ['teacher'],
            ])
            ->assertRedirect(route('users.index'));

        $this->assertDatabaseHas('users', [
            'first_name' => 'Amie',
            'last_name' => 'Jallow',
            'email' => 'amie@example.com',
        ]);

        $user = User::where('email', 'amie@example.com')->first();
        $this->assertTrue($user->hasRole('teacher'));
    }

    #[Test]
    public function a_user_can_be_updated(): void
    {
        $user = User::factory()->create([
            'first_name' => 'Old',
            'last_name' => 'Name',
            'email' => 'old@example.com',
        ]);
        $user->assignRole('teacher');

        $this->actingAs($this->headmaster)
            ->put(route('users.update', $user), [
                'first_name' => 'New',
                'last_name' => 'Name',
                'email' => 'new@example.com',
                'roles' => ['headmaster'],
            ])
            ->assertRedirect(route('users.index'));

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'first_name' => 'New',
            'email' => 'new@example.com',
        ]);
        $this->assertTrue($user->fresh()->hasRole('headmaster'));
    }

    #[Test]
    public function a_users_password_can_be_reset(): void
    {
        $user = User::factory()->create(['password' => bcrypt('original'), 'failed_logins' => 10, 'locked_at' => now()]);

        $response = $this->actingAs($this->headmaster)
            ->post(route('users.reset-password', $user))
            ->assertRedirect();

        // A one-off temporary password, shown once to the headmaster, never a
        // shared default; the account must choose its own at the next sign-in.
        $message = session('success');
        $this->assertMatchesRegularExpression('/: ([a-z2-9]{4}-[a-z2-9]{4}-[a-z2-9]{4})\./', $message);
        preg_match('/: ([a-z2-9]{4}-[a-z2-9]{4}-[a-z2-9]{4})\./', $message, $m);
        $fresh = $user->fresh();
        $this->assertTrue(Hash::check($m[1], $fresh->password));
        $this->assertFalse(Hash::check('secret', $fresh->password));
        $this->assertTrue($fresh->must_change_password);
        $this->assertNull($fresh->locked_at);
        $this->assertSame(0, $fresh->failed_logins);

        $receipt = \App\Models\OperationReceipt::where('operation', 'user.password-reset')->sole();
        $this->assertStringNotContainsString($m[1], json_encode($receipt->effect));
        $this->assertStringContainsString("user:{$this->headmaster->id}", $receipt->actor);
    }

    #[Test]
    public function two_resets_give_different_passwords(): void
    {
        $user = User::factory()->create();
        $this->actingAs($this->headmaster)->post(route('users.reset-password', $user));
        $first = session('success');
        $this->actingAs($this->headmaster)->post(route('users.reset-password', $user));
        $this->assertNotSame($first, session('success'));
    }

    #[Test]
    public function a_pupils_password_cannot_be_reset_here(): void
    {
        $this->actingAs($this->headmaster)
            ->post(route('users.reset-password', $this->student))
            ->assertNotFound();
    }

    #[Test]
    public function a_user_can_be_archived_and_restored(): void
    {
        $user = User::factory()->create(['archived' => false]);

        $this->actingAs($this->headmaster)
            ->post(route('users.toggle-archive', $user))
            ->assertRedirect();
        $this->assertTrue((bool) $user->fresh()->archived);

        $this->actingAs($this->headmaster)
            ->post(route('users.toggle-archive', $user))
            ->assertRedirect();
        $this->assertFalse((bool) $user->fresh()->archived);
    }

    #[Test]
    public function a_user_without_enrollments_can_be_deleted(): void
    {
        $user = User::factory()->create();

        $this->actingAs($this->headmaster)
            ->delete(route('users.destroy', $user))
            ->assertRedirect(route('users.index'));

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    }

    #[Test]
    public function a_plain_teacher_cannot_manage_users(): void
    {
        $this->actingAs($this->teacher)
            ->post(route('users.store'), [
                'first_name' => 'Blocked',
                'last_name' => 'Teacher',
                'password' => 'secret',
                'roles' => ['teacher'],
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('users', ['first_name' => 'Blocked', 'last_name' => 'Teacher']);
    }
}
