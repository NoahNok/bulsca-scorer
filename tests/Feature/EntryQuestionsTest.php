<?php

namespace Tests\Feature;

use App\Mail\EntriesClosedMail;
use App\Mail\OnlineEntryDecisionMail;
use App\Mail\OnlineEntryReceivedMail;
use App\Mail\OnlineEntryReminderMail;
use App\Models\Activity\Activity;
use App\Models\Competition;
use App\Models\CompetitionTeam;
use App\Models\EntryForm;
use App\Models\EntryFormQuestion;
use App\Models\OnlineEntry;
use App\Models\OnlineEntryLink;
use App\Models\User;
use App\Support\Csv;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * An Entry form's Questions and prices: setting them up, answering them, what it comes to, adding up what
 * everyone asked for, and deleting the answers.
 */
class EntryQuestionsTest extends TestCase
{
    use RefreshDatabase;

    private User $organiser;

    private User $entrant;

    private Competition $comp;

    private EntryForm $form;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-01 12:00:00');
        Mail::fake();

        $this->organiser = User::factory()->create();
        $this->entrant = User::factory()->create(['judge_only' => true]);
        $this->comp = new Competition();
        $this->comp->forceFill([
            'name' => 'Entry Champs', 'when' => '2026-07-01', 'where' => 'Test Pool', 'max_lanes' => 8, 'anytimepin' => false,
            'seed_per_event' => true, 'heats_per_event' => false, 'use_seeds' => false, 'show_competition' => true,
        ])->save();
        $this->comp->addAccount($this->organiser, ['admin']);
        $this->form = new EntryForm();
        $this->form->forceFill(['competition' => $this->comp->id, 'enabled' => true, 'closes_at' => '2026-06-20 17:00:00', 'enters' => 'club'])->save();
    }

    private function ask(string $type, array $more = []): EntryFormQuestion
    {
        return $this->form->questions()->create([
            'scope' => 'entry', 'type' => $type, 'label' => ucfirst($type), 'position' => EntryFormQuestion::count() + 1, ...$more,
        ])->refresh();
    }

    private function sizeQuestion(array $more = []): EntryFormQuestion
    {
        return $this->ask('choice', ['scope' => 'competitor', 'label' => 'Shirt size', 'choices' => [
            ['id' => 'small', 'label' => 'Small', 'price' => null], ['id' => 'large', 'label' => 'Large', 'price' => 200],
        ], ...$more]);
    }

    private function saveQuestion(array $values, ?EntryFormQuestion $question = null)
    {
        $url = $question
            ? route('manage.competitions.entry_questions.update', [$this->comp, $question])
            : route('manage.competitions.entry_questions.store', $this->comp);

        return $this->actingAs($this->organiser)->post($url, ['scope' => 'entry', 'type' => 'text', 'label' => 'Notes', 'required' => 0, ...$values]);
    }

    /** Bath, with a team A holding Sam and Alex */
    private function items(array $team = [], array $sam = [], array $alex = []): array
    {
        $item = fn ($kind, $name, $answers = [], $children = []) => [
            'id' => "$kind-" . md5($name), 'kind' => $kind, 'name' => $name, 'leagues' => [], 'seeds' => [], 'answers' => $answers, 'children' => $children,
        ];

        return [$item('club', 'Bath', [], [$item('team', 'A', $team, [$item('competitor', 'Sam', $sam), $item('competitor', 'Alex', $alex)])])];
    }

    private function send(array $answers = [], int $total = 0, ?array $items = null, ?OnlineEntry $entry = null)
    {
        if (!$entry) {
            $entry = OnlineEntry::create(['competition' => $this->comp->id, 'draft' => []]);
            $entry->accounts()->attach($this->entrant, ['competition' => $this->comp->id]);
        }

        return $this->actingAs($this->entrant)->post(route('manage.my_entries.send', $entry), [
            'items' => $items ?? $this->items(), 'answers' => $answers, 'total' => $total, 'confirmed' => 1,
        ]);
    }

    private function accept(): void
    {
        $entry = OnlineEntry::sole();
        $this->actingAs($this->organiser)->post(route('manage.competitions.online_entries.accept', [$this->comp, $entry]), [
            'revision' => $entry->latestRevision->id, 'status' => $entry->status,
        ])->assertSessionHasNoErrors();
    }

    // Setting up

    public function test_organisers_add_questions(): void
    {
        $this->saveQuestion(['type' => 'quantity', 'label' => 'Polo shirts', 'unit_price' => '10.5', 'max' => 20])->assertSessionHasNoErrors();
        $this->saveQuestion(['type' => 'choice', 'label' => 'Meal', 'unit_price' => '3', 'choices' => [
            ['id' => 'made-up', 'label' => 'Curry', 'price' => '7'], ['label' => 'None', 'price' => ''],
        ]])->assertSessionHasNoErrors();

        [$shirts, $meal] = EntryFormQuestion::orderBy('id')->get()->all();
        $this->assertSame([1050, 20], [$shirts->unit_price, $shirts->max]);
        // a choice's prices are on its choices, and ids are ours
        $this->assertNull($meal->unit_price);
        $this->assertSame([700, null], array_column($meal->choices, 'price'));
        $this->assertNotSame('made-up', $meal->choices[0]['id']);

        // rewording a choice keeps its id
        $id = $meal->choices[0]['id'];
        $this->saveQuestion(['type' => 'choice', 'label' => 'Meal', 'choices' => [['id' => $id, 'label' => 'Mild curry', 'price' => '7']]], $meal);
        $this->assertSame($id, $meal->refresh()->choices[0]['id']);

        $this->post(route('manage.competitions.entry_questions.reorder', $this->comp), ['questions' => [$meal->id, $shirts->id]]);
        $this->get(route('manage.competitions.entry_questions', $this->comp))
            ->assertInertia(fn (Assert $page) => $page->component('Manage/Competition/EntryQuestions')
                ->where('questions.0.label', 'Meal')->where('questions.1.unitPriceInput', '10.50'));
    }

    public function test_bad_questions_are_refused(): void
    {
        $this->saveQuestion(['type' => 'choice'])->assertSessionHasErrors('choices');
        $this->saveQuestion(['type' => 'choice', 'choices' => [['label' => 'A'], ['label' => 'a']]])->assertSessionHasErrors('choices.1.label');
        $this->saveQuestion(['type' => 'quantity', 'unit_price' => '-5'])->assertSessionHasErrors('unit_price');
        $this->saveQuestion(['type' => 'number', 'min' => 5, 'max' => 2])->assertSessionHasErrors('max');
        $this->saveQuestion(['type' => 'essay'])->assertSessionHasErrors('type');
        $this->assertSame(0, EntryFormQuestion::count());
    }

    public function test_only_organisers_of_the_competition_change_its_questions(): void
    {
        $question = $this->ask('text');
        $helper = User::factory()->create();
        $this->comp->addAccount($helper, ['teams']);
        $this->actingAs($helper)->get(route('manage.competitions.entry_questions', $this->comp))->assertForbidden();

        $other = $this->comp->replicate();
        $other->save();
        $other->addAccount($this->organiser, ['admin']);
        (new EntryForm())->forceFill(['competition' => $other->id])->save();
        $this->actingAs($this->organiser)->delete(route('manage.competitions.entry_questions.destroy', [$other, $question]))->assertNotFound();
        $this->assertModelExists($question);
    }

    public function test_the_public_page_says_what_it_costs(): void
    {
        $this->form->update(['team_price' => 2500, 'how_to_pay' => 'Bank transfer to the club']);
        $this->ask('quantity', ['label' => 'Polo shirts', 'unit_price' => 1000]);
        $this->sizeQuestion();

        $this->get(route('landing.competition.enter', $this->comp->getSlug()))->assertOk()
            ->assertSee('Each team')->assertSee('£25.00')->assertSee('Bank transfer to the club')
            ->assertSee('Polo shirts')->assertSee('£10.00 each')->assertSee('Large (£2.00)');
    }

    // Answering

    public function test_answers_are_checked_when_sent(): void
    {
        $text = $this->ask('text', ['required' => true]);
        $number = $this->ask('number', ['min' => 2]);
        $tick = $this->ask('tick', ['required' => true]);
        $date = $this->ask('date');
        $quantity = $this->ask('quantity', ['max' => 5]);
        $size = $this->sizeQuestion(['required' => true]);
        $items = $this->items([], [$size->id => 'large'], [$size->id => 'gone']);
        $alex = 'competitor-' . md5('Alex');

        $this->send([$number->id => 'lots', $date->id => '2026-02-31', $quantity->id => 6], 200, $items)->assertSessionHasErrors([
            "entry.answers.{$text->id}", "entry.answers.{$number->id}", "entry.answers.{$tick->id}", "entry.answers.{$date->id}",
            "entry.answers.{$quantity->id}", "$alex.answers.{$size->id}",
        ]);

        $items = $this->items([], [$size->id => 'large'], [$size->id => 'small']);
        $this->send([$text->id => ' Hi ', $number->id => '2.5', $tick->id => true, $date->id => '2026-02-28', $quantity->id => '0', 999 => 'x'], 200, $items, OnlineEntry::sole())
            ->assertSessionHasNoErrors();
        $this->assertSame([$text->id => 'Hi', $number->id => 2.5, $tick->id => true, $date->id => '2026-02-28'], OnlineEntry::sole()->latestRevision->answers);
    }

    public function test_questions_about_teams_and_competitors_are_for_forms_that_have_them(): void
    {
        $this->sizeQuestion(['required' => true]);
        $this->form->update(['ask_competitors' => false]);

        $this->send()->assertSessionHasNoErrors();
    }

    public function test_the_draft_keeps_answers(): void
    {
        $text = $this->ask('text');
        $this->send([$text->id => 'First']);
        $entry = OnlineEntry::sole();
        $this->assertFalse($entry->hasUnsentChanges());

        $this->put(route('manage.my_entries.update', $entry), ['items' => $this->items(), 'answers' => [$text->id => 'Second']])->assertOk();
        $this->assertTrue($entry->fresh()->hasUnsentChanges());

        $this->post(route('manage.my_entries.revert', $entry));
        $this->assertSame([$text->id => 'First'], $entry->refresh()->answers);
        $this->assertFalse($entry->hasUnsentChanges());
    }

    // Prices

    public function test_five_shirts_at_ten_pounds_is_fifty(): void
    {
        $shirts = $this->ask('quantity', ['label' => 'Polo shirts', 'unit_price' => 1000]);

        // the server's total is the one kept, whatever the page says
        $this->send([$shirts->id => 5], 1)->assertSessionHasErrors('total');
        $this->send([$shirts->id => 5], 5000, entry: OnlineEntry::sole())->assertSessionHasNoErrors();

        $revision = OnlineEntry::sole()->latestRevision;
        $this->assertSame(5000, $revision->total);
        $this->assertSame(['Polo shirts', 5, 1000, 5000], array_values(collect($revision->prices[0])->only(['label', 'quantity', 'unit', 'amount'])->all()));
    }

    public function test_fees_choices_and_tick_boxes_add_up(): void
    {
        $this->form->update(['club_price' => 5000, 'team_price' => 2000, 'competitor_price' => 150]);
        $size = $this->sizeQuestion();
        $tick = $this->ask('tick', ['scope' => 'team', 'label' => 'Lunch', 'unit_price' => 799]);

        $items = $this->items([$tick->id => true], [$size->id => 'large'], [$size->id => 'large']);
        $this->send([], 5000 + 2000 + 300 + 799 + 400, $items)->assertSessionHasNoErrors();

        $lines = collect(OnlineEntry::sole()->latestRevision->prices)->pluck('amount', 'label')->all();
        $this->assertEquals(['Club entry' => 5000, 'Team entry' => 2000, 'Competitor entry' => 300, 'Lunch' => 799, 'Shirt size: Large' => 400], $lines);
    }

    public function test_later_changes_leave_whats_been_sent_alone(): void
    {
        $shirts = $this->ask('quantity', ['label' => 'Polo shirts', 'unit_price' => 1000]);
        $this->send([$shirts->id => 2], 2000)->assertSessionHasNoErrors();

        $this->saveQuestion(['type' => 'number', 'label' => 'Shirts'], $shirts)->assertSessionHasErrors('type');
        $this->saveQuestion(['type' => 'quantity', 'scope' => 'team', 'label' => 'Shirts'], $shirts)->assertSessionHasErrors('scope');
        $this->saveQuestion(['type' => 'quantity', 'label' => 'Hoodies', 'unit_price' => '30'], $shirts)->assertSessionHasNoErrors();

        $entry = OnlineEntry::sole();
        $this->assertSame(2000, $entry->latestRevision->total);
        $this->actingAs($this->entrant)->get(route('manage.my_entries.show', $entry))->assertInertia(fn (Assert $page) => $page
            ->where('sent.questions.0.label', 'Polo shirts')->where('sent.prices.0.amount', 2000)
            ->where('form.questions.0.label', 'Hoodies')->where('form.questions.0.unitPrice', 3000));

        // sending again uses the new one, once they've seen it
        $this->send([$shirts->id => 3], 3000, entry: $entry)->assertSessionHasErrors('total');
        $this->send([$shirts->id => 3], 9000, entry: $entry)->assertSessionHasNoErrors();

        // removed questions are kept for what was sent, but not asked
        $this->actingAs($this->organiser)->delete(route('manage.competitions.entry_questions.destroy', [$this->comp, $shirts]));
        $this->assertNotNull($shirts->refresh()->archived_at);
        $this->saveQuestion(['type' => 'quantity', 'label' => 'Back again'], $shirts)->assertNotFound();
        $this->actingAs($this->entrant)->get(route('manage.my_entries.show', $entry))->assertInertia(fn (Assert $page) => $page
            ->where('form.questions', [])->has('sent.questions', 1));
    }

    // Reviewing and ordering

    public function test_a_review_shows_answers_and_what_changed(): void
    {
        $text = $this->ask('text', ['label' => 'Food']);
        $size = $this->sizeQuestion();
        $this->send([$text->id => 'Vegan'], 0, $this->items([], [$size->id => 'small']));
        $this->accept();
        $this->send([$text->id => 'Halal'], 200, $this->items([], [$size->id => 'large']), OnlineEntry::sole())->assertSessionHasNoErrors();

        $this->actingAs($this->organiser)->get(route('manage.competitions.online_entries.show', [$this->comp, OnlineEntry::sole()]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('entryAnswers.changes.0', ['label' => 'Food', 'from' => 'Vegan', 'to' => 'Halal'])
                ->where('items.0.children.0.children.0.state', 'changed')
                ->where('items.0.children.0.children.0.changes.0', ['label' => 'Shirt size', 'from' => 'Small', 'to' => 'Large'])
                ->where('items.0.children.0.children.1.state', null)
                ->where('prices.acceptedTotal', 0)
                ->where('questions', []));
        $this->accept();
        $this->assertSame('accepted', OnlineEntry::sole()->status);
    }

    public function test_order_totals_count_whats_accepted(): void
    {
        $shirts = $this->ask('quantity', ['label' => 'Polo shirts']);
        $food = $this->ask('text', ['scope' => 'competitor', 'label' => 'Food']);
        $size = $this->sizeQuestion();
        $url = route('manage.competitions.online_entries.order_totals', $this->comp);

        $this->send([$shirts->id => 5], 400, $this->items([], [$size->id => 'large', $food->id => '=1+1'], [$size->id => 'large']))->assertSessionHasNoErrors();
        $this->actingAs($this->organiser)->get($url)->assertInertia(fn (Assert $page) => $page->where('waiting', 1)
            ->where('entered.1', ['label' => 'Teams', 'accepted' => 0, 'pending' => 1])
            ->where('questions.0.rows.0', ['answer' => 'Total', 'accepted' => 0, 'pending' => 5, 'who' => null])
            ->where('questions.1.rows.0', ['answer' => '=1+1', 'accepted' => 0, 'pending' => 1, 'who' => 'Sam (A)']));

        $this->accept();
        $this->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('entered', [
                ['label' => 'Clubs', 'accepted' => 1, 'pending' => 0], ['label' => 'Teams', 'accepted' => 1, 'pending' => 0], ['label' => 'Competitors', 'accepted' => 2, 'pending' => 0],
            ])
            ->where('questions.0.rows.0', ['answer' => 'Total', 'accepted' => 5, 'pending' => 0, 'who' => null])
            ->where('questions.1.rows.0', ['answer' => '=1+1', 'accepted' => 1, 'pending' => 0, 'who' => 'Sam (A)'])
            ->where('questions.2.rows.0', ['answer' => 'Large', 'accepted' => 2, 'pending' => 0, 'who' => null]));

        $csv = $this->get("$url.csv")->assertOk()->streamedContent();
        $this->assertStringContainsString("Food,'=1+1,1,0,1,\"Sam (A)\"", $csv);
        $this->assertStringContainsString('"Shirt size",Large,2,0,2,', $csv);
        $this->assertStringContainsString('Entered,Competitors,2,0,2,', $csv);

        // another entry from the same club, and a team added by hand, which isn't theirs
        $second = OnlineEntry::create(['competition' => $this->comp->id, 'draft' => []]);
        $second->accounts()->attach(User::factory()->create(), ['competition' => $this->comp->id]);
        $second->forceFill(['accepted_revision' => OnlineEntry::whereNotNull('accepted_revision')->value('accepted_revision')])->save();
        $club = $this->comp->getClubs()->sole();
        OnlineEntryLink::create(['online_entry' => $second->id, 'item' => 'club-second', 'entity_type' => 'club', 'entity_id' => $club->id]);
        (new CompetitionTeam())->forceFill(['competition' => $this->comp->id, 'team' => 'By hand'])->save();
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('entered.0.accepted', 1)->where('entered.1.accepted', 1));

        $viewer = User::factory()->create();
        $this->comp->addAccount($viewer, ['view']);
        $this->actingAs($viewer)->get($url)->assertForbidden();
        $this->get("$url.csv")->assertForbidden();
    }

    public function test_a_waiting_change_only_has_the_difference_pending(): void
    {
        $shirts = $this->ask('quantity', ['label' => 'Polo shirts']);
        $food = $this->ask('text', ['label' => 'Food']);
        $size = $this->sizeQuestion();
        $totals = fn (callable $check) => $this->actingAs($this->organiser)
            ->get(route('manage.competitions.online_entries.order_totals', $this->comp))->assertInertia($check);

        $this->send([$shirts->id => 5, $food->id => 'Vegan'], 200, $this->items([], [$size->id => 'large']));
        $this->accept();
        $entry = OnlineEntry::sole();
        $this->send([$shirts->id => 3, $food->id => 'Halal'], 0, $this->items([], [$size->id => 'small']), $entry)->assertSessionHasNoErrors();

        $totals(fn (Assert $page) => $page
            ->where('entered.1', ['label' => 'Teams', 'accepted' => 1, 'pending' => 0])
            ->where('questions.0.rows', [['answer' => 'Total', 'accepted' => 5, 'pending' => -2, 'who' => null]])
            ->where('questions.1.rows.0.answer', 'Vegan')->where('questions.1.rows.0.accepted', 1)
            ->where('questions.1.rows.1.answer', 'Halal')->where('questions.1.rows.1.pending', 1)
            ->where('questions.2.rows', [
                ['answer' => 'Small', 'accepted' => 0, 'pending' => 1, 'who' => null], ['answer' => 'Large', 'accepted' => 1, 'pending' => -1, 'who' => null],
            ]));

        // sent back, there's nothing waiting, and what was accepted stands
        $entry->refresh()->update(['status' => 'sent_back']);
        $totals(fn (Assert $page) => $page->where('questions.0.rows.0.accepted', 5)->where('questions.0.rows.0.pending', 0));

        $entry->update(['status' => 'withdrawn']);
        $totals(fn (Assert $page) => $page->where('questions.0.rows.0.pending', -5)->where('entered.2.pending', -2));
    }

    public function test_cells_that_look_like_formulas_are_kept_as_text(): void
    {
        foreach (['=A1', '+1', '-1', '@x', ' =A1', "\t=A1"] as $cell) {
            $this->assertSame("'$cell", Csv::cell($cell));
        }
        $this->assertSame('Bath', Csv::cell('Bath'));
        $this->assertSame(-5, Csv::cell(-5));
    }

    // Keeping answers private, and deleting them

    public function test_answers_stay_out_of_activity_emails_and_errors(): void
    {
        $text = $this->ask('text');
        $this->send([$text->id => 'Secret allergy']);
        $this->accept();
        $entry = OnlineEntry::sole();

        $this->assertStringNotContainsString('Secret', Activity::all()->toJson());
        foreach ([
            new OnlineEntryReceivedMail($entry), new OnlineEntryDecisionMail($entry, 'accepted'),
            new OnlineEntryReminderMail($entry, $this->entrant, ['unsent_week']), new EntriesClosedMail($this->comp),
        ] as $mail) {
            $this->assertStringNotContainsString('Secret', $mail->render());
        }

        try {
            DB::table('online_entries')->insert(['id' => $entry->id, 'competition' => $this->comp->id, 'draft' => 'Secret allergy']);
            $this->fail('Two entries with one id');
        } catch (QueryException $e) {
            $this->assertStringNotContainsString('Secret', $e->getMessage());
        }
    }

    public function test_answers_are_deleted_after_the_period(): void
    {
        $this->form->update(['team_price' => 2000]);
        $food = $this->ask('text');
        $shirts = $this->ask('quantity', ['scope' => 'team', 'unit_price' => 1000]);
        $this->send([$food->id => 'Vegan'], 5000, $this->items([$shirts->id => 3]))->assertSessionHasNoErrors();

        Carbon::setTestNow('2026-12-31 12:00:00');
        $this->artisan('retention:prune')->assertSuccessful();
        $this->assertSame([$food->id => 'Vegan'], OnlineEntry::sole()->answers);

        Carbon::setTestNow('2027-01-01 12:00:00');
        $this->artisan('retention:prune')->assertSuccessful();

        $entry = OnlineEntry::sole();
        $revision = $entry->latestRevision;
        foreach ([$entry, $revision] as $kept) {
            $this->assertNull($kept->answers);
            $this->assertStringNotContainsString('answers"', json_encode($kept->draft ?? $kept->content));
        }
        $this->assertNull($revision->questions);
        $this->assertSame('Sam', $revision->content[0]['children'][0]['children'][0]['name']);
        // the total stays, without saying what was chosen
        $this->assertSame(5000, $revision->total);
        $this->assertSame(['Entry fees' => 2000, 'Extras' => 3000], array_column($revision->prices, 'amount', 'label'));

        $this->actingAs($this->entrant)->get(route('manage.my_entries.show', $entry))->assertOk();
        $this->actingAs($this->organiser)->get(route('manage.competitions.online_entries.show', [$this->comp, $entry]))->assertOk();
    }

    public function test_the_period_can_only_get_shorter_once_something_is_sent(): void
    {
        $save = fn (int $months) => $this->actingAs($this->organiser)->post(route('manage.competitions.entry_form.update', $this->comp), [
            'enabled' => 1, 'closes_at' => '2026-06-20T18:00', 'enters' => 'club', 'ask_competitors' => 1, 'ask_leagues' => 1,
            'contact_email' => 'ask@example.com', 'needs_code' => 0, 'keep_months' => $months, 'team_price' => '25',
        ]);

        $save(25)->assertSessionHasErrors('keep_months');
        $save(12)->assertSessionHasNoErrors();
        $this->assertSame(2500, $this->form->refresh()->team_price);

        $this->send([], 2500)->assertSessionHasNoErrors();
        $save(13)->assertSessionHasErrors('keep_months');
        $save(3)->assertSessionHasNoErrors();
        $this->assertSame('1 October 2026', $this->form->refresh()->answersDeletedOn()->format('j F Y'));
    }

    public function test_the_list_of_who_asked_for_what(): void
    {
        $shirts = $this->ask('quantity', ['label' => 'Polo shirts']);
        $lane = $this->ask('text', ['scope' => 'team', 'label' => 'Lane']);
        $size = $this->sizeQuestion();
        $url = route('manage.competitions.online_entries.people.csv', $this->comp);
        $league = $this->comp->getLeagues()->create(['name' => 'Open']);
        $this->entrant->update(['name' => 'Jo']);

        $items = $this->items([$lane->id => '=4'], [$size->id => 'large'], []);
        $items[0]['children'][0]['leagues'] = [$league->id];
        $items[0]['children'][] = ['id' => 'team-empty-b', 'kind' => 'team', 'name' => 'B', 'leagues' => [$league->id], 'seeds' => [], 'answers' => [], 'children' => []];
        $this->send([$shirts->id => 5], 200, $items)->assertSessionHasNoErrors();

        $lines = fn () => explode("\n", trim($this->actingAs($this->organiser)->get($url)->assertOk()->streamedContent()));
        $this->assertSame([
            "\u{FEFF}Status,Club,Team,Competitor,\"Row for\",Leagues,\"Sent by\",\"Polo shirts\",Lane,\"Shirt size\"",
            'Pending,Bath,,,"Whole entry",,Jo,5,,',
            "Pending,Bath,A,,Team,Open,Jo,,'=4,",
            'Pending,Bath,A,Sam,Competitor,Open,Jo,,,Large',
            'Pending,Bath,A,Alex,Competitor,Open,Jo,,,',
            'Pending,Bath,B,,Team,Open,Jo,,,',
        ], $lines());

        // a change that's waiting doesn't show until it's accepted
        $this->accept();
        $items[0]['children'][0]['children'][0]['answers'] = [$size->id => 'small'];
        $this->send([$shirts->id => 6], 0, $items, OnlineEntry::sole())->assertSessionHasNoErrors();
        $this->assertSame('"Accepted, changes pending",Bath,,,"Whole entry",,Jo,5,,', $lines()[1]);
        $this->assertStringEndsWith('Large', $lines()[3]);

        $viewer = User::factory()->create();
        $this->comp->addAccount($viewer, ['view', 'finance']);
        $this->actingAs($viewer)->get($url)->assertForbidden();
    }
}
