<?php

namespace App\Http\Controllers\Landing;

use App\Http\Controllers\Controller;
use App\Models\Championship;
use App\Models\Competition;
use App\Models\Organisation\Organisation;
use Carbon\Carbon;
use App\Services\OnlineEntries\EntryContent;
use Illuminate\Support\Arr;
use Illuminate\Http\Request;

class LandingController extends Controller
{

    /**
     * Every public competition: today's, all upcoming ones, then past ones newest first, 20 a page.
     * Then every Organisation.
     */
    public function explore()
    {
        $visible = fn() => Competition::where('show_competition', true)->with('getOrganisation');

        $live = $visible()->whereDate('when', Carbon::today())->orderBy('name')->get();
        $upcoming = $visible()->whereDate('when', '>', Carbon::today())->orderBy('when')->get();
        $past = $visible()->whereDate('when', '<', Carbon::today())->orderByDesc('when')->simplePaginate(20);
        $orgs = Organisation::orderBy('name')->get();

        return view('landing.explore', compact('live', 'upcoming', 'past', 'orgs'));
    }

    /**
     * The home page: today's competitions and the next few after them, then the last couple of results.
     */
    public function home()
    {
        $visible = fn() => Competition::where('show_competition', true)->with('getOrganisation');

        $live = $visible()->whereDate('when', Carbon::today())->orderBy('name')->get();
        $upcoming = $visible()->whereDate('when', '>', Carbon::today())->orderBy('when')->limit(3)->get();
        $recent = $visible()->where('public_results', true)->whereDate('when', '<', Carbon::today())->orderByDesc('when')->limit(4)->get();

        return view('landing.v2.home', compact('live', 'upcoming', 'recent'));
    }

    /**
     * The catalogue of every v2 component, for reference while building pages. Unlinked and not indexed.
     */
    public function kit()
    {
        return view('landing.v2.kit');
    }

    /**
     * An Organisation's Championships (current ones first) and all its public competitions.
     */
    public function showOrganisation(Organisation $organisation)
    {
        $comps = $organisation->getCompetitions()->where('show_competition', true)->with('getOrganisation')->get();
        $championships = $organisation->championships()->get()
            ->sortBy(fn(Championship $c) => $c->isCurrent() ? 0 : 1, SORT_NUMERIC)->values();

        return view('landing.organisation', [
            'org' => $organisation,
            'championships' => $championships,
            ...$this->splitAtToday($comps),
        ]);
    }

    /**
     * A Championship's public competitions, in date order.
     */
    public function showChampionship(Championship $championship)
    {
        $comps = $championship->competitions()->where('show_competition', true)->with('getOrganisation')->get();

        return view('landing.championship', [
            'championship' => $championship,
            ...$this->splitAtToday($comps),
        ]);
    }

    /**
     * Splits competitions for the fixtures sheet: past ones newest first, today's, and upcoming ones soonest first.
     *
     * @return array{past: \Illuminate\Support\Collection, live: \Illuminate\Support\Collection, upcoming: \Illuminate\Support\Collection}
     */
    private function splitAtToday($comps): array
    {
        return [
            'past' => $comps->filter(fn($c) => $c->when->lt(Carbon::today()))->sortByDesc('when')->values(),
            'live' => $comps->filter(fn($c) => $c->when->isToday())->sortBy('name')->values(),
            'upcoming' => $comps->filter(fn($c) => $c->when->gte(Carbon::tomorrow()))->sortBy('when')->values(),
        ];
    }

    public function showCompetition(Competition $comp)
    {
        return view('landing.competition.overview', ['comp' => $comp]);
    }

