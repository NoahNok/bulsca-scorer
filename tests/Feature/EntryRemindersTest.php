<?php

namespace Tests\Feature;

use App\Jobs\SendOnlineEntryReminder;
use App\Mail\EntriesClosedMail;
use App\Mail\EntriesWaitingMail;
use App\Mail\OnlineEntryDecisionMail;
use App\Mail\OnlineEntryReceivedMail;
use App\Mail\OnlineEntryReminderMail;
use App\Models\Competition;
use App\Models\EntryForm;
use App\Models\OnlineEntry;
use App\Models\OnlineEntryReminder;
use App\Models\Organisation\Organisation;
use App\Models\User;
use App\Services\OnlineEntries\EntryReminders;
use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Reminder emails about Online entries: when each goes out, that it goes once, and turning them off.
 *
 * Entries close on Saturday 20 June 2026 at 18:00 UK time (17:00 UTC).
 */
class EntryRemindersTest extends TestCase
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

        $this->entrant = User::factory()->create(['judge_only' => true]);
        $this->comp = new Competition();
        $this->comp->forceFill([
            'name' => 'Entry Champs', 'when' => '2026-07-01', 'where' => 'Test Pool', 'max_lanes' => 8, 'anytimepin' => false,
            'seed_per_event' => true, 'heats_per_event' => false, 'use_seeds' => false, 'show_competition' => false,
        ])->save();
        $this->form = new EntryForm();
        $this->form->forceFill(['competition' => $this->comp->id, 'enabled' => true, 'closes_at' => '2026-06-20 17:00:00', 'enters' => 'team'])->save();
    }

    private function items(string $competitor = 'Samantha Secret'): array
    {
        return [[
            'id' => 'team-0001', 'kind' => 'team', 'name' => 'Hidden Team', 'leagues' => [], 'seeds' => [],
            'children' => [['id' => 'competitor-0001', 'kind' => 'competitor', 'name' => $competitor, 'leagues' => [], 'seeds' => [], 'children' => []]],
        ]];
    }

    private function draft(): OnlineEntry
    {
        $entry = OnlineEntry::create(['competition' => $this->comp->id, 'draft' => $this->items()]);
        $entry->accounts()->attach($this->entrant, ['competition' => $this->comp->id]);

        return $entry;
    }

    private function send(OnlineEntry $entry, ?array $items = null): void
    {
        $this->actingAs($this->entrant)
            ->post(route('manage.my_entries.send', $entry), ['items' => $items ?? $this->items(), 'confirmed' => 1])
            ->assertSessionHasNoErrors();
    }

    private function sendBack(OnlineEntry $entry): void
    {
        $organiser = User::factory()->create();
        $this->comp->addAccount($organiser, ['teams']);
        $entry->refresh();

        $this->actingAs($organiser)->post(route('manage.competitions.online_entries.send_back', [$this->comp, $entry]), [
            'revision' => $entry->latestRevision->id, 'status' => $entry->status, 'note' => 'Private note',
        ])->assertSessionHasNoErrors();
    }

    /** Runs it at a UTC time, twice, and checks how many reminders have gone out so far */
    private function assertRemindersBy(string $time, int $count): void
    {
        Carbon::setTestNow($time);
        $this->artisan('entries:remind')->assertSuccessful();
        $this->artisan('entries:remind')->assertSuccessful();
        Mail::assertSent(OnlineEntryReminderMail::class, $count);
    }

    public function test_an_unsent_draft_is_reminded_a_week_and_a_day_before(): void
    {
        $this->draft();

        $this->assertRemindersBy('2026-06-13 16:00:00', 0);
        $this->assertRemindersBy('2026-06-13 17:00:00', 1);
        $this->assertRemindersBy('2026-06-15 12:00:00', 1);
        $this->assertRemindersBy('2026-06-19 17:00:00', 2);
        $this->assertRemindersBy('2026-06-20 16:00:00', 2);
        $this->assertRemindersBy('2026-06-21 12:00:00', 2);
        Mail::assertSent(OnlineEntryReminderMail::class, fn ($mail) => $mail->hasTo($this->entrant->email));
    }

    public function test_nothing_is_sent_at_night(): void
    {
        // closes at 21:30 UK time, so both fall in the evening
        $this->form->update(['closes_at' => '2026-06-20 20:30:00']);
        $this->draft();

        $this->assertRemindersBy('2026-06-13 21:00:00', 0);
        $this->assertRemindersBy('2026-06-14 07:59:00', 0);
        $this->assertRemindersBy('2026-06-14 08:00:00', 1);
    }

    public function test_a_reminder_from_before_they_started_is_skipped(): void
    {
        Carbon::setTestNow('2026-06-13 18:00:00');
        $this->draft();

        $this->assertRemindersBy('2026-06-13 18:30:00', 0);
        $this->assertRemindersBy('2026-06-19 17:00:00', 1);
    }

    public function test_moving_the_closing_time_plans_new_ones(): void
    {
        $this->draft();
        $this->assertRemindersBy('2026-06-19 17:00:00', 1);

        $this->form->update(['closes_at' => '2026-06-27 17:00:00']);
        $this->assertRemindersBy('2026-06-20 16:00:00', 1);
        $this->assertRemindersBy('2026-06-20 17:00:00', 2);
    }

    public function test_a_sent_entry_is_only_reminded_about_changes(): void
    {
        $entry = $this->draft();
        $this->send($entry);
        $this->assertRemindersBy('2026-06-13 17:00:00', 0);

        // changed after the week's was due, so only the day's
        Carbon::setTestNow('2026-06-13 17:30:00');
        $this->actingAs($this->entrant)->put(route('manage.my_entries.update', $entry), ['items' => $this->items('Alex')])->assertOk();
        $this->assertRemindersBy('2026-06-13 18:00:00', 0);
        $this->assertRemindersBy('2026-06-19 17:00:00', 1);
        Mail::assertSent(OnlineEntryReminderMail::class, fn ($mail) => str_contains($mail->render(), 'still stands'));
    }

    public function test_one_sent_back_is_reminded_after_three_days_and_the_day_before(): void
    {
        $entry = $this->draft();
        $this->send($entry);
        $this->sendBack($entry);

        $this->assertRemindersBy('2026-06-04 11:00:00', 0);
        $this->assertRemindersBy('2026-06-04 12:00:00', 1);
        // not as an unsent draft too
        $this->assertRemindersBy('2026-06-13 17:00:00', 1);
        $this->assertRemindersBy('2026-06-19 17:00:00', 2);
    }

    public function test_two_due_together_go_as_one_email(): void
    {
        $entry = $this->draft();
        $this->send($entry);
        Carbon::setTestNow('2026-06-16 16:30:00');
        $this->sendBack($entry);

        $this->assertRemindersBy('2026-06-19 17:00:00', 1);
        $this->assertSame(2, OnlineEntryReminder::count());
    }

    public function test_one_sent_back_after_closing_is_still_reminded(): void
    {
        $entry = $this->draft();
        $this->send($entry);
        Carbon::setTestNow('2026-06-22 12:00:00');
        $this->sendBack($entry);

        $this->assertRemindersBy('2026-06-25 12:00:00', 1);
        Mail::assertSent(OnlineEntryReminderMail::class, fn ($mail) => str_contains($mail->render(), 'Entries have closed, but'));
    }

    public function test_changes_allowed_after_closing_are_reminded_once_started(): void
    {
        $entry = $this->draft();
        $this->send($entry);
        $entry->refresh()->update(['status' => 'accepted', 'accepted_revision' => $entry->latestRevision->id, 'changes_allowed_at' => '2026-06-22 12:00:00']);
        // nothing changed, so there's nothing to send
        $this->assertRemindersBy('2026-06-25 12:00:00', 0);

        Carbon::setTestNow('2026-06-23 12:00:00');
        $this->actingAs($this->entrant)->put(route('manage.my_entries.update', $entry), ['items' => $this->items('Alex')])->assertOk();
        $this->assertRemindersBy('2026-06-25 12:00:00', 1);
        Mail::assertSent(OnlineEntryReminderMail::class, fn ($mail) => str_contains($mail->render(), 'Entries have closed, but'));
    }

    public function test_nothing_after_sending_withdrawing_or_the_competition(): void
    {
        $entry = $this->draft();
        $this->send($entry);
        $this->sendBack($entry);
        $this->send($entry->refresh(), $this->items('Alex'));
        $this->assertRemindersBy('2026-06-04 12:00:00', 0);

        $this->actingAs($this->entrant)->post(route('manage.my_entries.withdraw', $entry));
        $this->assertRemindersBy('2026-06-19 17:00:00', 0);

        $entry->forceFill(['status' => 'draft'])->save();
        $this->comp->forceFill(['when' => '2026-06-18'])->save();
        $this->assertRemindersBy('2026-06-19 17:00:00', 0);
    }

    public function test_it_checks_again_as_the_email_goes_out(): void
    {
        $entry = $this->draft();
        Queue::fake();
        Carbon::setTestNow('2026-06-19 17:00:00');
        $this->artisan('entries:remind');
        Queue::assertPushed(SendOnlineEntryReminder::class, 1);

        // sent while the reminder waited in the queue
        $this->send($entry);
        (new SendOnlineEntryReminder($entry->id))->handle(new EntryReminders());

        // or deleted
        $entry->delete();
        (new SendOnlineEntryReminder($entry->id))->handle(new EntryReminders());
        Mail::assertNotSent(OnlineEntryReminderMail::class);
    }

    public function test_one_that_fails_to_send_is_tried_again(): void
    {
        $entry = $this->draft();
        Carbon::setTestNow('2026-06-19 17:00:00');

        $fake = Mail::getFacadeRoot();
        Mail::shouldReceive('to')->once()->andThrow(new Exception('Mail server down'));

        try {
            (new SendOnlineEntryReminder($entry->id))->handle(new EntryReminders());
            $this->fail('The failure should be reported');
        } catch (Exception $e) {
            $this->assertSame('Mail server down', $e->getMessage());
        }

        $this->assertSame(0, OnlineEntryReminder::count());
        Mail::swap($fake);
        $this->assertRemindersBy('2026-06-19 18:00:00', 1);
    }

    public function test_organisers_choose_which_go_out(): void
    {
        $organiser = User::factory()->create();
        $this->comp->addAccount($organiser, ['admin']);
        $this->draft();

        $this->actingAs($organiser)->post(route('manage.competitions.entry_form.update', $this->comp), [
            'enabled' => 1, 'closes_at' => '2026-06-20T18:00', 'enters' => 'team', 'ask_competitors' => 1, 'ask_leagues' => 1,
            'contact_email' => 'ask@example.com', 'needs_code' => 0, 'remind_unsent' => 0, 'remind_sent_back' => 1, 'remind_closed' => 0,
        ])->assertSessionHasNoErrors();

        $this->assertRemindersBy('2026-06-19 17:00:00', 0);
        $this->assertRemindersBy('2026-06-20 18:00:00', 0);
        Mail::assertNotQueued(EntriesClosedMail::class);
    }

    public function test_emails_dont_say_whats_in_the_entry(): void
    {
        $entry = $this->draft();
        $draft = (new OnlineEntryReminderMail($entry, $this->entrant, ['unsent_week']))->render();
        $this->assertStringContainsString('Entry Champs', $draft);
        $this->assertStringContainsString('Saturday 20 June 2026 at 18:00', $draft);

        $this->send($entry);
        $this->sendBack($entry);
        $sentBack = (new OnlineEntryReminderMail($entry->refresh(), $this->entrant, ['sent_back']))->render();
        $closed = (new EntriesClosedMail($this->comp))->render();

        foreach ([$draft, $sentBack, $closed] as $email) {
            foreach (['Samantha', 'Hidden Team', 'Private note'] as $private) {
                $this->assertStringNotContainsString($private, $email);
            }
        }
    }

    public function test_organisers_are_told_once_when_entries_close(): void
    {
        $organisation = new Organisation();
        $organisation->forceFill(['name' => 'Test Org'])->save();
        $this->comp->forceFill(['organisation' => $organisation->id])->save();

        [$teams, $viaOrganisation, $viewer] = User::factory(3)->create();
        $this->comp->addAccount($teams, ['teams']);
        $this->comp->addAccount($viewer, ['view', 'results']);
        $organisation->addAccount($viaOrganisation, ['admin']);
        $this->draft();

        $this->assertRemindersBy('2026-06-20 16:00:00', 1);
        Mail::assertNotQueued(EntriesClosedMail::class);

        $this->assertRemindersBy('2026-06-20 17:00:00', 1);
        Mail::assertQueued(EntriesClosedMail::class, 2);
        Mail::assertQueued(EntriesClosedMail::class, fn ($mail) => $mail->hasTo($teams->email));
        Mail::assertQueued(EntriesClosedMail::class, fn ($mail) => $mail->hasTo($viaOrganisation->email));

        // closing again is worth another
        $this->form->update(['closes_at' => '2026-06-22 17:00:00']);
        $this->assertRemindersBy('2026-06-22 17:00:00', 1);
        Mail::assertQueued(EntriesClosedMail::class, 4);
    }

    public function test_reminders_are_turned_off_for_one_entry_without_signing_in(): void
    {
        $entry = $this->draft();
        $url = EntryReminders::settingsUrl($entry, $this->entrant);

        // opening it changes nothing
        $this->get($url)->assertInertia(fn (Assert $page) => $page
            ->component('Manage/Auth/EntryReminders')->where('competition', 'Entry Champs')->where('reminders', 'on'));

        $this->post($url, ['reminders' => 'off'])->assertRedirect();
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('reminders', 'off'));
        $this->assertTrue($this->entrant->refresh()->entry_reminders);
        $this->assertRemindersBy('2026-06-13 17:00:00', 0);

        $this->post($url, ['reminders' => 'on'])->assertRedirect();
        $this->assertRemindersBy('2026-06-13 18:00:00', 1);
    }

    public function test_reminders_are_turned_off_for_every_entry(): void
    {
        $entry = $this->draft();
        $url = EntryReminders::settingsUrl($entry, $this->entrant);

        $this->post($url, ['reminders' => 'all_off'])->assertRedirect();
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('reminders', 'all_off'));
        $this->assertRemindersBy('2026-06-13 17:00:00', 0);
    }

    public function test_the_link_only_works_for_who_it_was_sent_to(): void
    {
        $entry = $this->draft();
        $other = User::factory()->create();
        $url = EntryReminders::settingsUrl($entry, $this->entrant);

        $this->get(strtok($url, '?'))->assertForbidden();
        $this->post(strtok($url, '?'), ['reminders' => 'off'])->assertForbidden();
        $this->get(str_replace("/{$this->entrant->id}?", "/{$other->id}?", $url))->assertForbidden();
        $this->get(EntryReminders::settingsUrl($entry, $other))->assertNotFound();

        // links from the queue are http, and the site sends them on to https
        $this->get(preg_replace('/^http:/', 'https:', $url))->assertOk();
    }

    /** Runs it at a UTC time, twice, and checks how many emails about what's waiting have gone out so far */
    private function assertWaitingEmailsBy(string $time, int $count): void
    {
        Carbon::setTestNow($time);
        $this->artisan('entries:remind')->assertSuccessful();
        $this->artisan('entries:remind')->assertSuccessful();
        Mail::assertQueued(EntriesWaitingMail::class, $count);
    }

    public function test_organisers_are_told_whats_waiting_once_a_day(): void
    {
        [$organiser, $viewer] = User::factory(2)->create();
        $this->comp->addAccount($organiser, ['teams']);
        $this->comp->addAccount($viewer, ['view', 'finance']);
        $entry = $this->draft();
        $this->assertWaitingEmailsBy('2026-06-02 12:00:00', 0);

        $this->send($entry);
        $this->assertWaitingEmailsBy('2026-06-02 13:00:00', 1);
        Mail::assertQueued(EntriesWaitingMail::class, fn ($mail) => $mail->hasTo($organiser->email) && $mail->waiting === ['new' => 1, 'changed' => 0, 'withdrawn' => 0]);

        // still waiting, but nothing new
        $this->assertWaitingEmailsBy('2026-06-03 12:00:00', 1);

        // sent again, but it's gone out today already once
        $this->send($entry->refresh(), $this->items('Alex'));
        $this->assertWaitingEmailsBy('2026-06-03 21:30:00', 1);
        $this->assertWaitingEmailsBy('2026-06-04 08:00:00', 2);

        Carbon::setTestNow('2026-06-04 09:00:00');
        $entry->refresh()->forceFill(['status' => 'accepted', 'accepted_revision' => $entry->latestRevision->id])->save();
        $this->actingAs($this->entrant)->post(route('manage.my_entries.withdraw', $entry))->assertSessionHasNoErrors();
        $this->assertWaitingEmailsBy('2026-06-04 10:00:00', 2);
        $this->assertWaitingEmailsBy('2026-06-05 08:00:00', 3);
        Mail::assertQueued(EntriesWaitingMail::class, fn ($mail) => $mail->waiting['withdrawn'] === 1);

        $html = (new EntriesWaitingMail($this->comp, ['new' => 0, 'changed' => 2, 'withdrawn' => 1]))->render();
        $this->assertStringContainsString('3 entries to review', $html);
        $this->assertStringContainsString('Changes to accepted entries:</strong> 2', $html);
        $this->assertStringNotContainsString('New:', $html);
    }

    public function test_whats_waiting_isnt_sent_when_its_off_reviewed_or_said_already(): void
    {
        $organiser = User::factory()->create();
        $this->comp->addAccount($organiser, ['teams']);
        $entry = $this->draft();
        $this->send($entry);

        $this->form->update(['remind_waiting' => false]);
        $this->assertWaitingEmailsBy('2026-06-02 12:00:00', 0);
        $this->form->update(['remind_waiting' => true]);

        $entry->refresh()->update(['status' => 'sent_back']);
        $this->assertWaitingEmailsBy('2026-06-02 13:00:00', 0);

        // the email that entries have closed says it too
        $entry->update(['status' => 'sent']);
        $this->assertWaitingEmailsBy('2026-06-20 17:00:00', 0);
        Mail::assertQueued(EntriesClosedMail::class, 1);
        $this->assertWaitingEmailsBy('2026-06-21 12:00:00', 0);
    }

    public function test_emails_say_whats_owed_and_who_to_ask(): void
    {
        $this->form->update(['team_price' => 2500, 'pay_by' => '2026-06-25', 'how_to_pay' => "Bank *transfer*\n\n# 12-34-56 <b>", 'contact_email' => 'ask_us@example.com']);
        $entry = $this->draft();
        $this->actingAs($this->entrant)->post(route('manage.my_entries.send', $entry), ['items' => $this->items(), 'confirmed' => 1, 'total' => 2500])->assertSessionHasNoErrors();
        $entry->refresh();

        $received = new OnlineEntryReceivedMail($entry);
        $received->assertHasReplyTo('ask_us@example.com');
        $received->assertSeeInHtml('guarantee a place');
        $entry->update(['status' => 'accepted', 'accepted_revision' => $entry->latestRevision->id]);
        $accepted = new OnlineEntryDecisionMail($entry->refresh(), 'accepted');
        $accepted->assertDontSeeInHtml('guarantee a place');

        foreach ([$received, $accepted, new OnlineEntryReminderMail($entry, $this->entrant, ['pay_week'])] as $mail) {
            $mail->assertSeeInHtml('£25.00');
            $mail->assertSeeInHtml('Thursday 25 June 2026');
            // as it was typed, not as Markdown or HTML
            $mail->assertSeeInHtml('# 12-34-56 &lt;b&gt;', false);
            $mail->assertSeeInHtml('*transfer*');
            $mail->assertSeeInText('# 12-34-56 <b>');
            $mail->assertSeeInHtml('mailto:ask_us@example.com');
            $mail->assertDontSeeInHtml('Hidden Team');
        }

        // nothing to pay once it's declined
        $entry->update(['status' => 'declined', 'accepted_revision' => null]);
        (new OnlineEntryDecisionMail($entry->refresh(), 'declined'))->assertDontSeeInHtml('left to pay');
    }
}
