<?php

namespace Tests\Feature;

use App\Helpers\RouteHelpers;
use App\Models\AccountInvite;
use App\Models\Competition;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Someone accepts an Invite to become an Organiser: signed in to their account if they have one, or creating
 * one if not.
 */
class AccountInviteTest extends TestCase
{
    use RefreshDatabase;

    private Competition $comp;
    private AccountInvite $invite;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->comp = new Competition();
        $this->comp->name = 'Cardiff Classic';
        $this->comp->when = now();
        $this->comp->where = 'Test Pool';
        $this->comp->max_lanes = 8;
        $this->comp->anytimepin = false;
        $this->comp->seed_per_event = false;
        $this->comp->heats_per_event = true;
        $this->comp->use_seeds = true;
        $this->comp->can_be_live = true;
        $this->comp->save();

        $this->invite = new AccountInvite();
        $this->invite->email = 'new@example.com';
        $this->invite->details = ['access' => 'admin'];
        $this->invite->to()->associate($this->comp);
        $this->token = $this->invite->generateToken();
        $this->invite->save();
    }

    public function test_the_invite_page_names_what_they_are_joining(): void
    {
        $this->get(route('invite.show', [$this->invite, 'new@example.com', 'token' => $this->token]))
            ->assertOk()
            ->assertViewIs('manage')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Manage/Auth/InviteNewAccount')
                ->where('invite.id', $this->invite->id)
                ->where('invite.email', 'new@example.com')
                ->where('invite.name', 'Cardiff Classic')
                ->where('invite.to', 'competition'));
    }

    public function test_accepting_creates_the_account_and_makes_them_an_organiser(): void
    {
        $this->post(route('manage.invite.accept-new-account', [$this->invite, 'new@example.com', 'token' => $this->token]), [
            'name' => 'Sam Organiser',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertRedirect(route('comps.view', $this->comp));

        $user = User::where('email', 'new@example.com')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('Sam Organiser', $user->name);
        $this->assertModelMissing($this->invite);
    }

    public function test_accepting_needs_matching_passwords(): void
    {
        $this->post(route('manage.invite.accept-new-account', [$this->invite, 'new@example.com', 'token' => $this->token]), [
            'name' => 'Sam Organiser',
            'password' => 'secret123',
            'password_confirmation' => 'different',
        ])->assertSessionHasErrors(['password' => 'Your passwords do not match.']);

        $this->assertGuest();
        $this->assertModelExists($this->invite);
    }

    public function test_declining_deletes_the_invite_without_an_account(): void
    {
        $this->post(route('manage.invite.decline-new-account', [$this->invite, 'new@example.com', 'token' => $this->token]))
            ->assertRedirect(RouteHelpers::mainRoute('home'));

        $this->assertModelMissing($this->invite);
        $this->assertDatabaseMissing('users', ['email' => 'new@example.com']);
        $this->assertGuest();
    }

    public function test_an_invite_cant_be_used_with_another_email(): void
    {
        $this->post(route('manage.invite.decline-new-account', [$this->invite, 'someone@example.com']))
            ->assertRedirect(RouteHelpers::mainRoute('home', ['notice' => 'invite-invalid']));

        $this->assertModelExists($this->invite);
    }

    public function test_a_gone_invite_sends_a_guest_to_the_public_home_with_a_notice(): void
    {
        $link = route('invite.show', [$this->invite, 'new@example.com', 'token' => $this->token]);
        $this->invite->delete();

        $this->get($link)->assertRedirect(RouteHelpers::mainRoute('home', ['notice' => 'invite-invalid']));
    }

    public function test_a_gone_invite_sends_someone_signed_in_to_their_home_with_an_error(): void
    {
        $user = $this->existingAccount();
        $link = route('invite.show', [$this->invite, 'sam@example.com']);
        $this->invite->delete();

        $this->actingAs($user)->get($link)
            ->assertRedirect(route('manage.home'))
            ->assertSessionHas('alert-error', 'That invite is no longer valid');
    }

    public function test_an_invite_to_a_deleted_competition_is_no_longer_valid(): void
    {
        $this->comp->delete();

        $this->get(route('invite.show', [$this->invite, 'new@example.com', 'token' => $this->token]))
            ->assertRedirect(RouteHelpers::mainRoute('home', ['notice' => 'invite-invalid']));
    }

    public function test_the_public_home_toasts_the_invite_notice(): void
    {
        $this->get(RouteHelpers::mainRoute('home', ['notice' => 'invite-invalid']))
            ->assertOk()
            ->assertSee('That invite is no longer valid');

        $this->get(RouteHelpers::mainRoute('home', ['notice' => 'anything-else']))
            ->assertOk()
            ->assertDontSee('v2-toast-slot', false);
    }

    public function test_someone_signed_in_cant_use_an_invite_for_a_new_account(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('invite.show', [$this->invite, 'new@example.com', 'token' => $this->token]))
            ->assertRedirect(route('manage.home'))
            ->assertSessionHas('alert-error', 'That invite is for a different account');
    }

    private function existingAccount(): User
    {
        $this->invite->email = 'sam@example.com';
        $this->invite->save();

        return User::factory()->create(['email' => 'sam@example.com']);
    }

    public function test_an_existing_account_gets_the_accept_page(): void
    {
        $user = $this->existingAccount();

        $this->actingAs($user)
            ->get(route('invite.show', [$this->invite, 'sam@example.com']))
            ->assertOk()
            ->assertViewIs('manage')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Manage/Auth/InviteExistingAccount')
                ->where('invite.id', $this->invite->id)
                ->where('invite.name', 'Cardiff Classic')
                ->where('invite.to', 'competition'));
    }

    public function test_an_existing_account_signs_in_before_seeing_the_invite(): void
    {
        $this->existingAccount();

        $this->get(route('invite.show', [$this->invite, 'sam@example.com']))
            ->assertRedirect(route('login'));
    }

    public function test_an_existing_account_accepts_and_becomes_an_organiser(): void
    {
        $user = $this->existingAccount();

        $this->actingAs($user)
            ->post(route('manage.invite.accept', [$this->invite, 'sam@example.com']))
            ->assertRedirect(route('comps.view', $this->comp));

        $this->assertModelMissing($this->invite);
        $this->assertDatabaseHas('user_competition_accesses', ['user' => $user->id, 'competition' => $this->comp->id, 'access_to' => 'admin']);
    }

    public function test_an_existing_account_declines_back_to_home(): void
    {
        $user = $this->existingAccount();

        $this->actingAs($user)
            ->post(route('manage.invite.decline', [$this->invite, 'sam@example.com']))
            ->assertRedirect(route('manage.home'))
            ->assertSessionHas('success', 'Invite declined');

        $this->assertModelMissing($this->invite);
    }

    public function test_another_account_cant_accept_or_decline(): void
    {
        $this->existingAccount();
        $other = User::factory()->create();

        $this->actingAs($other)
            ->post(route('manage.invite.accept', [$this->invite, 'sam@example.com']))
            ->assertRedirect(route('manage.home'))
            ->assertSessionHas('alert-error', 'That invite is for a different account');
        $this->actingAs($other)
            ->post(route('manage.invite.decline', [$this->invite, 'sam@example.com']))
            ->assertRedirect(route('manage.home'))
            ->assertSessionHas('alert-error', 'That invite is for a different account');

        $this->assertModelExists($this->invite);
    }

    public function test_accepting_needs_signing_in(): void
    {
        $this->existingAccount();

        $this->post(route('manage.invite.accept', [$this->invite, 'sam@example.com']))
            ->assertRedirect(route('login'));

        $this->assertModelExists($this->invite);
    }

    public function test_inviting_an_official_only_account_makes_it_a_full_one(): void
    {
        $official = User::factory()->create(['email' => 'sam@example.com', 'judge_only' => true]);

        \Illuminate\Support\Facades\Mail::fake();
        \App\Http\Controllers\AccountInviteController::invite('sam@example.com', $this->comp, ['access' => 'admin']);

        $this->assertFalse($official->fresh()->isJudgeOnly());
    }

    public function test_inviting_an_unclaimed_official_only_account_leaves_it_to_be_claimed(): void
    {
        $official = User::factory()->unverified()->create(['email' => 'sam@example.com', 'judge_only' => true]);

        \Illuminate\Support\Facades\Mail::fake();
        \App\Http\Controllers\AccountInviteController::invite('sam@example.com', $this->comp, ['access' => 'admin']);

        $this->assertTrue($official->fresh()->isJudgeOnly());
    }

    public function test_an_older_invite_to_an_official_only_account_makes_it_a_full_one(): void
    {
        $user = $this->existingAccount();
        $user->forceFill(['judge_only' => true])->save();

        $this->get(route('invite.show', [$this->invite, 'sam@example.com']))
            ->assertRedirect(route('login'));

        $this->assertFalse($user->fresh()->isJudgeOnly());
    }

    public function test_an_unclaimed_official_only_account_claims_itself_from_the_invite(): void
    {
        $this->invite->email = 'sam@example.com';
        $this->invite->save();
        $official = User::factory()->unverified()->create(['email' => 'sam@example.com', 'name' => 'Sam', 'judge_only' => true]);

        $this->get(route('invite.show', [$this->invite, 'sam@example.com', 'token' => $this->token]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Manage/Auth/InviteNewAccount')
                ->where('accountName', 'Sam'));

        $this->post(route('manage.invite.accept-new-account', [$this->invite, 'sam@example.com', 'token' => $this->token]), [
            'name' => 'Sam Jones',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ]);

        $official->refresh();
        $this->assertSame(1, User::where('email', 'sam@example.com')->count());
        $this->assertFalse($official->isJudgeOnly());
        $this->assertTrue($official->hasVerifiedEmail());
        $this->assertSame('Sam Jones', $official->name);
        $this->assertAuthenticatedAs($official);
        $this->assertModelMissing($this->invite);
        $this->assertDatabaseHas('user_competition_accesses', ['user' => $official->id, 'competition' => $this->comp->id, 'access_to' => 'admin']);
    }

    public function test_a_claimed_account_cant_be_taken_over_with_the_new_account_form(): void
    {
        $user = $this->existingAccount();
        $password = $user->password;

        $this->post(route('manage.invite.accept-new-account', [$this->invite, 'sam@example.com']), [
            'name' => 'Someone',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertRedirect(route('invite.show', [$this->invite, 'sam@example.com']));

        $this->assertSame($password, $user->fresh()->password);
        $this->assertModelExists($this->invite);
    }

    private const NEW_ACCOUNT = ['name' => 'Sam Jones', 'password' => 'secret123', 'password_confirmation' => 'secret123'];

    private function unclaimedAccount(): User
    {
        $this->invite->email = 'sam@example.com';
        $this->invite->save();

        return User::factory()->unverified()->create(['email' => 'sam@example.com', 'judge_only' => true]);
    }

    private function assertCantSetUpAccount(array $link): void
    {
        $invalid = RouteHelpers::mainRoute('home', ['notice' => 'invite-invalid']);

        $this->get(route('invite.show', $link))->assertRedirect($invalid);
        $this->post(route('manage.invite.accept-new-account', $link), self::NEW_ACCOUNT)->assertRedirect($invalid);
        $this->post(route('manage.invite.decline-new-account', $link))->assertRedirect($invalid);

        $this->assertGuest();
        $this->assertModelExists($this->invite);
    }

    public function test_an_unclaimed_account_cant_be_claimed_without_the_emailed_secret(): void
    {
        $official = $this->unclaimedAccount();
        $password = $official->password;

        $this->assertCantSetUpAccount([$this->invite, 'sam@example.com']);
        $this->assertCantSetUpAccount([$this->invite, 'sam@example.com', 'token' => 'wrong']);
        $this->assertCantSetUpAccount([$this->invite, 'sam@example.com', 'token' => $this->invite->token]);

        $official->refresh();
        $this->assertSame($password, $official->password);
        $this->assertTrue($official->isUnclaimed());
    }

    public function test_a_new_account_needs_the_emailed_secret(): void
    {
        $this->assertCantSetUpAccount([$this->invite, 'new@example.com']);
        $this->assertDatabaseMissing('users', ['email' => 'new@example.com']);
    }

    public function test_an_invite_from_before_secrets_cant_claim_an_account(): void
    {
        $this->invite->token = null;
        $official = $this->unclaimedAccount();

        $this->assertCantSetUpAccount([$this->invite, 'sam@example.com']);
        $this->assertTrue($official->fresh()->isUnclaimed());
    }

    public function test_an_invite_from_before_secrets_makes_a_new_account_without_verifying_it(): void
    {
        $this->invite->token = null;
        $this->invite->save();

        $this->post(route('manage.invite.accept-new-account', [$this->invite, 'new@example.com']), self::NEW_ACCOUNT)
            ->assertRedirect(route('comps.view', $this->comp));

        $this->assertFalse(User::where('email', 'new@example.com')->firstOrFail()->hasVerifiedEmail());
    }

    public function test_the_emailed_link_opens_the_invite(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        \App\Http\Controllers\AccountInviteController::invite('other@example.com', $this->comp, ['access' => 'admin']);

        $link = null;
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\AccountInviteMail::class, function ($mail) use (&$link) {
            $link = $mail->content()->with['url'];

            return true;
        });

        parse_str(parse_url($link, PHP_URL_QUERY), $query);
        $this->assertNotSame($query['token'], AccountInvite::where('email', 'other@example.com')->value('token'));
        $this->get($link)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Manage/Auth/InviteNewAccount')
                ->where('token', $query['token']));
    }
}
