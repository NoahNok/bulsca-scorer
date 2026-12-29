<?php

namespace Tests\Feature\DigitalJudge;

use App\Models\Competition;
use App\Models\CompetitionSpeedEvent;
use App\Models\CompetitionTeam;
use App\Models\EventOOF;
use App\Models\Orders\Heat;
use App\Models\Pool;
use App\Models\SpeedEvent;
use App\Models\SpeedResult;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * A Referee is told which heats' Times and Places disagree before confirming a speed event, by the
 * same check Organisers see on the event's page in Management.
 */
class ConfirmResultsConflictsTest extends TestCase
{
    use RefreshDatabase;

    // How a DNF, DNS or OOT is stored
    private const NO_TIME = 3599000;

    private Competition $comp;

    private CompetitionSpeedEvent $event;

    private User $referee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->comp = new Competition();
        $this->comp->name = 'Speed Champs';
        $this->comp->when = now()->addWeek();
        $this->comp->where = 'Test Pool';
        $this->comp->max_lanes = 4;
        $this->comp->anytimepin = false;
        $this->comp->seed_per_event = false;
        $this->comp->heats_per_event = false;
        $this->comp->save();

        $this->event = $this->speedEvent('Swim & Tow');

        $this->referee = User::factory()->create();
        $this->comp->addOfficial($this->referee, 'referee');
        $this->comp->addAccount($this->referee, ['owner']);
    }

    private function speedEvent(string $name): CompetitionSpeedEvent
    {
        $base = new SpeedEvent();
        $base->name = $name;
        $base->save();

        $event = new CompetitionSpeedEvent();
        $event->event = $base->id;
        $event->competition = $this->comp->id;
        $event->scorable_entity = 'team';
        $event->record = 0;
        $event->save();

        return $event;
    }

    private function pool(string $name): Pool
    {
        $pool = new Pool();
        $pool->competition = $this->comp->id;
        $pool->name = $name;
        $pool->lanes = 4;
        $pool->save();

        return $pool;
    }

    /**
     * @param array<int, array{?int, ?int}> $lanes lane => [result, Place]
     */
    private function heat(int $number, array $lanes, ?Pool $pool = null): void
    {
        foreach ($lanes as $lane => [$time, $place]) {
            $team = new CompetitionTeam();
            $team->competition = $this->comp->id;
            $team->team = "{$number}{$lane}";
            $team->save();

            $row = new Heat();
            $row->speed_event = $this->event->id;
            $row->entity()->associate($team);
            $row->heat = $number;
            $row->lane = $lane;
            $row->pool = $pool?->id;
            $row->save();

            $result = new SpeedResult();
            $result->event = $this->event->id;
            $result->entity()->associate($team);
            $result->result = $time;
            $result->save();

            if ($place !== null) {
                $oof = new EventOOF(['heat_lane' => $row->id, 'event' => $this->event->id]);
                $oof->oof = $place;
                $oof->save();
            }
        }
    }

    private function confirmPage()
    {
        return $this->actingAs($this->referee)
            ->get(route('judge.competition.event.confirm-results', ['competition' => $this->comp->getSlug(), 'event' => $this->event]))
            ->assertOk();
    }

    /** Checks the Referee's page and Management both name exactly these heats. */
    private function assertConflicts(array $heats): void
    {
        $this->confirmPage()->assertInertia(fn (Assert $page) => $page->where('summary.conflicts', $heats));

        $this->actingAs($this->referee)
            ->get($this->appUrl("/comps/{$this->comp->id}/events/speeds/{$this->event->id}"))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('conflicts', fn ($conflicts) => collect($conflicts)->pluck('heat')->all() === $heats));
    }

    public function test_heats_whose_times_and_places_disagree_are_named_and_their_lanes_marked(): void
    {
        $this->heat(1, [1 => [60000, 1], 2 => [61000, 2], 3 => [62000, 3]]);
        $this->heat(2, [1 => [60000, 2], 2 => [61000, 1], 3 => [62000, 3]]);

        $this->assertConflicts(['Heat 2']);

        $this->confirmPage()->assertInertia(fn (Assert $page) => $page
            ->where('heats.data.0.lanes.0.conflict', false)
            ->where('heats.data.1.lanes.0.conflict', true)
            ->where('heats.data.1.lanes.1.conflict', true)
            ->where('heats.data.1.lanes.2.conflict', false));
    }

    public function test_the_summary_covers_heats_that_havent_loaded_yet(): void
    {
        foreach (range(1, 5) as $heat) {
            $this->heat($heat, [1 => [60000, 1], 2 => [61000, 2]]);
        }
        $this->heat(6, [1 => [60000, 2], 2 => [61000, 1]]);

        $this->assertConflicts(['Heat 6']);
    }

    public function test_a_lane_without_a_time_isnt_a_conflict(): void
    {
        $this->heat(1, [1 => [60000, 1], 2 => [null, 2]]);

        $this->assertConflicts([]);
    }

    public function test_equal_times_fit_either_order(): void
    {
        $this->heat(1, [1 => [60000, 2], 2 => [60000, 1], 3 => [61000, 3]]);

        $this->assertConflicts([]);
    }

    public function test_several_lanes_without_a_finishing_time_fit_any_order(): void
    {
        $this->heat(1, [1 => [self::NO_TIME, 3], 2 => [self::NO_TIME, 2], 3 => [60000, 1]]);

        $this->assertConflicts([]);
    }

    public function test_rope_throw_people_counts_are_skipped_but_times_are_still_checked(): void
    {
        $this->event = $this->speedEvent('Rope Throw');
        $this->comp->heats_per_event = true;
        $this->comp->save();

        $this->heat(1, [1 => [2, 3], 2 => [60000, 1], 3 => [61000, 2]]);
        $this->assertConflicts([]);

        $this->heat(2, [1 => [2, 3], 2 => [60000, 2], 3 => [61000, 1]]);
        $this->assertConflicts(['Heat 2']);
    }

    public function test_the_same_heat_number_in_two_pools_is_checked_apart(): void
    {
        $this->comp->use_pools = true;
        $this->comp->save();

        $this->heat(1, [1 => [60000, 1], 2 => [61000, 2]], $this->pool('Main Pool'));
        $this->heat(1, [1 => [60000, 2], 2 => [61000, 1]], $this->pool('Diving Pool'));

        $this->assertConflicts(['Diving Pool · Heat 1']);

        $this->confirmPage()->assertInertia(fn (Assert $page) => $page
            ->where('heats.data.0.lanes.0.conflict', false)
            ->where('heats.data.1.lanes.0.conflict', true));
    }

    public function test_a_referee_can_still_confirm_with_conflicts(): void
    {
        $this->heat(1, [1 => [60000, 2], 2 => [61000, 1]]);

        $this->actingAs($this->referee)
            ->postJson(route('judge.competition.event.confirm-results.store', ['competition' => $this->comp->getSlug(), 'event' => $this->event]), ['check_conf' => true])
            ->assertOk();

        $this->assertTrue((bool) $this->event->fresh()->digitalJudgeConfirmed);
    }
}
