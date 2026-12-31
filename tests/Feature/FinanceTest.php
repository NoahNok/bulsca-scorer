<?php

namespace Tests\Feature;

use App\Mail\OnlineEntryReminderMail;
use App\Models\Activity\Activity;
use App\Models\Competition;
use App\Models\EntryForm;
use App\Models\OnlineEntry;
use App\Models\OnlineEntryPayment;
use App\Models\Organisation\Organisation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Finance: what Online entries come to, recording and reversing Payments (before accepting too), who can see it,
 * and reminders to pay.
 *
 * Each team costs £20 and each competitor £5, to be paid by Friday 19 June 2026. The competition is on 1 July.
 */
class FinanceTest extends TestCase
{
    use RefreshDatabase;

    private User $treasurer;

    private User $organiser;

    private User $entrant;

    private Competition $comp;

    private EntryForm $form;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-01 12:00:00');
        Mail::fake();

        [$this->treasurer, $this->organiser] = User::factory(2)->create();
        $this->entrant = User::factory()->create(['judge_only' => true]);
        $this->comp = $this->competition();
        $this->comp->addAccount($this->treasurer, ['finance']);
        $this->comp->addAccount($this->organiser, ['admin']);
        $this->form = new EntryForm();
        $this->form->forceFill([
            'competition' => $this->comp->id, 'enabled' => true, 'closes_at' => '2026-06-10 17:00:00', 'enters' => 'team',
            'team_price' => 2000, 'competitor_price' => 500, 'pay_by' => '2026-06-19',
        ])->save();
    }

    private function competition(): Competition
    {
        $comp = new Competition();
        $comp->forceFill([
            'name' => 'Entry Champs', 'when' => '2026-07-01', 'where' => 'Test Pool', 'max_lanes' => 8, 'anytimepin' => false,
            'seed_per_event' => true, 'heats_per_event' => false, 'use_seeds' => false, 'show_competition' => false,
        ])->save();

        return $comp;
    }

    /** Sends a team with this many competitors: £20 and £5 each */
    private function send(int $competitors, ?OnlineEntry $entry = null, string $team = 'Hidden Team'): OnlineEntry
    {
        if (!$entry) {
            $entry = OnlineEntry::create(['competition' => $this->comp->id, 'draft' => []]);
            $entry->accounts()->attach($this->entrant, ['competition' => $this->comp->id]);
        }

        $item = fn ($kind, $name, $children = []) => ['id' => "$kind-" . md5($name), 'kind' => $kind, 'name' => $name, 'leagues' => [], 'seeds' => [], 'children' => $children];
        $people = array_map(fn ($i) => $item('competitor', "Samantha Secret $i"), $competitors ? range(1, $competitors) : []);

        $this->actingAs($entry->accounts()->first())->post(route('manage.my_entries.send', $entry), [
            'items' => [$item('team', $team, $people)], 'answers' => [], 'total' => 2000 + 500 * $competitors, 'confirmed' => 1,
        ])->assertSessionHasNoErrors();

        return $entry->refresh();
    }

    private function decide(string $decision, OnlineEntry $entry, array $more = []): void
    {
        $entry->refresh();
        $this->actingAs($this->organiser)->post(route("manage.competitions.online_entries.$decision", [$this->comp, $entry]), [
            'revision' => $entry->latestRevision()->first()->id, 'status' => $entry->status, ...$more,
        ])->assertSessionHasNoErrors();
        $entry->refresh();
    }

    private function pay(OnlineEntry $entry, int $balance, ?string $amount = null, array $more = [])
    {
        return $this->actingAs($this->treasurer)->post(
            route('manage.competitions.finance.payments.store', [$this->comp, $entry]),
            ['balance' => $balance, ...($amount === null ? [] : ['amount' => $amount]), ...$more],
        );
    }

    private function assertMoney(OnlineEntry $entry, array $payment, array $overview = []): void
    {
        $this->actingAs($this->treasurer)->get(route('manage.competitions.finance.show', [$this->comp, $entry]))->assertInertia(fn (Assert $page) => $page
            ->where('payment', array_combine(['total', 'paid', 'balance', 'status'], $payment)));

        if ($overview) {
            $this->get(route('manage.competitions.finance', $this->comp))->assertInertia(function (Assert $page) use ($overview) {
                foreach (array_combine(['owed', 'paid', 'outstanding', 'expected'], $overview) as $figure => $amount) {
                    $page->where("overview.$figure", $amount);
                }
            });
        }
    }

    /** Runs it at a UTC time, twice, and checks how many reminders have gone out so far */
    private function assertRemindersBy(string $time, int $count): void
    {
        Carbon::setTestNow($time);
        $this->artisan('entries:remind')->assertSuccessful();
        $this->artisan('entries:remind')->assertSuccessful();
        Mail::assertSent(OnlineEntryReminderMail::class, $count);
    }

    // Access

    public function test_finance_access_opens_finance_and_nothing_else(): void
    {
        $entry = $this->send(1);
        $this->actingAs($this->treasurer);

        $this->get(route('manage.competitions.finance', $this->comp))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Manage/Competition/Finance')->has('competition.tabs', 1)->where('competition.tabs.0.label', 'Finance')
            ->where('entryFormUrl', null));
        $this->get(route('manage.competitions.finance.show', [$this->comp, $entry]))->assertInertia(fn (Assert $page) => $page->where('entry.reviewUrl', null));
        $this->get(route('manage.competitions.finance.csv', $this->comp))->assertOk();

        $others = ['comps.view', 'manage.competitions.entries', 'manage.competitions.online_entries', 'manage.competitions.online_entries.order_totals',
            'manage.competitions.entry_form', 'manage.competitions.events', 'manage.competitions.heats_and_draws', 'comps.printables',
            'manage.competitions.results', 'manage.competitions.officials', 'manage.competitions.settings', 'manage.competitions.activity'];
        foreach ($others as $page) {
            $this->get(route($page, $this->comp))->assertForbidden();
        }
        $this->get(route('manage.competitions.online_entries.show', [$this->comp, $entry]))->assertForbidden();
    }

    public function test_reviewing_access_doesnt_open_finance(): void
    {
        $entry = $this->send(1);
        $reviewer = User::factory()->create();
        $this->comp->addAccount($reviewer, ['teams']);
        $this->actingAs($reviewer);

        $this->get(route('manage.competitions.finance', $this->comp))->assertForbidden();
        $this->post(route('manage.competitions.finance.payments.store', [$this->comp, $entry]), ['balance' => 2500])->assertForbidden();
        $this->get(route('manage.competitions.online_entries', $this->comp))->assertInertia(fn (Assert $page) => $page->where('entries.0.payment', null));
        $this->get(route('manage.competitions.online_entries.show', [$this->comp, $entry]))->assertInertia(fn (Assert $page) => $page->where('payment', null));

        $this->actingAs($this->organiser)->get(route('manage.competitions.online_entries.show', [$this->comp, $entry]))
            ->assertInertia(fn (Assert $page) => $page->where('payment.status', 'unpaid'));
    }

    public function test_an_organisation_can_give_finance_access(): void
    {
        $organisation = new Organisation();
        $organisation->forceFill(['name' => 'Test Org'])->save();
        $this->comp->forceFill(['organisation' => $organisation->id])->save();
        $user = User::factory()->create();
        $organisation->addAccount($user, ['finance']);

        $this->actingAs($user)->get(route('manage.competitions.finance', $this->comp))->assertOk();
        $this->get(route('manage.competitions.entries', $this->comp))->assertForbidden();
    }

    public function test_only_the_competitions_own_entries_and_payments(): void
    {
        $entry = $this->send(1);
        $this->pay($entry, 2500);
        $payment = OnlineEntryPayment::sole();
        $mine = $this->competition();
        $mine->addAccount($this->treasurer, ['finance']);
        $other = OnlineEntry::create(['competition' => $this->comp->id, 'draft' => [], 'status' => 'sent']);

        $this->get(route('manage.competitions.finance.show', [$mine, $entry]))->assertNotFound();
        $this->post(route('manage.competitions.finance.payments.store', [$mine, $entry]), ['balance' => 0, 'amount' => '5'])->assertNotFound();
        $this->post(route('manage.competitions.finance.payments.reverse', [$this->comp, $other, $payment->id]))->assertNotFound();
        $this->assertNull($payment->refresh()->reversed_at);
    }

    // Payments

    public function test_a_sent_entry_is_paid_before_its_accepted(): void
    {
        $entry = $this->send(2);
        $this->assertMoney($entry, [3000, 0, 3000, 'unpaid'], [0, 0, 0, 3000]);

        $this->pay($entry, 3000, '12.50', ['paid_on' => '2026-05-30', 'note' => 'Bank transfer'])->assertSessionHasNoErrors();
        $this->assertMoney($entry, [3000, 1250, 1750, 'part_paid'], [0, 1250, 0, 3000]);

        $this->pay($entry, 1750)->assertSessionHasNoErrors();
        $this->assertMoney($entry, [3000, 3000, 0, 'paid'], [0, 3000, 0, 3000]);

        $this->decide('accept', $entry);
        $this->assertMoney($entry, [3000, 3000, 0, 'paid'], [3000, 3000, 0, 0]);

        // whoever sent it sees what's paid, not the notes
        $this->actingAs($this->entrant)->get(route('manage.my_entries.show', $entry))->assertInertia(fn (Assert $page) => $page
            ->where('payment.status', 'paid')->has('payment.payments', 2)->missing('payment.payments.0.note'))
            ->assertDontSee('Bank transfer');
    }

    public function test_a_payment_isnt_counted_twice(): void
    {
        $entry = $this->send(1);
        $this->pay($entry, 2500)->assertSessionHasNoErrors();
        $this->pay($entry, 2500)->assertSessionHasErrors('balance');
        $this->pay($entry, 2500, '25')->assertSessionHasErrors('balance');
        // nothing left to mark
        $this->pay($entry, 0)->assertSessionHasErrors('balance');
        $this->assertSame(1, OnlineEntryPayment::count());
    }

    public function test_accept_all_warns_about_unpaid_entries(): void
    {
        $entry = $this->send(1);
        $second = OnlineEntry::create(['competition' => $this->comp->id, 'draft' => []]);
        $second->accounts()->attach(User::factory()->create(), ['competition' => $this->comp->id]);
        $this->send(1, $second, 'Second Team');
        $reviewer = User::factory()->create();
        $this->comp->addAccount($reviewer, ['teams']);
        $warned = fn (User $user, int $unpaid) => $this->actingAs($user)->get(route('manage.competitions.online_entries', $this->comp))
            ->assertInertia(fn (Assert $page) => $page->where('acceptAll.ready', 2)->where('acceptAll.unpaid', $unpaid));

        $this->pay($entry, 2500, '10');
        $warned($this->organiser, 2);
        $this->pay($entry, 1500);
        $warned($this->organiser, 1);
        // no Finance access, so nothing about payment
        $warned($reviewer, 0);
    }

    public function test_bad_payments_are_refused(): void
    {
        $entry = $this->send(1);

        foreach (['', '0', '-5', '1.234', 'ten'] as $amount) {
            $this->pay($entry, 2500, $amount)->assertSessionHasErrors('amount');
        }
        $this->pay($entry, 2500, '5', ['paid_on' => '2026-06-02'])->assertSessionHasErrors('paid_on');
        $this->pay($entry, 2500, '5', ['note' => str_repeat('a', 201)])->assertSessionHasErrors('note');

        $draft = OnlineEntry::create(['competition' => $this->comp->id, 'draft' => []]);
        $this->pay($draft, 0, '5')->assertNotFound();
        $this->assertSame(0, OnlineEntryPayment::count());
    }

    public function test_a_payment_is_reversed_and_still_shown(): void
    {
        $entry = $this->send(1);
        $this->pay($entry, 2500, '10');
        $payment = OnlineEntryPayment::sole();
        $reverse = route('manage.competitions.finance.payments.reverse', [$this->comp, $entry, $payment->id]);

        $this->post($reverse)->assertSessionHasNoErrors();
        $this->post($reverse)->assertSessionHasNoErrors(); // a double click
        $this->assertMoney($entry, [2500, 0, 2500, 'unpaid'], [0, 0, 0, 2500]);
        $this->get(route('manage.competitions.finance.show', [$this->comp, $entry]))->assertInertia(fn (Assert $page) => $page
            ->where('payments.0.amount', 1000)
            ->where('payments.0.reversed', "by {$this->treasurer->name}, Monday 1 June 2026 at 13:00"));

        // Activity has both, without whose or how much
        $activity = Activity::where('activity', 'like', 'PAYMENT%')->get();
        $this->assertSame(['PAYMENT_RECORDED', 'PAYMENT_REVERSED'], $activity->pluck('activity')->sort()->values()->all());
        foreach (['Hidden', '10', $this->entrant->name] as $private) {
            $this->assertStringNotContainsString($private, $activity->pluck('description')->join(' '));
        }
    }

    private function refund(OnlineEntry $entry, int $paid, string $amount, array $more = [])
    {
        return $this->actingAs($this->treasurer)->post(
            route('manage.competitions.finance.refunds.store', [$this->comp, $entry]),
            ['paid' => $paid, 'amount' => $amount, 'paid_on' => '2026-06-01', ...$more],
        );
    }

    public function test_a_refund_comes_off_whats_been_paid(): void
    {
        $entry = $this->send(1);
        $this->decide('accept', $entry);
        $this->pay($entry, 2500, '30');

        $this->refund($entry, 3000, '5', ['note' => 'Bank transfer'])->assertSessionHasNoErrors();
        $this->refund($entry, 3000, '5')->assertSessionHasErrors('balance'); // a double click
        $this->assertMoney($entry, [2500, 2500, 0, 'paid'], [2500, 2500, 0, 0]);
        $this->actingAs($this->entrant)->get(route('manage.my_entries.show', $entry))->assertInertia(fn (Assert $page) => $page
            ->where('payment.payments.1.amount', -500)->missing('payment.payments.1.note'));

        // the payment can't go while some of it has been given back
        [$payment, $refund] = OnlineEntryPayment::orderBy('id')->get()->all();
        $reverse = fn ($payment) => $this->actingAs($this->treasurer)->post(route('manage.competitions.finance.payments.reverse', [$this->comp, $entry, $payment->id]));
        $reverse($payment)->assertSessionHasErrors('payment');
        $reverse($refund)->assertSessionHasNoErrors();
        $this->assertMoney($entry, [2500, 3000, -500, 'overpaid']);
        $reverse($payment)->assertSessionHasNoErrors();
        $this->assertMoney($entry, [2500, 0, 2500, 'unpaid']);

        $activity = Activity::where('activity', 'REFUND_RECORDED')->sole();
        $this->assertStringNotContainsString('Hidden', $activity->description);
    }

    public function test_bad_refunds_are_refused(): void
    {
        $entry = $this->send(1);
        $this->refund($entry, 0, '5')->assertSessionHasErrors('amount');
        $this->pay($entry, 2500, '10');

        foreach (['', '0', '-5', '10.01', 'ten'] as $amount) {
            $this->refund($entry, 1000, $amount)->assertSessionHasErrors('amount');
        }
        $this->refund($entry, 1000, '5', ['paid_on' => '2026-06-02'])->assertSessionHasErrors('paid_on');
        $reviewer = User::factory()->create();
        $this->comp->addAccount($reviewer, ['teams']);
        $this->actingAs($reviewer)->post(route('manage.competitions.finance.refunds.store', [$this->comp, $entry]), ['paid' => 1000, 'amount' => '5', 'paid_on' => '2026-06-01'])
            ->assertForbidden();
        $this->assertSame(1, OnlineEntryPayment::count());

        // all of it is fine
        $this->refund($entry, 1000, '10')->assertSessionHasNoErrors();
        $this->assertMoney($entry, [2500, 0, 2500, 'unpaid']);
    }

    public function test_balances_follow_changes_declining_and_withdrawing(): void
    {
        $entry = $this->send(2);
        $this->decide('accept', $entry);
        $this->pay($entry, 3000);

        // another competitor: £5 more to pay, but not owed until it's accepted
        $this->send(3, $entry);
        $this->assertMoney($entry, [3500, 3000, 500, 'part_paid'], [3000, 3000, 0, 500]);
        $this->decide('decline', $entry);
        $this->assertMoney($entry, [3000, 3000, 0, 'paid'], [3000, 3000, 0, 0]);

        $this->send(1, $entry);
        $this->assertMoney($entry, [2500, 3000, -500, 'overpaid'], [3000, 3000, 0, -500]);
        $this->decide('accept', $entry);
        $this->assertMoney($entry, [2500, 3000, -500, 'overpaid'], [2500, 3000, 0, 0]);

        // still owed until the withdrawal is accepted
        $this->actingAs($this->entrant)->post(route('manage.my_entries.withdraw', $entry));
        $this->assertMoney($entry->refresh(), [2500, 3000, -500, 'overpaid'], [2500, 3000, 0, -2500]);
        $this->decide('accept', $entry);
        $this->assertMoney($entry, [0, 3000, -3000, 'overpaid'], [0, 3000, 0, 0]);
    }

    public function test_paid_for_then_declined_is_overpaid(): void
    {
        $entry = $this->send(1);
        $this->pay($entry, 2500);
        $this->decide('decline', $entry);
        $this->assertMoney($entry, [0, 2500, -2500, 'overpaid'], [0, 2500, 0, 0]);
    }

    public function test_paid_for_then_withdrawn_before_accepting_is_overpaid(): void
    {
        $entry = $this->send(1);
        $this->pay($entry, 2500);
        $this->actingAs($this->entrant)->post(route('manage.my_entries.withdraw', $entry))->assertSessionHasNoErrors();
        $this->assertMoney($entry->refresh(), [0, 2500, -2500, 'overpaid'], [0, 2500, 0, 0]);
    }

    public function test_the_split_by_item_adds_up(): void
    {
        $entry = $this->send(2);
        $this->decide('accept', $entry);
        $this->send(3, $entry);

        $second = OnlineEntry::create(['competition' => $this->comp->id, 'draft' => []]);
        $second->accounts()->attach(User::factory()->create(), ['competition' => $this->comp->id]);
        $this->send(1, $second, 'Second Team');

        $this->actingAs($this->treasurer)->get(route('manage.competitions.finance', $this->comp))->assertInertia(fn (Assert $page) => $page
            ->where('items', [
                ['key' => 'fee.team', 'label' => 'Team entry', 'quantity' => 1, 'owed' => 2000, 'expected' => 2000],
                ['key' => 'fee.competitor', 'label' => 'Competitor entry', 'quantity' => 2, 'owed' => 1000, 'expected' => 1000],
            ])
            ->where('overview.owed', 3000)->where('overview.expected', 3000));
    }

    public function test_the_csv(): void
    {
        $entry = $this->send(1, team: '=HYPERLINK("x")');
        $this->pay($entry, 2500, '30');

        $csv = $this->get(route('manage.competitions.finance.csv', $this->comp))->streamedContent();
        $this->assertStringContainsString("\"'=HYPERLINK", $csv);
        $this->assertStringContainsString(",{$entry->reference},", $csv);
        // the balance stays a number
        $this->assertStringContainsString(',No,25,30,-5,Overpaid,2026-06-01', $csv);
    }

    public function test_totals_and_payments_outlast_the_answers(): void
    {
        $entry = $this->send(1);
        $this->decide('accept', $entry);
        $this->pay($entry, 2500, '10');
        $entry->refresh()->deleteAnswers();

        $this->assertMoney($entry, [2500, 1000, 1500, 'part_paid'], [2500, 1000, 1500, 0]);
        $this->get(route('manage.competitions.finance', $this->comp))->assertInertia(fn (Assert $page) => $page
            ->where('items.0.label', 'Entry fees')->where('items.0.quantity', null));
    }

    // Reminders

    public function test_reminders_go_before_on_and_after_the_day_even_if_not_accepted(): void
    {
        $this->send(1);

        $this->assertRemindersBy('2026-06-11 12:00:00', 0);
        $this->assertRemindersBy('2026-06-12 07:00:00', 0); // 08:00 in the UK
        $this->assertRemindersBy('2026-06-12 08:00:00', 1);
        $this->assertRemindersBy('2026-06-19 08:00:00', 2);
        $this->assertRemindersBy('2026-06-26 08:00:00', 3);
        $this->assertRemindersBy('2026-06-28 08:00:00', 3);

        Mail::assertSent(OnlineEntryReminderMail::class, function ($mail) {
            $text = $mail->render();
            foreach (['Samantha', 'Hidden Team'] as $private) {
                $this->assertStringNotContainsString($private, $text);
            }

            return $mail->hasTo($this->entrant->email) && str_contains($text, '£25.00') && str_contains($text, 'Friday 19 June 2026')
                && str_contains($text, 'guarantee a place');
        });
    }

    public function test_one_thats_accepted_isnt_told_it_might_not_be(): void
    {
        $entry = $this->send(1);
        $this->decide('accept', $entry);
        $this->pay($entry, 2500, '10');
        $text = (new OnlineEntryReminderMail($entry->refresh(), $this->entrant, ['pay_day']))->render();

        $this->assertStringContainsString('£15.00', $text);
        $this->assertStringNotContainsString('guarantee a place', $text);
    }

    public function test_nobody_is_reminded_after_paying_withdrawing_or_being_declined(): void
    {
        $entry = $this->send(1);
        $this->pay($entry, 2500);
        $this->assertRemindersBy('2026-06-12 08:00:00', 0);

        OnlineEntryPayment::query()->update(['reversed_at' => now()]);
        $entry->update(['status' => 'withdrawn']);
        $this->assertRemindersBy('2026-06-12 09:00:00', 0);
        $entry->update(['status' => 'declined']);
        $this->assertRemindersBy('2026-06-12 10:00:00', 0);
        $entry->update(['status' => 'sent']);
        $this->form->update(['remind_payment' => false]);
        $this->assertRemindersBy('2026-06-12 11:00:00', 0);
        $this->form->update(['remind_payment' => true]);
        $this->assertRemindersBy('2026-06-12 12:00:00', 1);
    }

    public function test_after_the_competition_only_accepted_entries_are_reminded(): void
    {
        $this->comp->forceFill(['when' => '2026-06-15'])->save();
        $entry = $this->send(1);
        $this->assertRemindersBy('2026-06-19 08:00:00', 0);

        $this->form->update(['enabled' => false]);
        $entry->forceFill(['status' => 'accepted', 'accepted_revision' => $entry->latestRevision->id])->save();
        $this->assertRemindersBy('2026-06-19 09:00:00', 1);
    }

    public function test_reminders_about_entering_and_paying_go_as_one_email(): void
    {
        // closes at 08:30 UK time, so both week's reminders wait for the same morning
        $this->form->update(['closes_at' => '2026-06-19 07:30:00']);
        $entry = $this->send(1);
        $this->actingAs($this->entrant)->put(route('manage.my_entries.update', $entry), ['items' => []])->assertOk();

        $this->assertRemindersBy('2026-06-12 08:00:00', 1);
        $this->assertSame(['pay_week', 'unsent_week'], $entry->reminders()->orderBy('kind')->pluck('kind')->all());
        $text = (new OnlineEntryReminderMail($entry->refresh(), $this->entrant, ['unsent_week', 'pay_week']))->render();
        $this->assertStringContainsString('still stands', $text);
        $this->assertStringContainsString('£25.00', $text);
    }

    public function test_remind_about_payment(): void
    {
        $this->form->update(['pay_by' => null]);
        $entry = $this->send(1);
        $page = route('manage.competitions.finance', $this->comp);
        $everyone = route('manage.competitions.finance.remind_all', $this->comp);
        $one = route('manage.competitions.finance.remind', [$this->comp, $entry]);
        $this->actingAs($this->treasurer);

        $this->get($page)->assertInertia(fn (Assert $page) => $page->where('remind', ['people' => 1, 'owing' => 1, 'now' => true]));
        $this->post($everyone)->assertSessionHasNoErrors();
        Mail::assertSent(OnlineEntryReminderMail::class, 1);

        // not again within 3 days, either way
        $this->get($page)->assertInertia(fn (Assert $page) => $page->where('remind.people', 0)->where('remind.owing', 1));
        $this->post($everyone)->assertSessionHasErrors('remind');
        $this->post($one)->assertSessionHasErrors('remind');

        // nor at night
        Carbon::setTestNow('2026-06-05 21:00:00');
        $this->post($one)->assertSessionHasErrors('remind');
        Carbon::setTestNow('2026-06-06 12:00:00');
        $this->post($one)->assertSessionHasNoErrors();
        Mail::assertSent(OnlineEntryReminderMail::class, 2);

        // nor to someone who's turned them off, or paid
        Carbon::setTestNow('2026-06-12 12:00:00');
        $this->entrant->forceFill(['entry_reminders' => false])->save();
        $this->post($one)->assertSessionHasErrors('remind');
        $this->entrant->forceFill(['entry_reminders' => true])->save();
        $this->pay($entry, 2500);
        $this->post($one)->assertSessionHasErrors('remind');
        Mail::assertSent(OnlineEntryReminderMail::class, 2);
    }
}
