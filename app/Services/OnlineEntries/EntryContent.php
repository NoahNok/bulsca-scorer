<?php

namespace App\Services\OnlineEntries;

use App\Models\Competition;
use App\Models\EntryForm;
use App\Models\EntryFormQuestion;
use App\Services\CompetitionEntries;
use Illuminate\Support\Collection;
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
 * Teams and competitors can also have `answers`, by Question id. Answers for the whole entry are kept beside the
 * list, not in it.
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

    /** How problems and the page's inputs name the entry itself, where an item has its id */
    public const ENTRY = 'entry';

    public const MAX_ITEMS = 500;

    /** What a competitor is called once their name's been taken out */
    public const NAME_REMOVED = 'Name removed';

    /** @var string[] */
    private array $levels;

    /** @var int[] */
    private array $leagueIds;

    /** @var array<string, int[]> speed event ids that take seed times, by the kind of entry they score */
    private array $seedEvents;

    /** @var array<string, Collection<int, EntryFormQuestion>> what's asked, by who it's about */
    private array $questions;

    /** @var array<string, true> ids used so far while cleaning */
    private array $seen = [];

    public function __construct(private EntryForm $form, private Competition $comp)
    {
        $this->levels = self::levelsFor($form);

        // by id, so putting them in another order doesn't look like a change to what's been sent
        $this->questions = $this->questions()->sortBy('id')->groupBy('scope')->all();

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

    /** @return string[] */
    public static function levelsFor(EntryForm $form): array
    {
        $levels = self::LEVELS[$form->enters];

        return $form->enters !== 'individual' && !$form->ask_competitors
            ? array_values(array_diff($levels, ['competitor']))
            : $levels;
    }

    /**
     * What the form asks, in its order. Not Questions about teams or competitors on a form with none.
     *
     * @return Collection<int, EntryFormQuestion>
     */
    public function questions(): Collection
    {
        return $this->form->questions
            ->whereNull('archived_at')
            ->filter(fn (EntryFormQuestion $question) => $question->scope === self::ENTRY || in_array($question->scope, $this->levels))
            ->values();
    }

    /** What it comes to now. See EntryPrices */
    public function prices(array $items, array $answers): array
    {
        return EntryPrices::lines($this->form, $this->questions(), $items, $answers);
    }

    /** Every item in one list, each with its `parent`'s id and before what's in it */
    public static function flatten(array $items, ?string $parent = null): array
    {
        $flat = [];

        foreach ($items as $item) {
            $flat[] = [...$item, 'children' => [], 'parent' => $parent];
            array_push($flat, ...self::flatten($item['children'] ?? [], $item['id']));
        }

        return $flat;
    }

    /** The same items with no answers */
    public static function withoutAnswers(array $items): array
    {
        return array_map(function ($item) {
            unset($item['answers']);

            return [...$item, 'children' => self::withoutAnswers($item['children'] ?? [])];
        }, $items);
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
                ...(($answers = $this->cleanAnswers($item['answers'] ?? [], $kind)) ? ['answers' => $answers] : []),
            ];
        }

        return $cleaned;
    }

    /** @return array<int, mixed> by Question id, with only those that have one */
    public function cleanAnswers(mixed $answers, string $scope = self::ENTRY): array
    {
        $cleaned = [];

        foreach ($this->questions[$scope] ?? [] as $question) {
            $answer = $question->answerType()->clean($question, is_array($answers) ? $answers[$question->id] ?? null : null);

            if ($answer !== null) {
                $cleaned[$question->id] = $answer;
            }
        }

        return $cleaned;
    }

    private function answerProblems(array $answers, string $scope, string $id): array
    {
        $problems = [];

        foreach ($this->questions[$scope] ?? [] as $question) {
            if ($problem = $question->answerType()->problem($question, $answers[$question->id] ?? null)) {
                $problems["$id.answers.{$question->id}"] = $problem;
            }
        }

        return $problems;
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
     * @param  array  $answers  for the whole entry, from cleanAnswers()
     * @return array<string, string>
     */
    public function problems(array $items, array $answers = []): array
    {
        $entryProblems = $this->answerProblems($answers, self::ENTRY, self::ENTRY);

        if ($items === []) {
            return ['items' => $this->levels[0] === 'team' ? 'Add a team.' : 'Add a competitor.', ...$entryProblems];
        }

        // in the page's order, as the first is where it goes to
        return $this->problemsAt($items, 0) + $entryProblems;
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

            $problems += $this->answerProblems($item['answers'] ?? [], $item['kind'], $id);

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
