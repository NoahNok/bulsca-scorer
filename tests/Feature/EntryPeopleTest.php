<?php

namespace Tests\Feature;

use App\Mail\OnlineEntryInviteMail;
use App\Mail\OnlineEntryReceivedMail;
use App\Models\Competition;
use App\Models\EntryForm;
use App\Models\OnlineEntry;
use App\Models\OnlineEntryInvite;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Sharing an Online entry: inviting helpers, what they can do, removing them and handing it over.
 */
class EntryPeopleTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $helper;

    private Competition $comp;

    private OnlineEntry $entry;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-01 12:00:00');
        Mail::fake();

        $this->owner = User::factory()->create(['judge_only' => true, 'name' => 'Olive Owner']);
        $this->helper = User::factory()->create(['judge_only' => true, 'email' => 'helper@example.com']);
        $this->comp = new Competition();
        $this->comp->forceFill([
            'name' => 'Entry Champs', 'when' => '2026-07-01', 'where' => 'Test Pool', 'max_lanes' => 8, 'anytimepin' => false,
            'seed_per_event' => true, 'heats_per_event' => false, 'use_seeds' => false, 'show_competition' => false,
        ])->save();
        (new EntryForm())->forceFill(['competition' => $this->comp->id, 'enabled' => true, 'closes_at' => '2026-06-20 17:00:00', 'enters' => 'team'])->save();
        $this->entry = $this->entryFor($this->owner);
    }

    private function entryFor(User $user): OnlineEntry
    {
        $entry = OnlineEntry::create(['competition' => $this->comp->id, 'draft' => []]);
        $entry->accounts()->attach($user, ['competition' => $this->comp->id, 'role' => 'owner']);

        return $entry;
    }

    private function url(string $route, ...$more): string
    {
        return route("manage.my_entries.$route", [$this->entry, ...$more]);
    }

    private function invite(string $email = 'helper@example.com', ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)->post($this->url('people.invite'), ['email' => $email]);
    }

    /** The link in the last invite's email */
    private function link(string $route = 'show'): string
    {
        $url = Mail::sent(OnlineEntryInviteMail::class)->last()->content()->with['url'];
        parse_str(parse_url($url, PHP_URL_QUERY), $query);

        return route("manage.my_entries.invites.$route", [OnlineEntryInvite::latest('id')->first(), 'token' => $query['token']]);
    }

    private function share(): void
    {
        $this->entry->accounts()->attach($this->helper, ['competition' => $this->comp->id, 'role' => 'helper']);
    }

    private function send()
    {
        return $this->post($this->url('send'), ['confirmed' => 1, 'items' => [[
            'id' => 'team-0001', 'kind' => 'team', 'name' => 'A', 'leagues' => [], 'seeds' => [],
            'children' => [['id' => 'competitor-0001', 'kind' => 'competitor', 'name' => 'Samantha Secret', 'leagues' => [], 'seeds' => [], 'children' => []]],
        ]]]);
    }

    public function test_someone_accepts_an_invite(): void
    {
        $this->invite('Helper@Example.com')->assertSessionHasNoErrors();
        Mail::assertSent(OnlineEntryInviteMail::class, fn ($mail) => $mail->hasTo('helper@example.com') && str_contains($mail->render(), 'Olive Owner'));
        $this->actingAs($this->helper)->get($this->url('show'))->assertNotFound();

        // signed out, it leads through signing in and back
        $link = $this->link();
        auth()->logout();
        $this->get($link)->assertRedirect(route('login'));

        $this->actingAs($this->helper)->get($link)->assertInertia(fn (Assert $page) => $page
            ->component('Manage/Auth/EntryInvite')->where('invite.from', 'Olive Owner')->where('competition', 'Entry Champs')->where('own', null));
        $this->post($this->link('accept'))->assertRedirect($this->url('show'));

        $this->assertSame(0, OnlineEntryInvite::count());
        $this->get($this->url('show'))->assertInertia(fn (Assert $page) => $page
            ->has('people.accounts', 2)->where('people.manages', false)->where('people.canInvite', false)->where('entry.isOwner', false));
        $this->get(route('manage.my_entries.index'))->assertInertia(fn (Assert $page) => $page->where('entries.0.helping', 'Olive Owner'));
        $this->get($link)->assertRedirect(route('manage.my_entries.index'));
    }

    public function test_only_the_right_account_with_the_link_can_answer(): void
    {
        $this->invite();
        [$link, $accept] = [$this->link(), $this->link('accept')];
        $home = route('manage.my_entries.index');

        // whoever sent it can see its id, but not its secret
        $this->actingAs($this->helper)->post(route('manage.my_entries.invites.accept', OnlineEntryInvite::sole()))->assertRedirect($home);
        $this->actingAs(User::factory()->create())->post($accept)->assertRedirect($home);
        $this->assertSame(1, $this->entry->accounts()->count());

        // sending it again stops the first one working
        $this->invite();
        $this->assertSame(1, OnlineEntryInvite::count());
        $this->actingAs($this->helper)->post($accept)->assertRedirect($home);
        $this->assertSame(1, $this->entry->accounts()->count());

        $this->post($this->link('decline'))->assertRedirect($home);
        $this->assertSame(0, OnlineEntryInvite::count());
        $this->get($link)->assertRedirect($home);
    }

    public function test_someone_already_on_an_entry_for_it_cant_join(): void
    {
        $this->entryFor($this->helper);
        $this->invite()->assertSessionHasNoErrors(); // whoever invites them isn't told

        $this->actingAs($this->helper)->get($this->link())->assertInertia(fn (Assert $page) => $page->where('own.draft', true)->where('own.helping', false));
        $this->post($this->link('accept'))->assertSessionHasErrors('invite');
        $this->assertSame(1, $this->entry->accounts()->count());
    }

    public function test_a_helper_can_do_all_but_manage_people(): void
    {
        $this->share();
        $this->actingAs($this->helper);

        $this->putJson($this->url('update'), ['items' => []])->assertOk();
        $this->delete($this->url('destroy'))->assertForbidden();
        $this->invite('another@example.com', $this->helper)->assertForbidden();
        $this->delete($this->url('people.remove', $this->owner))->assertForbidden();
        $this->post($this->url('people.hand_over', $this->helper))->assertForbidden();

        $this->send()->assertSessionHasNoErrors();
        // everyone on it is told
        Mail::assertQueued(OnlineEntryReceivedMail::class, 2);
        $this->get($this->url('show'))->assertInertia(fn (Assert $page) => $page->where('entry.sentBy', $this->helper->name));
        $this->post($this->url('withdraw'))->assertSessionHasNoErrors();

        Carbon::setTestNow('2026-07-05 12:00:00');
        $this->post($this->url('remove_names'))->assertForbidden();
        $this->actingAs($this->owner)->post($this->url('remove_names'))->assertSessionHasNoErrors();
    }

    public function test_removing_leaving_and_handing_over(): void
    {
        $this->share();
        $this->actingAs($this->owner)->delete($this->url('people.remove', $this->owner))->assertForbidden();
        $this->delete($this->url('people.remove', $this->helper))->assertSessionHasNoErrors();
        $this->actingAs($this->helper)->get($this->url('show'))->assertNotFound();

        $this->share();
        $this->delete($this->url('people.remove', $this->helper))->assertRedirect(route('manage.my_entries.index'));
        $this->assertSame(1, $this->entry->accounts()->count());

        // to someone who isn't on it
        $this->actingAs($this->owner)->post($this->url('people.hand_over', $this->helper))->assertNotFound();
        $this->assertTrue($this->entry->isOwnedBy($this->owner));

        $this->share();
        $this->post($this->url('people.hand_over', $this->helper))->assertSessionHasNoErrors();
        $this->assertTrue($this->entry->isOwnedBy($this->helper));
        $this->assertFalse($this->entry->isOwnedBy($this->owner));
        $this->delete($this->url('people.remove', $this->owner))->assertRedirect(route('manage.my_entries.index'));
    }

    public function test_bad_invites_are_refused(): void
    {
        $this->invite('nope')->assertSessionHasErrors('email');
        $this->invite($this->owner->email)->assertSessionHasErrors('email');
        $this->invite('x@example.com', $this->helper)->assertNotFound();

        for ($i = 1; $i < OnlineEntry::MOST_PEOPLE; $i++) {
            $this->entry->invites()->make(['email' => "$i@example.com"])->forceFill(['token' => 'x'])->save();
        }
        $this->invite()->assertSessionHasErrors('email');
        $this->invite('1@example.com')->assertSessionHasNoErrors();

        $this->delete($this->url('people.cancel_invite', OnlineEntryInvite::firstWhere('email', '1@example.com')))->assertSessionHasNoErrors();
        $this->invite()->assertSessionHasNoErrors();
    }

    public function test_invites_end_with_the_competition(): void
    {
        $this->invite();
        $this->artisan('retention:prune')->assertSuccessful();
        $this->assertSame(1, OnlineEntryInvite::count());

        Carbon::setTestNow('2026-07-02 12:00:00');
        $this->actingAs($this->helper)->post($this->link('accept'))->assertRedirect(route('manage.my_entries.index'));
        $this->assertSame(1, $this->entry->accounts()->count());
        $this->invite('late@example.com')->assertForbidden();
        $this->artisan('retention:prune')->assertSuccessful();
        $this->assertSame(0, OnlineEntryInvite::count());
    }
}
