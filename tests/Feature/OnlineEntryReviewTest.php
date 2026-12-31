<?php

namespace Tests\Feature;

use App\Mail\OnlineEntryDecisionMail;
use App\Models\Activity\Activity;
use App\Models\Club;
use App\Models\Competition;
use App\Models\CompetitionSpeedEvent;
use App\Models\CompetitionTeam;
use App\Models\Competitor;
use App\Models\EntryForm;
use App\Models\Event\Disqualification;
use App\Models\EventOOF;
use App\Models\League;
use App\Models\OnlineEntry;
use App\Models\OnlineEntryLink;
use App\Models\Orders\Heat;
use App\Models\SERC;
use App\Models\SERCJudge;
use App\Models\SERCMarkingPoint;
use App\Models\SERCResult;
use App\Models\SpeedEvent;
use App\Models\SpeedResult;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * An Organiser reviewing Online entries: what accepting, sending back and declining them does.
 */
class OnlineEntryReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $organiser;

    private User $entrant;

    private Competition $comp;

    private EntryForm $form;

    private CompetitionSpeedEvent $event;

    private League $open;

    private League $novice;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->organiser = User::factory()->create();
        $this->entrant = User::factory()->create(['judge_only' => true]);
        $this->comp = new Competition();
        $this->comp->forceFill([
            'name' => 'Entry Champs', 'when' => now()->addMonth(), 'where' => 'Test Pool', 'max_lanes' => 8, 'anytimepin' => false,
            'seed_per_event' => true, 'heats_per_event' => false, 'use_seeds' => true, 'show_competition' => true,
        ])->save();
        $this->comp->addAccount($this->organiser, ['teams']);

        $base = new SpeedEvent();
        $base->forceFill(['name' => 'Swim & Tow'])->save();
        $this->event = new CompetitionSpeedEvent();
        $this->event->forceFill(['competition' => $this->comp->id, 'event' => $base->id, 'scorable_entity' => 'team', 'record' => 0])->save();

        $this->open = $this->comp->getLeagues()->create(['name' => 'Open']);
        $this->novice = $this->comp->getLeagues()->create(['name' => 'Novice']);

        $this->form = new EntryForm();
        $this->form->forceFill(['competition' => $this->comp->id, 'enabled' => true, 'closes_at' => now()->addWeek(), 'enters' => 'club'])->save();
    }

    private function item(string $kind, string $name, array $children = [], array $more = []): array
    {
        return ['id' => "$kind-" . md5($name), 'kind' => $kind, 'name' => $name, 'leagues' => [], 'seeds' => [], 'children' => $children, ...$more];
    }

    /** A club with a team A holding Sam and Alex */
    private function bath(array $team = [], array $competitors = ['Sam', 'Alex'], array $moreTeams = []): array
    {
        return [$this->item('club', 'Bath', [
            $this->item('team', 'A', array_map(fn ($name) => $this->item('competitor', $name), $competitors), [
                'leagues' => [$this->open->id], 'seeds' => [$this->event->id => '01:23.45'], ...$team,
            ]),
            ...$moreTeams,
        ])];
    }

    private function send(array $items, ?OnlineEntry $entry = null, ?User $user = null): OnlineEntry
    {
        if (!$entry) {
            $entry = OnlineEntry::create(['competition' => $this->comp->id, 'draft' => []]);
            $entry->accounts()->attach($user ?? $this->entrant, ['competition' => $this->comp->id]);
        }

        $this->actingAs($user ?? $this->entrant)
            ->post(route('manage.my_entries.send', $entry), ['items' => $items, 'confirmed' => 1])
            ->assertSessionHasNoErrors();

        return $entry->refresh();
    }

    private function decide(OnlineEntry $entry, string $decision = 'accept', array $data = [])
    {
        $entry = OnlineEntry::find($entry->id);

        return $this->actingAs($this->organiser)->post(route("manage.competitions.online_entries.$decision", [$this->comp, $entry]), [
            'revision' => $entry->latestRevision?->id, 'status' => $entry->status, ...$data,
        ]);
    }

    private function page(OnlineEntry $entry): array
    {
        return $this->actingAs($this->organiser)->get(route('manage.competitions.online_entries.show', [$this->comp, $entry]))
            ->assertOk()->viewData('page')['props'];
    }

    private function acceptAll(): array
    {
        $this->actingAs($this->organiser)->post(route('manage.competitions.online_entries.accept_all', $this->comp))->assertRedirect();

        return session('acceptedAll');
    }

    private function team(): CompetitionTeam
    {
        return CompetitionTeam::where('team', 'A')->sole();
    }

    private function giveResult(CompetitionTeam $team): void
    {
        SpeedResult::where('entity_type', 'team')->where('entity_id', $team->id)->sole()->forceFill(['result' => 60000])->save();
    }

    public function test_accepting_adds_everything_to_the_competition(): void
    {
        $entry = $this->send($this->bath());
        $this->assertSame(0, Club::count());

        $props = $this->page($entry);
        $this->assertSame([], $props['questions']);
        $this->assertNull($props['items'][0]['state']);

        $this->decide($entry)->assertSessionHasNoErrors();

        $team = $this->team();
        $this->assertSame('Bath', $team->getClub->name);
        $this->assertSame(['Open'], $team->leagues->pluck('name')->all());
        $this->assertSame(83450, (int) $team->getSeeds->sole()->seed);
        $this->assertSame(1, $team->speedResults()->whereNull('result')->count());
        $this->assertEqualsCanonicalizing(['Sam', 'Alex'], $team->getCompetitors->pluck('name')->all());
        // competitors are in their team's leagues
        $this->assertSame(['Open'], $team->getCompetitors[0]->leagues->pluck('name')->all());

        $this->assertSame('accepted', $entry->refresh()->status);
        $this->assertSame($entry->latestRevision->id, $entry->accepted_revision);
        $this->assertSame(4, OnlineEntryLink::count());
        Mail::assertQueued(OnlineEntryDecisionMail::class, fn ($mail) => $mail->decision === 'accepted' && $mail->hasTo($this->entrant->email));

        // again adds nothing
        $this->decide($entry)->assertSessionHasErrors('revision');
        $this->assertSame(1, CompetitionTeam::count());
    }

    public function test_accepting_teams_and_individuals(): void
    {
        $leagues = ['leagues' => [$this->open->id]];

        $this->form->update(['enters' => 'team']);
        $this->decide($this->send([$this->item('team', 'A', [$this->item('competitor', 'Sam')], $leagues)]))->assertSessionHasNoErrors();
        $this->assertSame($this->team()->id, Competitor::where('name', 'Sam')->sole()->team);
        $this->assertSame(0, Club::count());

        $this->form->update(['enters' => 'individual']);
        $this->decide($this->send([$this->item('competitor', 'Alex', [], $leagues)], user: User::factory()->create()))->assertSessionHasNoErrors();
        $alex = Competitor::where('name', 'Alex')->sole();
        $this->assertNull($alex->team);
        $this->assertSame(['Open'], $alex->leagues->pluck('name')->all());
        $this->assertSame(1, CompetitionTeam::count());
    }

    public function test_only_the_version_on_the_page_can_be_decided_on(): void
    {
        $entry = $this->send($this->bath());
        $seen = $entry->latestRevision->id;
        $this->send($this->bath(['name' => 'B']), $entry);

        foreach (['accept', 'decline', 'send_back'] as $decision) {
            $this->decide($entry, $decision, ['revision' => $seen, 'note' => 'x'])->assertSessionHasErrors('revision');
        }
        $this->assertSame('sent', $entry->refresh()->status);
        $this->assertSame(0, Club::count());
    }

    public function test_who_can_review(): void
    {
        $entry = $this->send($this->bath());
        $other = User::factory()->create();
        $this->comp->addAccount($other, ['results']);

        foreach ([$other, User::factory()->create()] as $user) {
            $this->actingAs($user);
            $this->get(route('manage.competitions.online_entries', $this->comp))->assertForbidden();
            $this->get(route('manage.competitions.online_entries.show', [$this->comp, $entry]))->assertForbidden();
            $this->post(route('manage.competitions.online_entries.accept', [$this->comp, $entry]))->assertForbidden();
        }

        // not through another competition
        $mine = $this->comp->replicate();
        $mine->save();
        $mine->addAccount($other, ['owner']);
        $this->actingAs($other)->get(route('manage.competitions.online_entries.show', [$mine, $entry]))->assertNotFound();
    }

    public function test_drafts_are_counted_but_not_shown(): void
    {
        $entry = OnlineEntry::create(['competition' => $this->comp->id, 'draft' => $this->bath()]);

        $this->actingAs($this->organiser)->get(route('manage.competitions.online_entries', $this->comp))
            ->assertInertia(fn (Assert $page) => $page->has('entries', 0)->where('drafts', 1));
        $this->get(route('manage.competitions.online_entries.show', [$this->comp, $entry]))->assertNotFound();
    }

    public function test_a_change_updates_the_same_entries(): void
    {
        $entry = $this->send($this->bath());
        $this->decide($entry);
        $team = $this->team();

        $new = $this->bath(['leagues' => [$this->novice->id], 'seeds' => []], ['Sam', 'Jo']);
        $this->send($new, $entry);
        // nothing moves until it's accepted
        $this->assertSame(['Open'], $team->fresh()->leagues->pluck('name')->all());

        $items = $this->page($entry)['items'][0]['children'][0];
        $this->assertSame('changed', $items['state']);
        $this->assertSame(
            [['label' => 'Leagues', 'from' => 'Open', 'to' => 'Novice'], ['label' => 'Swim & Tow', 'from' => '01:23.450', 'to' => 'None']],
            $items['changes'],
        );
        $this->assertEquals(['Sam' => null, 'Jo' => 'added', 'Alex' => 'removed'], collect($items['children'])->pluck('state', 'name')->all());

        $this->decide($entry)->assertSessionHasNoErrors();
        $team = $team->fresh();
        $this->assertSame(['Novice'], $team->leagues->pluck('name')->all());
        $this->assertSame(0, $team->getSeeds()->count());
        $this->assertEqualsCanonicalizing(['Sam', 'Jo'], $team->getCompetitors->pluck('name')->all());
        $this->assertSame(['Novice'], $team->getCompetitors->firstWhere('name', 'Sam')->leagues->pluck('name')->all());
    }

    public function test_the_organiser_decides_about_names_already_there(): void
    {
        $club = Club::create(['competition' => $this->comp->id, 'name' => ' bath']);
        $team = CompetitionTeam::create(['competition' => $this->comp->id, 'club' => $club->id, 'team' => 'a']);
        // an A team in another club isn't the same one
        CompetitionTeam::create(['competition' => $this->comp->id, 'club' => Club::create(['competition' => $this->comp->id, 'name' => 'Bristol'])->id, 'team' => 'A']);
        $entry = $this->send($this->bath());

        $questions = $this->page($entry)['questions'];
        $this->assertCount(2, $questions);
        [$clubKey, $teamKey] = array_column($questions, 'key');
        $this->assertSame([(string) $team->id, 'new'], array_column($questions[1]['options'], 'value'));

        $this->decide($entry)->assertSessionHasErrors(["answers.$clubKey", "answers.$teamKey"]);
        $this->decide($entry, 'accept', ['answers' => [$clubKey => '99999', $teamKey => 'new']])->assertSessionHasErrors("answers.$clubKey");
        $this->assertSame(2, Club::count());

        $this->decide($entry, 'accept', ['answers' => [$clubKey => (string) $club->id, $teamKey => (string) $team->id]])->assertSessionHasNoErrors();
        $this->assertSame(2, Club::count());
        $this->assertSame(2, CompetitionTeam::count());
        $this->assertSame(['Open'], $team->fresh()->leagues->pluck('name')->all());
        $this->assertSame(2, $team->getCompetitors()->count());
    }

    public function test_a_duplicate_can_be_added_as_a_different_one(): void
    {
        Competitor::create(['competition' => $this->comp->id, 'name' => 'SAM']);
        $entry = $this->send($this->bath());
        [$question] = $this->page($entry)['questions'];

        $this->decide($entry, 'accept', ['answers' => [$question['key'] => 'new']])->assertSessionHasNoErrors();
        $this->assertSame(2, Competitor::where('name', 'Sam')->count());
    }

    public function test_changes_made_by_hand_are_not_overwritten_silently(): void
    {
        $entry = $this->send($this->bath());
        $this->decide($entry);
        $team = $this->team();
        $team->update(['team' => 'A1']);
        $team->getSeeds()->update(['seed' => 70000]);

        // they only changed the leagues, so the name and seed set by hand stay
        $this->send($this->bath(['leagues' => [$this->novice->id]]), $entry);
        $this->assertSame([], $this->page($entry)['questions']);
        $this->decide($entry)->assertSessionHasNoErrors();
        $this->assertSame('A1', $team->fresh()->team);
        $this->assertSame(70000, (int) $team->getSeeds()->sole()->seed);

        // both changed the seed
        $this->send($this->bath(['leagues' => [$this->novice->id], 'seeds' => [$this->event->id => '01:00.00']]), $entry);
        [$question] = $this->page($entry)['questions'];
        $this->assertStringContainsString('01:10.000', $question['options'][0]['label']);
        $this->assertSame([], $this->acceptAll()['accepted']);
        $this->decide($entry, 'accept', ['answers' => [$question['key'] => 'keep']])->assertSessionHasNoErrors();
        $this->assertSame(70000, (int) $team->getSeeds()->sole()->seed);
    }

    public function test_something_removed_by_hand_is_not_brought_back_silently(): void
    {
        $entry = $this->send($this->bath());
        $this->decide($entry);
        $this->actingAs($this->organiser)->delete(route('manage.competitions.entries.teams.destroy', [$this->comp, $this->team()]));

        $this->send($this->bath([], ['Sam', 'Alex', 'Jo']), $entry);
        $questions = $this->page($entry)['questions'];
        $this->assertCount(1, $questions, 'one question for the team and everyone in it');

        $this->decide($entry, 'accept', ['answers' => [$questions[0]['key'] => 'skip']])->assertSessionHasNoErrors();
        $this->assertSame(0, CompetitionTeam::count());
        $this->assertSame(0, Competitor::count());
    }

    public function test_something_with_results_is_never_removed(): void
    {
        $entry = $this->send($this->bath([], ['Sam'], [$this->item('team', 'B', [], ['leagues' => [$this->open->id]])]));
        $this->decide($entry);
        $this->giveResult($this->team());

        $this->actingAs($this->entrant)->post(route('manage.my_entries.withdraw', $entry));
        $this->assertStringContainsString('A was taken out', $this->page($entry)['notices'][0]);
        $this->decide($entry)->assertSessionHasNoErrors();

        // A stays with who's in it, and its club, but B goes
        $this->assertSame(['A'], CompetitionTeam::pluck('team')->all());
        $this->assertSame(1, Competitor::count());
        $this->assertSame(1, Club::count());
        $this->assertSame('withdrawn', $entry->refresh()->status);
        $this->assertNull($entry->accepted_revision);
        $this->assertFalse($entry->needsReview());
    }

    public function test_a_violation_counts_as_a_result(): void
    {
        $entry = $this->send($this->bath());
        $this->decide($entry);
        $dq = new Disqualification();
        $dq->forceFill(['code' => 99904, 'event_type' => $this->event->getMorphClass(), 'event_id' => $this->event->id, 'entity_type' => 'team', 'entity_id' => $this->team()->id])->save();

        $this->actingAs($this->entrant)->post(route('manage.my_entries.withdraw', $entry));
        $this->decide($entry);
        $this->assertSame(1, CompetitionTeam::count());
    }

    public function test_a_mark_counts_as_a_result(): void
    {
        $entry = $this->send($this->bath());
        $this->decide($entry);
        $serc = new SERC();
        $serc->forceFill(['name' => 'Dry SERC', 'competition' => $this->comp->id, 'scorable_entity' => 'team'])->save();
        $judge = new SERCJudge();
        $judge->forceFill(['name' => 'Judge', 'description' => '', 'serc' => $serc->id])->save();
        $point = new SERCMarkingPoint();
        $point->forceFill(['name' => 'Approach', 'weight' => 1, 'judge' => $judge->id, 'serc' => $serc->id])->save();
        // 0 is a Mark
        (new SERCResult())->forceFill(['marking_point' => $point->id, 'entity_type' => 'team', 'entity_id' => $this->team()->id, 'result' => 0])->save();

        $this->assertStaysWhenWithdrawn($entry);
    }

    public function test_a_place_counts_as_a_result(): void
    {
        $entry = $this->send($this->bath());
        $this->decide($entry);
        $heat = new Heat();
        $heat->forceFill(['speed_event' => $this->event->id, 'heat' => 1, 'lane' => 1, 'entity_type' => 'team', 'entity_id' => $this->team()->id])->save();
        (new EventOOF())->forceFill(['heat_lane' => $heat->id, 'event' => $this->event->id, 'oof' => 1])->save();

        $this->assertStaysWhenWithdrawn($entry);
    }

    private function assertStaysWhenWithdrawn(OnlineEntry $entry): void
    {
        $this->actingAs($this->entrant)->post(route('manage.my_entries.withdraw', $entry));
        $this->assertStringContainsString('A was taken out', $this->page($entry)['notices'][0]);
        $this->decide($entry)->assertSessionHasNoErrors();
        $this->assertSame(1, CompetitionTeam::count());
    }

    public function test_a_withdrawn_entry_leaves_once_accepted(): void
    {
        $entry = $this->send($this->bath());
        $this->decide($entry);
        $this->actingAs($this->entrant)->post(route('manage.my_entries.withdraw', $entry));
        $this->assertSame(1, CompetitionTeam::count());

        $this->decide($entry)->assertSessionHasNoErrors();
        $this->assertSame([0, 0, 0, 0], [Club::count(), CompetitionTeam::count(), Competitor::count(), OnlineEntryLink::count()]);
        Mail::assertQueued(OnlineEntryDecisionMail::class, fn ($mail) => $mail->decision === 'removed');

        // and can come back
        $this->send($this->bath(), $entry);
        $this->decide($entry)->assertSessionHasNoErrors();
        $this->assertSame(1, CompetitionTeam::count());
    }

    public function test_two_entries_can_share_a_club(): void
    {
        $first = $this->send($this->bath());
        $this->decide($first);
        $second = $this->send([$this->item('club', 'Bath', [$this->item('team', 'C', [], ['leagues' => [$this->open->id]])])], null, User::factory()->create());
        [$question] = $this->page($second)['questions'];
        $this->decide($second, 'accept', ['answers' => [$question['key'] => $question['options'][0]['value']]])->assertSessionHasNoErrors();
        $this->assertSame(1, Club::count());

        $this->actingAs($this->entrant)->post(route('manage.my_entries.withdraw', $first));
        $this->decide($first)->assertSessionHasNoErrors();
        $this->assertSame(['C'], CompetitionTeam::pluck('team')->all());
        $this->assertSame(1, Club::count());
    }

    public function test_accept_all_takes_the_clear_ones_and_says_what_it_left(): void
    {
        $this->send($this->bath());
        $this->send([$this->item('club', 'Leeds', [$this->item('team', 'A', [], ['leagues' => [$this->open->id]])])], null, User::factory()->create());
        // the same club twice: only the first is clear by the time it's reached
        $this->send([$this->item('club', 'leeds', [$this->item('team', 'B', [], ['leagues' => [$this->open->id]])])], null, User::factory()->create());

        $result = $this->acceptAll();
        $this->assertCount(2, $result['accepted']);
        $this->assertSame([['title' => 'leeds', 'reasons' => ['has a name already in the competition']]], array_map(
            fn ($skipped) => ['title' => strtolower($skipped['title']), 'reasons' => $skipped['reasons']], $result['skipped'],
        ));
        $this->assertSame(2, Club::count());
        $this->assertSame(1, OnlineEntry::where('status', 'sent')->count());

        $this->assertSame([], $this->acceptAll()['accepted']);
    }

    public function test_accept_all_leaves_leagues_that_are_gone(): void
    {
        $entry = $this->send($this->bath());
        $this->open->delete();

        $this->assertCount(1, $this->acceptAll()['skipped']);
        $this->assertNotEmpty($this->page($entry)['notices']);
        $this->decide($entry)->assertSessionHasNoErrors();
        $this->assertCount(0, $this->team()->leagues);
    }

    public function test_limits_and_heats_only_warn(): void
    {
        $this->form->forceFill(['competitor_limit' => 1, 'team_limit' => 1])->save();
        $entry = $this->send($this->bath());
        $this->assertFalse($this->page($entry)['affectsOrders']);

        $other = CompetitionTeam::create(['competition' => $this->comp->id, 'team' => 'Z']);
        (new Heat())->forceFill(['speed_event' => $this->event->id, 'heat' => 1, 'lane' => 1, 'entity_type' => 'team', 'entity_id' => $other->id])->save();

        $props = $this->page($entry);
        $this->assertSame(['2 teams, over your limit of 1', '2 competitors, over your limit of 1'], $props['overLimits']);
        $this->assertTrue($props['affectsOrders']);
        $this->decide($entry)->assertSessionHasNoErrors();
        $this->assertSame(1, Heat::count());
    }

    public function test_deciding_goes_on_to_the_next_one_waiting(): void
    {
        $entries = [];
        foreach (['A club', 'B club', 'C club'] as $i => $name) {
            $this->travel($i + 1)->minutes();
            $entries[] = $this->send([$this->item('club', $name, [$this->item('team', 'A', more: ['leagues' => [$this->open->id]])])], user: User::factory()->create());
        }
        [$first, $second, $third] = $entries;
        $page = fn (OnlineEntry $entry) => route('manage.competitions.online_entries.show', [$this->comp, $entry]);
        $list = route('manage.competitions.online_entries', $this->comp);

        $this->assertSame(['count' => 2, 'url' => $page($third)], $this->page($second)['waiting']);
        $this->decide($second)->assertRedirect($page($third));
        // back round to one that was skipped
        $this->decide($third, 'decline')->assertRedirect($page($first));
        // one that wasn't waiting to be reviewed
        $this->decide($third, 'send_back', ['note' => 'Sorry'])->assertRedirect($list);
        $this->decide($first, 'send_back', ['note' => 'Who?'])->assertRedirect($list);
        $this->assertSame(['count' => 0, 'url' => null], $this->page($first)['waiting']);
    }

    public function test_it_says_which_questions_have_one_clear_match(): void
    {
        foreach (['Sam', 'Alex', 'Alex', 'Jo'] as $name) {
            Competitor::create(['competition' => $this->comp->id, 'name' => $name]);
        }
        // Alex could be either, and only one Jo can be the one that's there
        $second = $this->item('competitor', 'Jo', more: ['id' => 'competitor-another-jo']);
        $entry = $this->send([$this->item('club', 'Bath', [$this->item('team', 'A', [
            ...array_map(fn ($name) => $this->item('competitor', $name), ['Sam', 'Alex', 'Jo']), $second,
        ], ['leagues' => [$this->open->id]])])]);

        $same = collect($this->page($entry)['questions'])->pluck('same', 'key');
        $this->assertCount(4, $same);
        $this->assertSame([(string) Competitor::where('name', 'Sam')->sole()->id], $same->filter()->values()->all());
    }

    public function test_sending_back_and_declining(): void
    {
        $entry = $this->send($this->bath());
        $this->decide($entry, 'send_back')->assertSessionHasErrors('note');
        $this->decide($entry, 'send_back', ['note' => 'Who is Sam?'])->assertSessionHasNoErrors();
        $this->assertSame(['sent_back', 'Who is Sam?'], [$entry->refresh()->status, $entry->note]);

        $this->send($this->bath(['name' => 'A team']), $entry);
        $this->decide($entry, 'decline')->assertSessionHasNoErrors();
        $this->assertSame('declined', $entry->refresh()->status);

        // a mistake can be undone
        $this->decide($entry, 'send_back', ['note' => 'Sorry'])->assertSessionHasNoErrors();
        $this->assertTrue($entry->refresh()->canEdit());
        $this->assertSame(0, Club::count());
    }

    private function close(): void
    {
        $this->form->forceFill(['closes_at' => now()->subHour()])->save();
        $this->comp->unsetRelations();
    }

    public function test_changes_are_allowed_after_entries_close(): void
    {
        $entry = $this->send($this->bath());
        $this->decide($entry);
        // while entries are open they can already change it
        $this->decide($entry, 'allow_changes')->assertSessionHasErrors('revision');

        $this->close();
        $this->assertFalse($entry->refresh()->canEdit());
        $this->assertTrue($this->page($entry)['entry']['canAllowChanges']);
        $this->decide($entry, 'allow_changes')->assertSessionHasNoErrors();
        $this->decide($entry, 'allow_changes')->assertSessionHasErrors('revision'); // a double click
        Mail::assertQueued(OnlineEntryDecisionMail::class, fn ($mail) => $mail->decision === 'changes_allowed');

        // it stays accepted, and they can send one change
        $entry->refresh();
        $this->assertSame('accepted', $entry->status);
        $this->assertTrue($entry->canEdit() && $entry->canWithdraw());
        $this->send($this->bath(['name' => 'Z']), $entry);
        $this->assertSame('sent', $entry->refresh()->status);
        $this->assertFalse($entry->canEdit());
        $this->assertSame('A', $this->team()->team);
        $this->decide($entry)->assertSessionHasNoErrors();
        $this->assertSame('Z', CompetitionTeam::sole()->team);
        $this->assertFalse($entry->refresh()->canEdit());
    }

    public function test_an_entry_opened_for_changes_can_be_withdrawn(): void
    {
        $entry = $this->send($this->bath());
        $this->decide($entry);
        $this->close();
        $this->decide($entry, 'allow_changes', ['note' => 'Until Friday']);
        $this->actingAs($this->entrant)->get(route('manage.my_entries.show', $entry))
            ->assertInertia(fn (Assert $page) => $page->where('entry.changesAllowed', true)->where('entry.note', 'Until Friday'));

        $this->post(route('manage.my_entries.withdraw', $entry))->assertSessionHasNoErrors();
        $entry->refresh();
        $this->assertSame(['withdrawn', null], [$entry->status, $entry->changes_allowed_at]);
        // still in until that's accepted
        $this->assertSame(1, CompetitionTeam::count());
        $this->decide($entry)->assertSessionHasNoErrors();
        $this->assertSame(0, CompetitionTeam::count());
    }

    public function test_allowing_changes_can_be_stopped(): void
    {
        $entry = $this->send($this->bath());
        $this->decide($entry);
        $this->close();
        $this->decide($entry, 'stop_changes')->assertSessionHasErrors('revision');
        $this->decide($entry, 'allow_changes', ['note' => 'Until Friday']);
        $this->decide($entry, 'stop_changes')->assertSessionHasNoErrors();

        $entry->refresh();
        $this->assertSame(['accepted', null, false], [$entry->status, $entry->note, $entry->canEdit()]);
    }

    public function test_changes_arent_allowed_unless_accepted_or_once_its_over(): void
    {
        $entry = $this->send($this->bath());
        $this->close();
        $this->decide($entry, 'allow_changes')->assertSessionHasErrors('revision');
        $this->decide($entry)->assertSessionHasNoErrors();
        $this->comp->forceFill(['when' => now()->subDays(2)])->save();
        $this->decide($entry, 'allow_changes')->assertSessionHasErrors('revision');
    }

    public function test_declining_a_change_keeps_what_was_accepted(): void
    {
        $entry = $this->send($this->bath());
        $this->decide($entry);
        $this->send($this->bath(['name' => 'Z']), $entry);
        $this->decide($entry, 'decline', ['note' => 'Too late'])->assertSessionHasNoErrors();

        $entry->refresh();
        $this->assertSame('accepted', $entry->status);
        $this->assertSame('A', $entry->draft[0]['children'][0]['name']);
        $this->assertFalse($entry->hasUnsentChanges());
        $this->assertSame('A', $this->team()->team);
    }

    public function test_emails_and_activity_name_nobody(): void
    {
        $entry = $this->send($this->bath());
        $this->decide($entry, 'send_back', ['note' => 'Who is Sam?']);

        foreach (['accepted', 'sent_back', 'changes_allowed', 'declined', 'change_declined', 'removed'] as $decision) {
            $mail = new OnlineEntryDecisionMail($entry->refresh(), $decision);
            $this->assertStringNotContainsString('Sam', $mail->render());
            $this->assertStringContainsString('Entry Champs', $mail->envelope()->subject);
        }
        $this->assertStringNotContainsString('Sam', Activity::where('activity', 'like', 'ONLINE_ENTRY%')->get()->toJson());
    }

    public function test_an_individual_without_a_team_has_a_grouping(): void
    {
        $sam = Competitor::create(['competition' => $this->comp->id, 'name' => 'Sam']);

        $this->assertNull($sam->getGrouping()->team_id);
        $this->assertSame($sam->id, $sam->getGrouping()->competitor_id);
    }

    public function test_the_entries_page_says_how_many_are_waiting(): void
    {
        $this->send($this->bath());

        $this->actingAs($this->organiser)->get(route('manage.competitions.entries', $this->comp))
            ->assertInertia(fn (Assert $page) => $page->where('onlineEntries.waiting', 1)->where('entryForm', null));
    }

    public function test_the_overview_says_how_many_are_waiting(): void
    {
        $this->comp->addAccount($this->organiser, ['view', 'teams']);
        $overview = fn (User $user, mixed $expected) => $this->actingAs($user)->get(route('comps.view', $this->comp))
            ->assertInertia(fn (Assert $page) => $page->where('toReview', $expected));
        $viewer = User::factory()->create();
        $this->comp->addAccount($viewer, ['view', 'finance']);

        $overview($this->organiser, null);
        $entry = $this->send($this->bath());
        $overview($this->organiser, ['count' => 1, 'url' => route('manage.competitions.online_entries', $this->comp)]);
        $overview($viewer, null);

        $this->decide($entry);
        $overview($this->organiser, null);
    }
}