    /**
     * How to enter a competition online, from its Entry form. Not found until an Organiser turns it on.
     */
    public function showEnter(Competition $comp)
    {
        $form = $comp->entryForm;

        abort_if($form === null || $form->status() === 'off', 404);

        $individual = $form->enters === 'individual';

        $needs = array_filter([
            $individual ? "Competitors' names" : 'Team names',
            !$individual && $form->ask_competitors ? "competitors' names" : null,
            $form->ask_leagues && $comp->getLeagues()->exists() ? 'leagues' : null,
            $form->ask_seeds && count($comp->getSeedableEvents()) > 0 ? 'seed times' : null,
        ]);

        return view('landing.competition.enter', [
            'comp' => $comp,
            'form' => $form,
            'who' => match ($form->enters) {
                'club' => 'One person for each club',
                'team' => 'One person for each team',
                default => 'Anyone, for themselves or others',
            },
            'needs' => Arr::join($needs, ', ', ' and '),
            'fees' => collect($form->levels())->mapWithKeys(fn ($kind) => ["Each $kind" => $form->{"{$kind}_price"}])->filter(),
            'questions' => (new EntryContent($form, $comp))->questions(),
        ]);
    }

    public function showHeatsAndDraws(Competition $comp)
    {
        return view('landing.competition.heats-draws', ['comp' => $comp]);
    }

    /**
     * A competition's Results tab: what's published, in three groups (Overall: Master sheets; Results sheets;
     * Events), each left out when it has nothing published.
     */
    public function showResults(Competition $comp)
    {
        $released = fn($items) => collect($items)->filter(fn($item) => $comp->hasReleased($item))->values();

        $groups = [
            'overall' => $released($comp->getMasterSchemas)->map(fn($s) => ['id' => $s->id, 'name' => $s->name]),
            'sheets' => $released($comp->getResultSchemas)->map(fn($s) => ['id' => $s->id, 'name' => $s->name]),
            // concat, not getAllEvents(): an Eloquent merge keys by id, so a SERC and a speed event with the same id collide
            'events' => $released($comp->getSpeedEvents->concat($comp->getSERCs))->map(fn($e) => [
                'key' => $e->getType() . '-' . $e->id,
                'id' => $e->id,
                'type' => $e->getType(),
                'name' => $e->getName(),
            ]),
        ];

        $tabs = collect(['overall' => 'Overall Results', 'sheets' => 'League Results', 'events' => 'Events'])
            ->filter(fn($label, $key) => $groups[$key]->isNotEmpty());

        return view('landing.competition.results', [
            'comp' => $comp,
            'tabs' => $tabs,
            'groups' => $groups,
            'leagues' => collect([['id' => 'all', 'name' => 'All Leagues']])
                ->concat($comp->getLeagues->map(fn($l) => ['id' => $l->id, 'name' => $l->name])),
        ]);
    }

    public function search(string $search)
    {
        $dbComps = Competition::selectRaw("*,
            CASE
                WHEN name = ? THEN 3
                WHEN name LIKE ? THEN 2
                WHEN name LIKE ? THEN 1
                ELSE 0
            END as relevance
            ", [$search, "$search%", "%$search%"])
            ->where('name', 'LIKE', "%$search%")
            ->where('show_competition', true)
            ->orderByDesc('relevance')->limit(6)->get();

        $comps = [];
        foreach ($dbComps as $comp) {

            $comps[] = [
                'id' => $comp->id,
                'name' => $comp->name,
                'when' => $comp->when->format('M jS Y'),
                'where' => $comp->where,
                'url' => route('landing.competition', $comp->getSlug())
            ];
        }

        $orgs = Organisation::selectRaw("id, name, logo,
            CASE
                WHEN name = ? THEN 3
                WHEN name LIKE ? THEN 2
                WHEN name LIKE ? THEN 1
                ELSE 0
            END as relevance
            ", [$search, "$search%", "%$search%"])
            ->where('name', 'LIKE', "%$search%")
            ->orderByDesc('relevance')->limit(8)->get();

        foreach ($orgs as $org) {
            $org->logo = $org->getLogo();
            $org['url'] = route('landing.organisation', $org->name);
        }

        $championships = Championship::selectRaw("id, name, organisation_id,
            CASE
                WHEN name = ? THEN 3
                WHEN name LIKE ? THEN 2
                WHEN name LIKE ? THEN 1
                ELSE 0
            END as relevance
            ", [$search, "$search%", "%$search%"])
            ->where('name', 'LIKE', "%$search%")
            ->orderByDesc('relevance')->limit(8)->get();

        foreach ($championships as $champ) {
            $champ['url'] = route('landing.championship', $champ->slug());
        }



        return response()->json(compact('comps', 'orgs', 'championships'));
    }
}
