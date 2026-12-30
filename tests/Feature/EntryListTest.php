<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\CompetitionSpeedEvent;
use App\Models\EntryForm;
use App\Models\EntryFormQuestion;
use App\Models\League;
use App\Models\OnlineEntry;
use App\Models\SpeedEvent;
use App\Models\User;
use App\Services\OnlineEntries\EntryContent;
use App\Services\OnlineEntries\EntryList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Filling in an Online entry from a pasted list or CSV: reading it, matching its columns, and what's wrong by row.
 */
class EntryListTest extends TestCase
{
    use RefreshDatabase;

    private User $entrant;

    private Competition $comp;

    private EntryForm $form;

    private OnlineEntry $entry;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-01 12:00:00');
        Mail::fake();

        $this->entrant = User::factory()->create(['judge_only' => true]);
        $this->comp = new Competition();
        $this->comp->forceFill([
            'name' => 'Entry Champs', 'when' => '2026-07-01', 'where' => 'Test Pool', 'max_lanes' => 8, 'anytimepin' => false,
            'seed_per_event' => true, 'heats_per_event' => false, 'use_seeds' => true, 'show_competition' => false,
        ])->save();
        $this->form = new EntryForm();
        $this->form->forceFill(['competition' => $this->comp->id, 'enabled' => true, 'closes_at' => '2026-06-20 17:00:00', 'enters' => 'club'])->save();
        $this->entry = $this->entryFor($this->entrant);
    }

    private function entryFor(User $user): OnlineEntry
    {
        $entry = OnlineEntry::create(['competition' => $this->comp->id, 'draft' => []]);
        $entry->accounts()->attach($user, ['competition' => $this->comp->id]);

        return $entry;
    }

    private function league(string $name): int
    {
        $league = new League();
        $league->forceFill(['competition' => $this->comp->id, 'name' => $name])->save();

        return $league->id;
    }

    private function event(string $name): int
    {
        $event = new SpeedEvent();
        $event->forceFill(['name' => $name])->save();
        $speed = new CompetitionSpeedEvent();
        $speed->forceFill(['competition' => $this->comp->id, 'event' => $event->id, 'scorable_entity' => 'competitor', 'record' => 0])->save();

        return $speed->id;
    }

    private function ask(string $type, string $label, array $more = []): EntryFormQuestion
    {
        return $this->form->questions()->create(['scope' => 'competitor', 'type' => $type, 'label' => $label, 'position' => EntryFormQuestion::count() + 1, ...$more])->refresh();
    }

    private function item(string $kind, string $name, array $children = [], array $more = []): array
    {
        return ['id' => "$kind-" . md5($name), 'kind' => $kind, 'name' => $name, 'leagues' => [], 'seeds' => [], ...$more, 'children' => $children];
    }

    private function post_(string $text, array $more = [])
    {
        return $this->actingAs($this->entrant)->postJson(route('manage.my_entries.read_list', $this->entry), ['text' => $text, 'items' => [], ...$more]);
    }

    private function read(string $text, array $more = []): array
    {
        return $this->post_($text, $more)->assertOk()->json();
    }

    /** As "A: Sam, Alex" for each team */
    private function teams(array $items): array
    {
        $teams = ($items[0]['kind'] ?? null) === 'club' ? $items[0]['children'] : $items;

        return array_map(fn ($team) => $team['name'] . ': ' . implode(', ', array_column($team['children'], 'name')), $teams);
    }

    private function withoutIds(array $items): array
    {
        return array_map(fn ($item) => [...$item, 'id' => null, 'children' => $this->withoutIds($item['children'])], $items);
    }

    private function send(OnlineEntry $entry, User $user, array $items, int $total): void
    {
        $this->actingAs($user)->post(route('manage.my_entries.send', $entry), ['items' => $items, 'answers' => [], 'total' => $total, 'confirmed' => 1])
            ->assertSessionHasNoErrors();
    }

    public function test_a_pasted_list_gives_the_same_entry_as_typing_it(): void
    {
        [$open, $masters] = [$this->league('Open'), $this->league('Masters, over 30')];
        $carry = $this->event('Manikin Carry');
        $this->form->update(['team_price' => 2000]);
        $size = $this->ask('choice', 'Shirt', ['choices' => [['id' => 's', 'label' => 'Small', 'price' => null], ['id' => 'l', 'label' => 'Large', 'price' => 200]]]);
        $social = $this->ask('tick', 'Social', ['unit_price' => 500]);
        $born = $this->ask('date', 'Joined');
        $meals = $this->ask('quantity', 'Meals', ['unit_price' => 700]);

        $list = implode("\r\n", [
            "Club\tTeam\tFirst name\tLast name\tLeague\tManikin Carry\tShirt\tSocial\tJoined\tMeals",
            "Bath\tA\tSam\tSmith\tOpen\t01:23.45\tlarge\tYes\t5/6/2020\t2",
            "\t\tAlex\tJones\t\t\tSmall\tno\t2021-01-31\t",
            '',
            "Bath\tB\tJo  \tBrown\tMasters, over 30\t\t\t\t\t",
        ]);
        $read = $this->read($list);
        $this->assertSame([], $read['problems']);
        $this->assertSame(['team' => 2, 'competitor' => 3], $read['made']);
        $this->assertTrue($read['header']);

        $typed = [$this->item('club', 'Bath', [
            $this->item('team', 'A', [
                $this->item('competitor', 'Sam Smith', [], ['seeds' => [$carry => '01:23.45'], 'answers' => [$size->id => 'l', $social->id => true, $born->id => '2020-06-05', $meals->id => '2']]),
                $this->item('competitor', 'Alex Jones', [], ['answers' => [$size->id => 's', $social->id => false, $born->id => '2021-01-31']]),
            ], ['leagues' => [$open]]),
            $this->item('team', 'B', [$this->item('competitor', 'Jo Brown')], ['leagues' => [$masters]]),
        ])];

        $other = User::factory()->create();
        $second = $this->entryFor($other);
        $this->send($this->entry, $this->entrant, $read['items'], 6100);
        $this->send($second, $other, $typed, 6100);

        [$pasted, $byHand] = [$this->entry->latestRevision()->first(), $second->latestRevision()->first()];
        $this->assertSame($this->withoutIds($byHand->content), $this->withoutIds($pasted->content));
        $this->assertSame($byHand->prices, $pasted->prices);
    }

    public function test_nothing_is_saved_and_its_only_their_own(): void
    {
        $this->read("Team,Name\nA,Sam");
        $this->assertSame([], $this->entry->refresh()->draft);

        $this->actingAs(User::factory()->create())->postJson(route('manage.my_entries.read_list', $this->entry), ['text' => 'A,Sam'])->assertNotFound();
        $this->form->update(['closes_at' => now()->subHour()]);
        $this->post_("Team,Name\nA,Sam")->assertForbidden();
    }

    public function test_quotes_semicolons_and_line_breaks(): void
    {
        $this->assertSame(['A: Smith, Sam', 'B: Two Lines'], $this->teams($this->read("\u{FEFF}Team;Name\n\"A\";\"Smith, Sam\"\nB;\"Two\nLines\"")['items']));
        // a first cell that's empty
        $this->assertSame([['row' => 1, 'message' => "There's no team on this row, or above it."]], $this->read("\tSam\nA\tAlex", ['header' => false])['problems']);
    }

    public function test_columns_are_matched_by_whoever_pastes_it(): void
    {
        $list = "Sam,A\nAlex,A";
        // no headings, so it guesses the team is first
        $read = $this->read($list);
        $this->assertSame([false, ['name.team', 'name.competitor']], [$read['header'], array_column($read['columns'], 'field')]);
        $this->assertSame(['Sam', 'Alex'], $read['columns'][0]['sample']);

        $read = $this->read($list, ['columns' => ['name.competitor', 'name.team']]);
        $this->assertSame(['A: Sam, Alex'], $this->teams($read['items']));
        // the first row can be headings it doesn't know
        $this->assertSame(['A: Alex'], $this->teams($this->read($list, ['header' => true, 'columns' => ['name.competitor', 'name.team']])['items']));
        // one it doesn't have
        $this->assertSame([null, 'name.team'], array_column($this->read($list, ['columns' => ['answers.999', 'name.team']])['columns'], 'field'));
    }

    public function test_problems_are_shown_against_their_row(): void
    {
        $this->league('Open');
        $this->event('Manikin Carry');
        $this->ask('choice', 'Shirt', ['required' => true, 'choices' => [['id' => 's', 'label' => 'Small', 'price' => null]]]);
        $this->ask('tick', 'Social');

        $read = $this->read(implode("\n", [
            'Team,Name,League,Manikin Carry,Shirt,Social',
            ',Nobody,,,,',
            'A,Sam,Juniors,fast,Small,maybe',
            '',
            'B,Alex,Open,,Huge,',
            'B,,Open,,Small,',
            'B,Jo,open,,,',
        ]));

        $this->assertEqualsCanonicalizing([
            [2, "There's no team on this row, or above it."],
            [3, 'Leagues: “Juniors” isn\'t one this form has.'],
            [3, 'Social: “maybe” isn\'t one this form has.'],
            [3, 'Manikin Carry: Enter a time like 01:23.45, or leave it empty.'],
            [5, 'Shirt: “Huge” isn\'t one this form has.'],
            [6, "There's no competitor name."],
            [7, 'Shirt: Choose one.'],
        ], array_map(array_values(...), $read['problems']));
        $this->assertSame([2, 3, 3, 3, 5, 6, 7], array_column($read['problems'], 'row'));
    }

    public function test_a_teams_details_that_disagree(): void
    {
        [$open] = [$this->league('Open'), $this->league('Masters')];
        $read = $this->read("Club,Team,Name,League\nBath,A,Sam,Open\nBristol,a,Alex,Masters");

        $this->assertSame([$open], $read['items'][0]['children'][0]['leagues']);
        $this->assertSame([
            [3, 'This form is for one club, so everyone is in Bath.'],
            [3, 'Leagues: this is different from an earlier row for A, which was used.'],
        ], array_map(array_values(...), $read['problems']));
    }

    public function test_adding_to_or_replacing_whats_there(): void
    {
        $current = [$this->item('club', 'Bath', [
            $this->item('team', 'A', [$this->item('competitor', 'Sam'), $this->item('competitor', 'Alex')]),
            $this->item('team', ''),
        ])];
        $list = "Team,Name\na,sam\nA,Jo\nB,Kit";

        // Sam is already there, and the empty team goes
        $added = $this->read($list, ['items' => $current])['items'];
        $this->assertSame(['a: sam, Alex, Jo', 'B: Kit'], $this->teams($added));

        $replaced = $this->read($list, ['items' => $current, 'replace' => true])['items'];
        $this->assertSame(['a: sam, Jo', 'B: Kit'], $this->teams($replaced));
        $this->assertSame('Bath', $replaced[0]['name']);

        // the same ones as before, so an Organiser sees what changed
        foreach ([$added, $replaced] as $items) {
            $this->assertSame($current[0]['id'], $items[0]['id']);
            $this->assertSame($current[0]['children'][0]['id'], $items[0]['children'][0]['id']);
            $this->assertSame($current[0]['children'][0]['children'][0]['id'], $items[0]['children'][0]['children'][0]['id']);
        }

        // two with one name are two people
        $this->assertSame(['A: Sam, Sam'], $this->teams($this->read("Team,Name\nA,Sam\nA,Sam")['items']));
    }

    public function test_other_kinds_of_form(): void
    {
        $this->form->update(['enters' => 'team', 'ask_competitors' => false]);
        $read = $this->read("Team\nA\nB\nA");
        $this->assertSame(['A: ', 'B: ', 'A: '], $this->teams($read['items']));
        $this->assertSame([['row' => 4, 'message' => 'Another team has this name.']], $read['problems']);

        $this->form->update(['enters' => 'individual', 'ask_competitors' => true]);
        $league = $this->league('Open');
        $read = $this->read("Name,League\nSam,Open\n,Open");
        $this->assertSame(['Sam', [$league]], [$read['items'][0]['name'], $read['items'][0]['leagues']]);
        $this->assertSame([['row' => 3, 'message' => "There's no competitor name."]], $read['problems']);
    }

    public function test_the_size_limits_apply(): void
    {
        $rows = fn (int $count) => "Team,Name\n" . implode("\n", array_map(fn ($i) => "A,Person $i", range(1, $count)));

        // with the club and the team
        $this->post_($rows(EntryContent::MAX_ITEMS - 2))->assertOk();
        $this->post_($rows(EntryContent::MAX_ITEMS - 1))->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->post_(str_repeat('a', EntryList::LONGEST + 1))->assertUnprocessable()->assertJsonValidationErrors('text');
        $this->post_(" \n ")->assertUnprocessable()->assertJsonValidationErrors('text');
        $this->assertSame(255, mb_strlen($this->read("Team,Name\nA," . str_repeat('é', 300))['items'][0]['children'][0]['children'][0]['name']));
    }

    public function test_odd_input_doesnt_break_it(): void
    {
        foreach (["\"unclosed,Sam\nA,B", ",,,\n,,", "\xEF\xBB\xBF", 'Team', "Team,Name", str_repeat(',', 200) . "\nA"] as $text) {
            $this->assertSame(0, $this->read($text, ['columns' => null])['made']['competitor'] ?? 0, $text);
        }
        $this->post_('A,B', ['columns' => [['x'], 5], 'items' => 'nonsense', 'header' => 'x'])->assertOk();
    }
}
