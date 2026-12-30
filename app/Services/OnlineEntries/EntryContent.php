<?php

namespace App\Services\OnlineEntries;

use App\Models\Competition;
use App\Models\EntryForm;
use App\Services\CompetitionEntries;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * What's in an Online entry, checked against its competition's Entry form. The web form is one way to fill it
 * in; anything else (pasting, CSV) should build the same structure and come through here, so there's one set of
 * rules.
 *
 * It's a list of items, one kind of item at each level (LEVELS):
 *
 *     ['id' => '…', 'kind' => 'team', 'name' => 'A', 'leagues' => [3], 'seeds' => [12 => '01:23.45'], 'children' => […]]
 *
 * An item's id never changes, so a later version can be matched up with what was accepted.
 */
class EntryContent
{
    /** What each kind of form is made of, from the top down */
    private const LEVELS = [
        'club' => ['club', 'team', 'competitor'],
        'team' => ['team', 'competitor'],
        'individual' => ['competitor'],
    ];

    public const MAX_ITEMS = 500;

    /** What a competitor is called once their name's been taken out */
    public const NAME_REMOVED = 'Name removed';

    /** @var string[] */
    private array $levels;

    /** @var int[] */
    private array $leagueIds;

    /** @var array<string, int[]> speed event ids that take seed times, by the kind of entry they score */
    private array $seedEvents;

    /** @var array<string, true> ids used so far while cleaning */
    private array $seen = [];

    public function __construct(private EntryForm $form, private Competition $comp)
    {
        $this->levels = self::LEVELS[$form->enters];

        if ($form->enters !== 'individual' && !$form->ask_competitors) {
            $this->levels = array_values(array_diff($this->levels, ['competitor']));
        }

        $this->leagueIds = $form->ask_leagues ? $comp->getLeagues()->pluck('id')->all() : [];

        $this->seedEvents = [];
        foreach ($this->events() as $event) {
            $this->seedEvents[$event['kind']][] = $event['id'];
        }
    }

    /**
     * Seed times the form asks for: each speed event, and the kind of entry it scores.
     *
     * @return array<int, array{id: int, name: string, kind: string}>
     */
    public function events(): array
    {
        if (!$this->form->ask_seeds) {
            return [];
        }

        $ids = collect($this->comp->getSeedableEvents())->pluck('id');

        return $this->comp->getSpeedEvents->whereIn('id', $ids)->map(fn ($event) => [
            'id' => $event->id,
            'name' => $this->comp->seed_per_event ? $event->getName() : 'Seed time',
            // club, team or competitor, as the kinds of item are
            'kind' => $event->scorable_entity,
        ])->filter(fn ($event) => in_array($event['kind'], $this->levels))->values()->all();
    }

    /** @return string[] */
    public function levels(): array
    {
        return $this->levels;
    }

    /** The leagues the form asks for. Competitors in a team are in its leagues, so only the team is asked */
    public function takesLeagues(int $level): bool
    {
        return $this->leagueIds !== []
            && ($this->levels[$level] === 'team' || ($this->levels[$level] === 'competitor' && $level === 0));
    }

    /** A first item to fill in, with a first team if it's a club */
    public function blank(): array
    {
        $team = in_array('club', $this->levels) ? [$this->item('team')] : [];

        return [$this->item($this->levels[0], $team)];
    }

    /**
     * Only what the form asks for, in the order and types it's always stored in. Half filled in is fine, as
     * drafts are; anything that isn't the right shape is dropped.
     */
    public function clean(mixed $items): array
    {
        $this->seen = [];
        $cleaned = $this->cleanLevel($items, 0);

        // a club form is for one club
        return $this->levels[0] === 'club' ? array_slice($cleaned, 0, 1) : $cleaned;
    }

    /** The same items with no competitors' names. Clubs and teams keep theirs */
    public static function withoutNames(array $items): array
    {
        return array_map(fn ($item) => [
            ...$item,
            'name' => $item['kind'] === 'competitor' ? self::NAME_REMOVED : $item['name'],
            'children' => self::withoutNames($item['children'] ?? []),
        ], $items);
    }

