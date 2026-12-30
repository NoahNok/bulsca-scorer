<?php

namespace App\Http\Controllers\Manage;

use App\Helpers\CompetitionHeader;
use App\Http\Controllers\Controller;
use App\Http\Requests\Entries\SaveEntryRequest;
use App\Models\AbstractClasses\Entity;
use App\Models\Club;
use App\Models\Competition;
use App\Models\CompetitionTeam;
use App\Models\Competitor;
use App\Models\League;
use App\Models\SpeedResult;
use App\Services\CompetitionEntries;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * A competition's Entries & Leagues page (Svelte, in CompetitionLayout): its clubs, teams and competitors
 * as one tree, and its leagues. Each entry is added, changed or removed on its own from a dialog, so every
 * write here is one entry, answered with back(). Leagues are saved by LeagueController.
 */
class CompetitionEntriesController extends Controller
{
    public function index(Competition $comp)
    {
        $seedable = collect($comp->getSeedableEvents())->pluck('id');

        // An entry as the page lists it: seed times keyed by speed event id, only for events that take them
        $entry = fn (Entity $entity) => [
            'id' => $entity->id,
            'name' => $entity instanceof CompetitionTeam ? $entity->team : $entity->name,
            'leagues' => $entity->leagues->pluck('id'),
            'seeds' => (object) $entity->getSeeds
                ->filter(fn ($seed) => $seedable->contains($seed->speed_event))
                ->mapWithKeys(fn ($seed) => [$seed->speed_event => SpeedResult::prettyTime($seed->seed)])
                ->all(),
        ];

        $team = fn (CompetitionTeam $team) => $entry($team) + [
            'competitors' => $team->getCompetitors->map($entry)->values(),
        ];

        $byName = fn ($query) => $query->orderBy('name');
        $teamRelations = ['leagues', 'getSeeds', 'getCompetitors' => $byName, 'getCompetitors.leagues', 'getCompetitors.getSeeds'];

        return Inertia::render('Manage/Competition/Entries', [
            'competition' => CompetitionHeader::for($comp),
            'leagues' => $comp->getLeagues()->withCount('teams', 'competitors')->orderBy('name')->get()
                ->map(fn (League $league) => [
                    'id' => $league->id,
                    'name' => $league->name,
                    'teams' => $league->teams_count,
                    'competitors' => $league->competitors_count,
                ]),
            'clubs' => $comp->getClubs()->orderBy('name')
                ->with([
                    'getTeams' => fn ($query) => $query->orderBy('team'),
                    'getTeams.leagues', 'getTeams.getSeeds',
                    'getTeams.getCompetitors' => $byName, 'getTeams.getCompetitors.leagues', 'getTeams.getCompetitors.getSeeds',
                ])
                ->get()
                ->map(fn (Club $club) => [
                    'id' => $club->id,
                    'name' => $club->name,
                    'teams' => $club->getTeams->map($team)->values(),
                ]),
            'teams' => $comp->getCompetitionTeams()->whereNull('club')->orderBy('team')->with($teamRelations)->get()->map($team),
            'competitors' => $comp->getCompetitors()->whereNull('team')->orderBy('name')->with('leagues', 'getSeeds')->get()->map($entry),
            // Null until people can enter online
            'onlineEntries' => $comp->entryForm ? [
                'url' => route('manage.competitions.online_entries', $comp),
                'waiting' => $comp->onlineEntries()->needsReview()->count(),
            ] : null,
            // Null for those who can't set it up
            'entryForm' => Gate::allows('access', [$comp, 'admin']) ? [
                'url' => route('manage.competitions.entry_form', $comp),
                'status' => $comp->entryForm?->status() ?? 'off',
            ] : null,
            // Null without access to Heats & Draws, where they regenerate after adding entries
            'heatsUrl' => Gate::allows('access', [$comp, 'heats_and_draws']) ? route('manage.competitions.heats_and_draws', $comp) : null,
            // Null when the competition doesn't use seed times
            'seeds' => $comp->use_seeds ? [
                'perEvent' => (bool) $comp->seed_per_event,
                'events' => collect($comp->getSeedableEvents())->values(),
            ] : null,
        ]);
    }

    public function storeClub(Competition $comp, SaveEntryRequest $request)
    {
        $entries = new CompetitionEntries($comp);
        DB::transaction(fn () => $entries->create('club', ['name' => $request->validated('name')]));
        $entries->changed();

        return back()->with('success', 'Club added');
    }

    public function updateClub(Competition $comp, Club $club, SaveEntryRequest $request)
    {
        $entries = new CompetitionEntries($comp);
        DB::transaction(fn () => $entries->update($club, ['name' => $request->validated('name')]));
        $entries->changed();

        return back()->with('success', 'Club saved');
    }

    public function destroyClub(Competition $comp, Club $club)
    {
        $entries = new CompetitionEntries($comp);
        DB::transaction(fn () => $entries->delete($club));
        $entries->changed();

        return back()->with('success', 'Club removed');
    }

    public function storeTeam(Competition $comp, SaveEntryRequest $request)
    {
        $entries = new CompetitionEntries($comp);
        DB::transaction(fn () => $entries->create('team', $this->teamAttributes($request), ...$this->leaguesAndSeeds($request)));
        $entries->changed();

        return back()->with('success', 'Team added');
    }

    public function updateTeam(Competition $comp, CompetitionTeam $team, SaveEntryRequest $request)
    {
        $entries = new CompetitionEntries($comp);
        DB::transaction(fn () => $entries->update($team, $this->teamAttributes($request), ...$this->leaguesAndSeeds($request)));
        $entries->changed();

        return back()->with('success', 'Team saved');
    }

    public function destroyTeam(Competition $comp, CompetitionTeam $team)
    {
        $entries = new CompetitionEntries($comp);
        DB::transaction(fn () => $entries->delete($team));
        $entries->changed();

        return back()->with('success', 'Team removed');
    }

    public function storeCompetitor(Competition $comp, SaveEntryRequest $request)
    {
        $entries = new CompetitionEntries($comp);
        DB::transaction(fn () => $entries->create('competitor', $this->competitorAttributes($request), ...$this->leaguesAndSeeds($request)));
        $entries->changed();

        return back()->with('success', 'Competitor added');
    }

    public function updateCompetitor(Competition $comp, Competitor $competitor, SaveEntryRequest $request)
    {
        $entries = new CompetitionEntries($comp);
        DB::transaction(fn () => $entries->update($competitor, $this->competitorAttributes($request), ...$this->leaguesAndSeeds($request)));
        $entries->changed();

        return back()->with('success', 'Competitor saved');
    }

    public function destroyCompetitor(Competition $comp, Competitor $competitor)
    {
        $entries = new CompetitionEntries($comp);
        DB::transaction(fn () => $entries->delete($competitor));
        $entries->changed();

        return back()->with('success', 'Competitor removed');
    }

    private function teamAttributes(SaveEntryRequest $request): array
    {
        return ['team' => $request->validated('name'), 'club' => $request->validated('club')];
    }

    private function competitorAttributes(SaveEntryRequest $request): array
    {
        return ['name' => $request->validated('name'), 'team' => $request->validated('team')];
    }

    /**
     * A team's or competitor's leagues and seed times, as CompetitionEntries takes them.
     */
    private function leaguesAndSeeds(SaveEntryRequest $request): array
    {
        return [$request->validated('leagues') ?? [], $request->validated('seeds') ?? []];
    }
}
