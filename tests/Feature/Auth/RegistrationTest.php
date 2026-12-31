<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\OneTimePasswords\Notifications\OneTimePasswordNotification;
use Tests\TestCase;

/**
 * Signing up on app. makes a Basic account, once the PIN shows they own the email. Full accounts come from
 * an Invite (AccountInviteTest).
 */
class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'correct-horse-battery-staple';

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    private function register(string $email = 'new@example.com', string $name = 'New Person')
    {
        return $this->post($this->appUrl('/register'), [
            'name' => $name,
            'email' => $email,
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ]);
    }

    private function enterPin(User $user)
    {
        return $this->post($this->appUrl('/confirm-email'), ['pin' => $user->createOneTimePassword()->password]);
    }

    public function test_the_sign_up_page_can_be_rendered(): void
    {
        $this->get($this->appUrl('/register'))
            ->assertOk()
            ->assertViewIs('manage')
            ->assertInertia(fn (Assert $page) => $page->component('Manage/Auth/Register'));
    }

    public function test_signing_up_makes_a_basic_account_once_the_pin_is_entered(): void
    {
        $this->register()->assertRedirect(route('confirm-email'));

        $user = User::where('email', 'new@example.com')->firstOrFail();
        $this->assertGuest();
        $this->assertFalse(Hash::check(self::PASSWORD, $user->password));
        Notification::assertSentTo($user, OneTimePasswordNotification::class);

        $this->get(route('confirm-email'))
            ->assertInertia(fn (Assert $page) => $page->component('Manage/Auth/ConfirmEmail')->where('email', 'new@example.com'));

        $this->enterPin($user)->assertRedirect('/');

        $user->refresh();
        $this->assertAuthenticatedAs($user);
        $this->assertTrue($user->isJudgeOnly());
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertTrue(Hash::check(self::PASSWORD, $user->password));
    }

    public function test_signing_up_returns_to_the_page_that_asked(): void
    {
        $this->get(route('account'))->assertRedirect(route('login'));

        $this->register();
        $this->enterPin(User::where('email', 'new@example.com')->firstOrFail())->assertRedirect(route('account'));
    }

    public function test_a_wrong_pin_does_not_sign_in(): void
    {
        $this->register();
        $user = User::where('email', 'new@example.com')->firstOrFail();
        $pin = $user->createOneTimePassword()->password;

        $this->post($this->appUrl('/confirm-email'), ['pin' => $pin === '123456' ? '654321' : '123456'])
            ->assertSessionHasErrors('pin');

        $this->assertGuest();
        $this->assertFalse($user->refresh()->hasVerifiedEmail());
    }

    public function test_an_email_with_an_account_cannot_sign_up_again(): void
    {
        User::factory()->create(['email' => 'new@example.com']);

        $this->register()->assertSessionHasErrors('email');
        Notification::assertNothingSent();
    }

    public function test_an_account_an_organiser_made_is_claimed_not_overwritten(): void
    {
        $official = User::factory()->unverified()->create(['name' => 'Jo', 'email' => 'jo@example.com', 'judge_only' => true]);

        $this->register('jo@example.com', 'Jo Claimed');
        // nothing changes until the PIN
        $this->assertSame('Jo', $official->refresh()->name);
        $this->assertFalse(Hash::check(self::PASSWORD, $official->password));

        $this->enterPin($official);
        $this->assertSame('Jo Claimed', $official->refresh()->name);
        $this->assertTrue(Hash::check(self::PASSWORD, $official->password));
        $this->assertSame(1, User::where('email', 'jo@example.com')->count());
    }

    public function test_pins_can_be_sent_again_but_not_endlessly(): void
    {
        $this->register();

        $this->post($this->appUrl('/confirm-email/resend'))->assertSessionHas('status');
        $this->post($this->appUrl('/confirm-email/resend'))->assertSessionHas('status');
        $this->post($this->appUrl('/confirm-email/resend'))->assertSessionHasErrors('pin');
    }

    public function test_the_pin_page_needs_someone_to_confirm(): void
    {
        $this->get(route('confirm-email'))->assertRedirect(route('login'));
        $this->post($this->appUrl('/confirm-email'), ['pin' => '123456'])->assertRedirect(route('login'));
        $this->post($this->appUrl('/confirm-email/resend'))->assertRedirect(route('login'));
    }
}
