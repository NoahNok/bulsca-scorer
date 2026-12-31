<?php

namespace Tests\Feature;

use App\Mail\OnlineEntryReceivedMail;
use App\Models\Competition;
use App\Models\CompetitionSpeedEvent;
use App\Models\CompetitionTeam;
use App\Models\EntryForm;
use App\Models\OnlineEntry;
use App\Models\OnlineEntryRevision;
use App\Models\SpeedEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Entering a competition online: starting, filling in, sending, changing and withdrawing an Online entry.
 */
class OnlineEntryTest extends TestCase
{
    use RefreshDatabase;

    private User $entrant;

    private Competition $comp;

    private EntryForm $form;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-06-01 12:00:00');
        Mail::fake();

        // a Basic account is all it takes
        $this->entrant = User::factory()->create(['judge_only' => true]);
        $this->comp = new Competition();
        $this->comp->forceFill([
            'name' => 'Entry Champs',
            'when' => '2026-07-01',
            'where' => 'Test Pool',
            'max_lanes' => 8,
            'anytimepin' => false,
            'seed_per_event' => true,
            'heats_per_event' => false,
            'use_seeds' => true,
            'show_competition' => false,
        ])->save();

        $this->form = new EntryForm();
        $this->form->forceFill([
            'competition' => $this->comp->id,
            'enabled' => true,
            'closes_at' => '2026-06-20 17:00:00',
            'enters' => 'club',
            'ask_competitors' => true,
            'ask_leagues' => false,
            'ask_seeds' => false,
        ])->save();
    }

    private function start(array $data = [], ?User $user = null)
    {
        return $this->actingAs($user ?? $this->entrant)->post(route('manage.my_entries.store', $this->comp), $data);
    }

    private function entry(): OnlineEntry
    {
        $this->start()->assertSessionHasNoErrors();

        return OnlineEntry::sole();
    }

    private function item(string $kind, string $name, array $children = [], array $more = []): array
    {
        return ['id' => str_pad("$kind-" . md5($name), 12, '0'), 'kind' => $kind, 'name' => $name, 'children' => $children, ...$more];
    }

    private function club(string $team = 'A'): array
    {
        return [$this->item('club', 'Bath', [$this->item('team', $team, [$this->item('competitor', 'Sam')])])];
    }

    private function send(OnlineEntry $entry, array $items, bool $confirmed = true)
    {
        return $this->actingAs($this->entrant)->post(route('manage.my_entries.send', $entry), ['items' => $items, 'confirmed' => $confirmed]);
    }

    private function setForm(array $values): void
    {
        $this->form->forceFill($values)->save();
    }

    public function test_the_public_page_leads_through_signing_in_to_the_form(): void
    {
        $start = route('manage.my_entries.start', $this->comp);

        $this->get(route('landing.competition.enter', $this->comp->getSlug()))->assertSee($start);
        $this->get($start)->assertRedirect();
        $this->assertSame($start, session('url.intended'));

        $this->actingAs($this->entrant)->get($start)
            ->assertInertia(fn (Assert $page) => $page->component('Manage/Entering/Start')->where('needsCode', false)->where('status', 'open'));

        $entry = $this->entry();
        $this->assertSame('draft', $entry->status);
        $this->assertSame(['club', 'team'], [$entry->draft[0]['kind'], $entry->draft[0]['children'][0]['kind']]);

        // back again, they go to the one they have
        $this->get($start)->assertRedirect(route('manage.my_entries.show', $entry));
        $this->start()->assertRedirect(route('manage.my_entries.show', $entry));
        $this->assertSame(1, OnlineEntry::count());
    }

    public function test_a_new_visitor_signs_up_and_sends_an_entry(): void
    {
        Notification::fake();
        $start = route('manage.my_entries.start', $this->comp);
        $password = 'correct-horse-battery-staple';

        $this->get(route('landing.competition.enter', $this->comp->getSlug()))->assertSee($start);
        $this->get($start)->assertRedirect(route('login'));
        $this->post($this->appUrl('/register'), ['name' => 'New Person', 'email' => 'new@example.com', 'password' => $password, 'password_confirmation' => $password])
            ->assertRedirect(route('confirm-email'));

        $user = User::where('email', 'new@example.com')->sole();
        $this->post($this->appUrl('/confirm-email'), ['pin' => $user->createOneTimePassword()->password])->assertRedirect($start);
        $this->post(route('manage.my_entries.store', $this->comp))->assertSessionHasNoErrors();
        $this->post(route('manage.my_entries.send', OnlineEntry::sole()), ['items' => $this->club(), 'confirmed' => true])->assertSessionHasNoErrors();

        $this->assertSame('sent', OnlineEntry::sole()->status);
        $this->assertTrue($user->refresh()->isJudgeOnly());
    }

    public function test_the_entry_code_is_needed_to_start(): void
    {
        $this->setForm(['code' => 'BULSCA123']);

        $this->start()->assertSessionHasErrors('code');
        $this->start(['code' => ['BULSCA123']])->assertSessionHasErrors('code');
        $this->start(['code' => 'nope1'])->assertSessionHasErrors('code');
        $this->assertSame(0, OnlineEntry::count());

        $this->start(['code' => ' bulsca123 '])->assertSessionHasNoErrors();
        $this->assertSame(1, OnlineEntry::count());

        // a new code doesn't lock out anyone who's started
        $this->setForm(['code' => 'CHANGED1']);
        $this->send(OnlineEntry::sole(), $this->club())->assertSessionHasNoErrors();
    }

    public function test_wrong_codes_are_limited_for_an_account(): void
    {
        $this->setForm(['code' => 'BULSCA123']);

        foreach (range(1, 5) as $_) {
            $this->start(['code' => 'WRONG1']);
        }

        // even the right one now, but only for them
        $this->start(['code' => 'BULSCA123'])->assertSessionHasErrors('code');
        $this->start(['code' => 'BULSCA123'], User::factory()->create())->assertSessionHasNoErrors();

        $this->travel(11)->minutes();
        $this->start(['code' => 'BULSCA123'])->assertSessionHasNoErrors();
    }

    public function test_it_can_only_be_started_while_the_form_is_open(): void
    {
        $this->setForm(['opens_at' => '2026-06-02 09:00:00']);
        $this->start()->assertSessionHasErrors('code');
        $this->setForm(['opens_at' => null, 'closes_at' => '2026-05-31 09:00:00']);
        $this->start()->assertSessionHasErrors('code');
        $this->setForm(['enabled' => false]);
        $this->start()->assertNotFound();

        $this->assertSame(0, OnlineEntry::count());
    }

    public function test_only_its_accounts_can_reach_it(): void
    {
        $entry = $this->entry();
        $this->actingAs(User::factory()->create());

        $this->get(route('manage.my_entries.show', $entry))->assertNotFound();
        $this->put(route('manage.my_entries.update', $entry), ['items' => []])->assertNotFound();
        $this->post(route('manage.my_entries.send', $entry), ['confirmed' => 1])->assertNotFound();
        $this->post(route('manage.my_entries.withdraw', $entry))->assertNotFound();
        $this->post(route('manage.my_entries.revert', $entry))->assertNotFound();
        $this->delete(route('manage.my_entries.destroy', $entry))->assertNotFound();
        $this->get(route('manage.my_entries.index'))->assertInertia(fn (Assert $page) => $page->has('entries', 0));
    }

    public function test_a_draft_saves_half_filled_in(): void
    {
        $entry = $this->entry();

        $this->putJson(route('manage.my_entries.update', $entry), ['items' => [$this->item('club', '  Bath  Uni ', [$this->item('team', '')])]])
            ->assertOk();

        $entry->refresh();
        $this->assertSame('Bath Uni', $entry->draft[0]['name']);
        $this->assertSame('', $entry->draft[0]['children'][0]['name']);
        $this->assertSame('draft', $entry->status);
        $this->assertSame(0, OnlineEntryRevision::count());
    }

    public function test_only_what_the_form_asks_for_is_kept(): void
    {
        $this->setForm(['ask_competitors' => false]);
        $league = $this->comp->getLeagues()->create(['name' => 'Open']);
        $entry = $this->entry();
        $team = $this->item('team', 'A', [$this->item('competitor', 'Sam')], ['leagues' => [$league->id], 'seeds' => [1 => '01:00.00'], 'paid' => true]);

        $this->putJson(route('manage.my_entries.update', $entry), ['items' => [
            $this->item('club', 'Bath', [$team, $team, 'junk', ['name' => 'No id']]),
            $this->item('club', 'Second club'),
        ]])->assertOk();

        $draft = $entry->refresh()->draft;
        $this->assertCount(1, $draft);
        $this->assertCount(1, $draft[0]['children']);
        $this->assertSame(['id', 'kind', 'name', 'leagues', 'seeds', 'children'], array_keys($draft[0]['children'][0]));
        $this->assertSame([[], [], []], array_values(array_slice($draft[0]['children'][0], 3)));

        $this->putJson(route('manage.my_entries.update', $entry), ['items' => 'junk'])->assertOk();
    }

    public function test_an_entry_has_a_size_limit(): void
    {
        $entry = $this->entry();
        $teams = array_map(fn ($i) => ['id' => "team-id-$i", 'name' => "Team $i"], range(1, 501));

        $this->putJson(route('manage.my_entries.update', $entry), ['items' => [$this->item('club', 'Bath', $teams)]])->assertJsonValidationErrorFor('items');
    }

    public function test_sending_keeps_a_fixed_copy_and_adds_nothing_to_the_competition(): void
    {
        $entry = $this->entry();
        $this->send($entry, $this->club())->assertSessionHasNoErrors();

        $entry->refresh();
        $this->assertSame('sent', $entry->status);
        $this->assertSame('Bath', $entry->latestRevision->content[0]['name']);
        $this->assertFalse($entry->hasUnsentChanges());
        $this->assertSame(0, CompetitionTeam::count());
        Mail::assertQueued(OnlineEntryReceivedMail::class, fn ($mail) => $mail->hasTo($this->entrant->email));

        $activity = \App\Models\Activity\Activity::where('activity', 'ONLINE_ENTRY_SENT')->sole();
        $this->assertStringNotContainsString('Sam', json_encode($activity->toArray()));

        // the same again, from a double click
        $this->send($entry, $this->club());
        $this->assertSame(1, OnlineEntryRevision::count());
        Mail::assertQueuedCount(1);
    }

    public function test_the_email_names_nobody_in_the_entry(): void
    {
        $entry = $this->entry();
        $this->send($entry, $this->club());

        $html = (new OnlineEntryReceivedMail($entry->refresh()))->render();
        $this->assertStringContainsString('Entry Champs', $html);
        $this->assertStringNotContainsString('Sam', $html);
        $this->assertStringNotContainsString('Bath', $html);
    }

    public function test_sending_says_what_is_missing(): void
    {
        $this->setForm(['ask_leagues' => true]);
        $this->comp->getLeagues()->create(['name' => 'Open']);
        $entry = $this->entry();
        $a = $this->item('team', 'A');
        $b = ['id' => 'team-second', 'name' => 'a'];

        $this->send($entry, $this->club(), false)->assertSessionHasErrors('confirmed');
        $this->send($entry, [$this->item('club', '', [$a, $b])])
            ->assertSessionHasErrors([$this->item('club', '')['id'] . '.name', "{$a['id']}.leagues", 'team-second.name']);
        $this->send($entry, [$this->item('club', 'Bath')])->assertSessionHasErrors($this->item('club', 'Bath')['id'] . '.children');

        $this->assertSame('draft', $entry->refresh()->status);
        $this->assertSame(0, OnlineEntryRevision::count());
    }

    public function test_seed_times_are_asked_of_whoever_each_event_scores(): void
    {
        $this->setForm(['ask_seeds' => true]);
        [$relay, $swim] = array_map(function ($kind) {
            $event = new SpeedEvent();
            $event->forceFill(['name' => ucfirst($kind) . ' swim'])->save();
            $speed = new CompetitionSpeedEvent();
            $speed->forceFill(['competition' => $this->comp->id, 'event' => $event->id, 'scorable_entity' => $kind, 'record' => 0])->save();

            return $speed;
        }, ['team', 'competitor']);

        $entry = $this->entry();
        $seeds = [$relay->id => '01:23.45', $swim->id => '00:59.99'];
        $items = fn ($seeds) => [$this->item('club', 'Bath', [$this->item('team', 'A', [$this->item('competitor', 'Sam', [], ['seeds' => $seeds])], ['seeds' => $seeds])])];

        $this->send($entry, $items($seeds))->assertSessionHasNoErrors();
        $team = $entry->refresh()->draft[0]['children'][0];
        $this->assertSame([$relay->id => '01:23.45'], $team['seeds']);
        $this->assertSame([$swim->id => '00:59.99'], $team['children'][0]['seeds']);

        $this->send($entry, $items([$swim->id => 'fast']))
            ->assertSessionHasErrors($this->item('competitor', 'Sam')['id'] . ".seeds.{$swim->id}");
    }

    public function test_a_change_waits_until_it_is_sent_again(): void
    {
        $entry = $this->entry();
        $this->send($entry, $this->club());
        $this->putJson(route('manage.my_entries.update', $entry), ['items' => $this->club('B')])->assertOk();

        $entry->refresh();
        $this->assertSame('sent', $entry->status);
        $this->assertTrue($entry->hasUnsentChanges());
        $this->assertSame('A', $entry->latestRevision->content[0]['children'][0]['name']);
        $this->get(route('manage.my_entries.index'))->assertInertia(fn (Assert $page) => $page->where('entries.0.unsentChanges', true));

        $this->post(route('manage.my_entries.revert', $entry));
        $this->assertFalse(OnlineEntry::sole()->hasUnsentChanges());

        $this->send($entry, $this->club('B'))->assertSessionHasNoErrors();
        $this->assertSame(2, OnlineEntryRevision::count());
    }

    public function test_after_closing_only_one_sent_back_can_change(): void
    {
        $entry = $this->entry();
        $this->send($entry, $this->club());
        Carbon::setTestNow('2026-06-21 12:00:00');

        $this->putJson(route('manage.my_entries.update', $entry), ['items' => []])->assertForbidden();
        $this->send($entry, $this->club('B'))->assertForbidden();
        $this->post(route('manage.my_entries.withdraw', $entry))->assertForbidden();
        $this->get(route('manage.my_entries.show', $entry))
            ->assertInertia(fn (Assert $page) => $page->component('Manage/Entering/Edit')->where('entry.canEdit', false)->where('items.0.name', 'Bath'));

        $entry->refresh()->forceFill(['status' => 'sent_back', 'note' => 'Name the B team'])->save();
        $this->get(route('manage.my_entries.show', $entry))->assertInertia(fn (Assert $page) => $page->where('entry.note', 'Name the B team'));
        $this->send($entry, $this->club('B'))->assertSessionHasNoErrors();
        $this->assertSame('sent', $entry->refresh()->status);
        $this->assertNull($entry->note);
    }

    public function test_a_page_cant_save_over_what_another_one_saved(): void
    {
        $entry = $this->entry();
        $version = $entry->draftVersion();
        $save = function (string $editor, string $team) use ($entry, &$version) {
            return $this->putJson(route('manage.my_entries.update', $entry), ['items' => $this->club($team), 'version' => $version, 'editor' => $editor]);
        };

        // both opened the same draft. One goes on saving, though its version is now an old one
        $save('one', 'A')->assertOk();
        $save('one', 'B')->assertOk();
        $save('two', 'C')->assertConflict();
        $this->post(route('manage.my_entries.send', $entry), ['items' => $this->club('C'), 'confirmed' => 1, 'version' => $version, 'editor' => 'two'])
            ->assertSessionHasErrors('changed');
        $this->assertSame('B', $entry->refresh()->draft[0]['children'][0]['name']);

        // once it's reloaded it can
        $version = $entry->draftVersion();
        $save('two', 'C')->assertOk();
        $save('one', 'D')->assertConflict();
    }

    public function test_public_pages_have_an_enter_button_while_entries_are_open(): void
    {
        $url = route('landing.competition.enter', $this->comp->getSlug());
        $info = fn () => $this->get(route('landing.competition', $this->comp->getSlug()))->assertOk();

        $info()->assertDontSee($url); // private
        $this->comp->forceFill(['show_competition' => true])->save();
        $info()->assertSee($url);
        $this->form->update(['show_enter' => false]);
        $info()->assertDontSee($url);
        $this->get($url)->assertOk();
        $this->form->update(['show_enter' => true, 'closes_at' => '2026-05-20 17:00:00']);
        $info()->assertDontSee($url);
        $this->form->update(['closes_at' => '2026-06-20 17:00:00', 'enabled' => false]);
        $info()->assertDontSee($url);
    }

    public function test_each_entry_has_a_reference_to_pay_with(): void
    {
        $this->form->update(['team_price' => 2500, 'how_to_pay' => 'Bank transfer']);
        $entry = $this->entry();
        $this->assertMatchesRegularExpression('/^[A-HJKMNP-Z2-9]{5}$/', $entry->reference);
        $this->get(route('manage.my_entries.show', $entry))->assertInertia(fn (Assert $page) => $page->where('entry.reference', $entry->reference));

        $this->post(route('manage.my_entries.send', $entry), ['items' => $this->club(), 'confirmed' => 1, 'total' => 2500])->assertSessionHasNoErrors();
        $this->assertStringContainsString($entry->reference, (new OnlineEntryReceivedMail($entry->refresh()))->render());
    }

    public function test_a_declined_entry_cannot_be_changed(): void
    {
        $entry = $this->entry();
        $entry->forceFill(['status' => 'declined'])->save();

        $this->send($entry, $this->club())->assertForbidden();
    }

    public function test_a_sent_entry_is_withdrawn_and_a_draft_deleted(): void
    {
        $entry = $this->entry();
        $this->post(route('manage.my_entries.withdraw', $entry))->assertForbidden();
        $this->send($entry, $this->club());
        $this->delete(route('manage.my_entries.destroy', $entry))->assertForbidden();

        $this->post(route('manage.my_entries.withdraw', $entry))->assertSessionHasNoErrors();
        $this->assertSame('withdrawn', $entry->refresh()->status);

        // changed their mind: the same thing can be sent again
        $this->send($entry, $this->club());
        $this->assertSame('sent', $entry->refresh()->status);

        $entry->forceFill(['status' => 'draft'])->save();
        $this->delete(route('manage.my_entries.destroy', $entry))->assertRedirect(route('manage.my_entries.index'));
        $this->assertSame(0, OnlineEntry::count());
    }

    public function test_individuals_enter_without_a_team(): void
    {
        $this->setForm(['enters' => 'individual', 'ask_competitors' => false, 'ask_leagues' => true]);
        $league = $this->comp->getLeagues()->create(['name' => 'Open']);
        $entry = $this->entry();
        $this->assertSame('competitor', $entry->draft[0]['kind']);

        $this->send($entry, [])->assertSessionHasErrors('items');
        $this->send($entry, [$this->item('competitor', 'Sam')])->assertSessionHasErrors();
        $this->send($entry, [$this->item('competitor', 'Sam', [], ['leagues' => [(string) $league->id, 999]])])->assertSessionHasNoErrors();
        $this->assertSame([$league->id], $entry->refresh()->draft[0]['leagues']);
    }

    public function test_an_organiser_can_preview_the_form_without_starting_an_entry(): void
    {
        $organiser = User::factory()->create();
        $this->comp->addAccount($organiser, ['owner']);

        $this->actingAs($organiser)->get(route('manage.competitions.entry_form.preview', $this->comp))
            ->assertInertia(fn (Assert $page) => $page->component('Manage/Entering/Edit')->where('preview', true)->has('items', 1));
        $this->assertSame(0, OnlineEntry::count());

        $this->actingAs(User::factory()->create())->get(route('manage.competitions.entry_form.preview', $this->comp))->assertForbidden();
    }

    public function test_who_enters_is_fixed_once_someone_has_started(): void
    {
        $organiser = User::factory()->create();
        $this->comp->addAccount($organiser, ['owner']);
        $this->entry();
        $save = fn ($enters) => $this->actingAs($organiser)->post(route('manage.competitions.entry_form.update', $this->comp), [
            'enabled' => 1, 'closes_at' => '2026-06-20T18:00', 'enters' => $enters, 'contact_email' => 'ask@example.com', 'needs_code' => 0, 'ask_competitors' => 1, 'ask_leagues' => 0,
        ]);

        $save('team')->assertSessionHasErrors('enters');
        $save('club')->assertSessionHasNoErrors();
    }

    public function test_competitors_names_are_removed_from_a_past_entry(): void
    {
        $entry = $this->entry();
        $this->send($entry, $this->club())->assertSessionHasNoErrors();
        $this->send($entry, $this->club('B'))->assertSessionHasNoErrors();
        $remove = fn (?User $user = null) => $this->actingAs($user ?? $this->entrant)->post(route('manage.my_entries.remove_names', $entry));

        // not until the day after
        Carbon::setTestNow('2026-07-01 12:00:00');
        $remove()->assertForbidden();
        Carbon::setTestNow('2026-07-02 12:00:00');
        $remove(User::factory()->create())->assertNotFound();
        // nor while the form's still open, as it could yet be changed or accepted
        $this->setForm(['closes_at' => '2026-07-10 17:00:00']);
        $remove()->assertForbidden();
        $this->setForm(['closes_at' => '2026-06-20 17:00:00']);
        $this->actingAs($this->entrant)->get(route('manage.my_entries.show', $entry))
            ->assertInertia(fn (Assert $page) => $page->where('entry.canRemoveNames', true));
        $remove()->assertSessionHasNoErrors();

        // from every version, keeping the club and teams
        $entry->refresh();
        $this->assertSame(2, OnlineEntryRevision::count());
        foreach ([$entry->draft, ...OnlineEntryRevision::pluck('content')] as $content) {
            $this->assertStringNotContainsString('Sam', json_encode($content));
            $this->assertSame('Bath', $content[0]['name']);
            $this->assertSame('Name removed', $content[0]['children'][0]['children'][0]['name']);
        }

        // so there's nothing left to change or accept
        $this->assertFalse($entry->canEdit());
        $this->assertFalse($entry->needsReview());
        $this->assertSame(0, $this->comp->onlineEntries()->needsReview()->count());

        $organiser = User::factory()->create();
        $this->comp->addAccount($organiser, ['teams']);
        $this->actingAs($organiser)->post(route('manage.competitions.online_entries.accept', [$this->comp, $entry]), [
            'revision' => $entry->latestRevision->id, 'status' => 'sent',
        ])->assertSessionHasErrors('revision');
        $this->post(route('manage.competitions.online_entries.accept_all', $this->comp));
        $this->assertSame(0, CompetitionTeam::count());
        // still listed for the Organiser
        $this->get(route('manage.competitions.online_entries', $this->comp))
            ->assertInertia(fn (Assert $page) => $page->has('entries', 1)->where('entries.0.namesRemoved', true)->where('entries.0.needsReview', false));
        $this->get(route('manage.competitions.online_entries.show', [$this->comp, $entry]))
            ->assertInertia(fn (Assert $page) => $page->where('entry.namesRemoved', true));
    }
}
