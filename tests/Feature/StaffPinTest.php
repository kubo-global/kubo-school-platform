<?php

namespace Tests\Feature;

use App\Models\OperationReceipt;
use App\Models\User;
use App\Operations\StaffPin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Staff choose their own six-digit PIN at school, on the screen of whoever
 * manages the accounts; wrong tries lock the account.
 */
class StaffPinTest extends TestCase
{
    use RefreshDatabase;

    private User $newTeacher;

    public function setUp(): void
    {
        parent::setUp();
        $this->newTeacher = User::create(['first_name' => 'Awa', 'last_name' => 'Pending', 'password' => bcrypt(str()->random(40)), 'uses_pin' => true, 'sign_in_pending' => true]);
        $this->newTeacher->assignRole('teacher');
    }

    private function signIn(User $user, string $secret)
    {
        // Past both login rate limits, so the lock is what is being tested.
        $this->travel(2)->minutes();

        return $this->post(route('login.attempt'), ['id' => (string) $user->id, 'password' => $secret]);
    }

    public function test_an_account_without_a_pin_cannot_sign_in_and_says_why(): void
    {
        $this->signIn($this->newTeacher, '000000')
            ->assertSessionHasErrors(['id' => 'Your sign-in is not set up yet. Ask the headmaster to set it up with you.']);
        $this->assertGuest();
    }

    public function test_the_headmaster_sets_it_up_and_the_teacher_signs_in_with_the_pin(): void
    {
        $this->actingAs($this->headmaster)
            ->post(route('users.pin.store', $this->newTeacher), ['pin' => '480371', 'pin_confirmation' => '480371'])
            ->assertRedirect(route('users.index'));
        $this->post(route('logout'));
        auth()->logout();

        $this->newTeacher->refresh();
        $this->assertFalse($this->newTeacher->sign_in_pending);
        $receipt = OperationReceipt::where('operation', 'user.pin')->sole();
        $this->assertStringStartsWith("user:{$this->headmaster->id} ", $receipt->actor);
        $this->assertStringNotContainsString('480371', json_encode($receipt->effect));

        $this->signIn($this->newTeacher, '480371');
        $this->assertAuthenticatedAs($this->newTeacher);
    }

    public function test_easy_or_mismatched_pins_are_refused(): void
    {
        foreach (['123456', '111111', '654321', '12345', 'abcdef'] as $pin) {
            $this->assertNotNull(StaffPin::problem($pin), $pin);
        }
        $this->assertNull(StaffPin::problem('480371'));

        $this->actingAs($this->headmaster)
            ->post(route('users.pin.store', $this->newTeacher), ['pin' => '123456', 'pin_confirmation' => '123456'])
            ->assertSessionHasErrors('pin');
        $this->actingAs($this->headmaster)
            ->post(route('users.pin.store', $this->newTeacher), ['pin' => '480371', 'pin_confirmation' => '480372'])
            ->assertSessionHasErrors('pin');
        $this->assertTrue($this->newTeacher->refresh()->sign_in_pending);
    }

    public function test_only_who_manages_accounts_can_set_a_pin(): void
    {
        $this->actingAs($this->teacher)
            ->post(route('users.pin.store', $this->newTeacher), ['pin' => '480371', 'pin_confirmation' => '480371'])
            ->assertForbidden();
        $this->assertTrue($this->newTeacher->refresh()->sign_in_pending);
    }

    public function test_ten_wrong_tries_lock_the_account_until_a_new_pin(): void
    {
        StaffPin::set($this->newTeacher, '480371');

        // Every wrong try counts; the last one before the lock is set directly,
        // so the test does not sign in ten times.
        $this->signIn($this->newTeacher, '000001');
        $this->signIn($this->newTeacher, '000002');
        $this->assertSame(2, $this->newTeacher->refresh()->failed_logins);
        $this->assertNull($this->newTeacher->locked_at);
        $this->newTeacher->forceFill(['failed_logins' => StaffPin::LOCK_AFTER - 1])->save();
        $this->signIn($this->newTeacher, '000003');
        $this->assertNotNull($this->newTeacher->refresh()->locked_at);

        // Even the right PIN does not open a locked account.
        $this->signIn($this->newTeacher, '480371')
            ->assertSessionHasErrors(['id' => 'This account is locked after too many wrong tries. Ask the headmaster to set a new PIN with you.']);
        $this->assertGuest();

        StaffPin::set($this->newTeacher, '592048');
        $this->signIn($this->newTeacher, '592048');
        $this->assertAuthenticatedAs($this->newTeacher);
    }

    public function test_a_right_pin_clears_earlier_wrong_tries(): void
    {
        StaffPin::set($this->newTeacher, '480371');
        $this->signIn($this->newTeacher, '000001');
        $this->signIn($this->newTeacher, '480371');

        $this->assertSame(0, $this->newTeacher->refresh()->failed_logins);
    }

    public function test_the_sign_in_page_knows_who_uses_a_pin(): void
    {
        // Js::from escapes the quotes of the account list it writes into the page.
        $this->get(route('login'))->assertOk()->assertSee('\u0022pin\u0022', false)->assertSee("pin ? 'PIN' : 'Password'", false);
    }
}
