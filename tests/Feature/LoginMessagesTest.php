<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What the sign-in screen says when a try fails: in plain words, under the
 * password field, and only once (not also in the page frame's banner).
 */
class LoginMessagesTest extends TestCase
{
    use RefreshDatabase;

    private function wrongTry(array $fields): \Illuminate\Testing\TestResponse
    {
        return $this->from(route('login'))->followingRedirects()->post(route('login.attempt'), $fields);
    }

    #[Test]
    public function a_wrong_password_is_said_once_under_the_field(): void
    {
        $res = $this->wrongTry(['id' => $this->headmaster->id, 'password' => 'wrong']);

        $res->assertOk()
            ->assertSee('That password is not right. Try again.')
            ->assertSee('id="signInProblem"', false)
            ->assertDontSee('These credentials do not match our records.')
            ->assertDontSee('Dismiss');   // the frame's banner
        $this->assertSame(1, substr_count($res->getContent(), 'That password is not right.'));
    }

    #[Test]
    public function the_name_stays_chosen_after_a_wrong_try(): void
    {
        $this->wrongTry(['id' => $this->headmaster->id, 'password' => 'wrong'])
            ->assertSee("=== '".$this->headmaster->id."'", false);
    }

    #[Test]
    public function a_pin_account_hears_about_its_pin(): void
    {
        $this->headmaster->forceFill(['uses_pin' => true])->save();

        $this->wrongTry(['id' => $this->headmaster->id, 'password' => '000000'])
            ->assertSee('That PIN is not right. Try again.');
    }

    #[Test]
    public function the_last_tries_before_the_lock_are_counted_down(): void
    {
        $this->headmaster->forceFill(['failed_logins' => 6])->save();

        $this->wrongTry(['id' => $this->headmaster->id, 'password' => 'wrong'])
            ->assertSee('That password is not right. After 3 more wrong tries the account locks.');

        $this->headmaster->forceFill(['failed_logins' => 8])->save();

        $this->wrongTry(['id' => $this->headmaster->id, 'password' => 'wrong'])
            ->assertSee('After 1 more wrong try the account locks.');
    }

    #[Test]
    public function without_a_name_it_asks_for_one(): void
    {
        $this->wrongTry(['id' => '', 'password' => 'whatever'])
            ->assertSee('Type your name and choose it from the list.')
            ->assertDontSee('The id field is required.');
    }
}