    private function cleanLevel(mixed $items, int $level): array
    {
        if (!is_array($items) || !isset($this->levels[$level])) {
            return [];
        }

        $kind = $this->levels[$level];
        $cleaned = [];

        foreach ($items as $item) {
            $id = is_array($item) ? ($item['id'] ?? null) : null;

            if (!is_string($id) || !preg_match('/\A[A-Za-z0-9-]{8,64}\z/', $id) || isset($this->seen[$id])) {
                continue;
            }

            $this->seen[$id] = true;

            if (count($this->seen) > self::MAX_ITEMS) {
                throw ValidationException::withMessages([
                    'items' => 'That\'s more than ' . self::MAX_ITEMS . ' teams and competitors, the most one entry can have.',
                ]);
            }

            $cleaned[] = [
                'id' => $id,
                'kind' => $kind,
                'name' => $this->text($item['name'] ?? '', 255),
                'leagues' => $this->takesLeagues($level) ? $this->cleanLeagues($item['leagues'] ?? []) : [],
                'seeds' => $this->cleanSeeds($item['seeds'] ?? [], $kind),
                'children' => $this->cleanLevel($item['children'] ?? [], $level + 1),
            ];
        }

        return $cleaned;
    }

    private function cleanLeagues(mixed $leagues): array
    {
        $chosen = collect(is_array($leagues) ? $leagues : [])->filter(fn ($id) => is_numeric($id))->map(fn ($id) => (int) $id);

        return array_values(array_intersect($this->leagueIds, $chosen->all()));
    }

    private function cleanSeeds(mixed $seeds, string $kind): array
    {
        $cleaned = [];

        foreach ($this->seedEvents[$kind] ?? [] as $event) {
            $seed = is_array($seeds) ? $this->text($seeds[$event] ?? '', 20) : '';

            if ($seed !== '') {
                $cleaned[$event] = $seed;
            }
        }

        return $cleaned;
    }

    private function text(mixed $value, int $max): string
    {
        return is_scalar($value) ? mb_substr(Str::squish((string) $value), 0, $max) : '';
    }

    /**
     * What has to be put right before it can be sent, by "id.field" (or "items" for the whole entry).
     *
     * @param  array  $items  from clean()
     * @return array<string, string>
     */
    public function problems(array $items): array
    {
        if ($items === []) {
            return ['items' => $this->levels[0] === 'team' ? 'Add a team.' : 'Add a competitor.'];
        }

        return $this->problemsAt($items, 0);
    }

    private function problemsAt(array $items, int $level): array
    {
        $problems = [];
        $names = [];

        foreach ($items as $item) {
            $id = $item['id'];
            $name = mb_strtolower($item['name']);

            if ($name === '') {
                $problems["$id.name"] = 'Enter a name.';
            } elseif ($item['kind'] === 'team' && in_array($name, $names, true)) {
                // two competitors can share a name, but teams need telling apart
                $problems["$id.name"] = 'Another team has this name.';
            }
            $names[] = $name;

            if ($this->takesLeagues($level) && $item['leagues'] === []) {
                $problems["$id.leagues"] = 'Choose a league.';
            }

            foreach ($item['seeds'] as $event => $seed) {
                if (!preg_match(CompetitionEntries::SEED_FORMAT, $seed)) {
                    $problems["$id.seeds.$event"] = 'Enter a time like 01:23.45, or leave it empty.';
                }
            }

            if ($item['kind'] === 'club' && $item['children'] === []) {
                $problems["$id.children"] = 'Add a team.';
            }

            $problems += $this->problemsAt($item['children'], $level + 1);
        }

        return $problems;
    }

    private function item(string $kind, array $children = []): array
    {
        return ['id' => (string) Str::uuid(), 'kind' => $kind, 'name' => '', 'leagues' => [], 'seeds' => [], 'children' => $children];
    }
}
