<?php

namespace App\Services\OnlineEntries;

use App\Models\AbstractClasses\Entity;
use App\Models\Club;
use App\Models\Competition;
use App\Models\CompetitionTeam;
use App\Models\Competitor;
use App\Models\EntryFormQuestion;
use App\Models\DigitalJudge\Violation\ViolationSubmission;
use App\Models\OnlineEntry;
use App\Models\OnlineEntryLink;
use App\Models\Orders\Draw;
use App\Models\Orders\Heat;
use App\Models\SpeedResult;
use App\Services\CompetitionEntries;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * What accepting an Online entry would do to its competition, and doing it. Compares what was last sent with
 * what was last accepted, so only what the Entrant changed is touched, and asks the Organiser (questions())
 * whenever it can't tell: a name that's already there, or something since changed or removed by hand.
 *
 * An entry that's been withdrawn is reviewed as one with nothing in it.
 *
 * Reviews of the same competition should share one Competition, as its clubs, teams and competitors are
 * loaded once on it. It describes things as they were then, so make a new one after accepting.
 */
class EntryReview
{
    /** Answers to questions(), besides the id of an Entity to use */
    public const ADD = 'new';

    public const LEAVE_OUT = 'skip';

    public const KEEP = 'keep';

    public const REPLACE = 'replace';

    /** @var array<string, array> what was sent, flattened with parents before what's in them, by item id */
    private array $new;

    /** @var array<string, array> what was last accepted, the same way */
    private array $base;

    /** @var array<string, array{type: string, id: int}> what each item became */
    private array $links;

    /** @var Collection<int, string> */
    private Collection $leagueNames;

    /** @var Collection<int, string> events that take seed times */
    private Collection $eventNames;

    private bool $hasMissing = false;

    private ?array $questions = null;

    private ?array $removals = null;

    /** @var Collection<int, EntryFormQuestion> as they were asked in what was sent, then in what was accepted */
    private Collection $asked;

    public function __construct(private OnlineEntry $entry, private Competition $comp)
    {
        $this->leagueNames = $comp->getLeagues->pluck('name', 'id');
        $this->eventNames = collect($comp->getSeedableEvents())->pluck('name', 'id');

        $this->asked = collect($entry->latestRevision?->askedQuestions())->union(collect($entry->acceptedRevision?->askedQuestions()));
        $this->base = $this->flatten($entry->acceptedRevision->content ?? []);
        $this->hasMissing = false; // only what's about to be accepted matters
        $this->new = $entry->status === 'withdrawn' ? [] : $this->flatten($entry->latestRevision->content ?? []);

        $this->links = OnlineEntryLink::where('online_entry', $entry->id)->get()
            ->mapWithKeys(fn ($link) => [$link->item => ['type' => $link->entity_type, 'id' => $link->entity_id]])
            ->all();
    }

    /**
     * Items by id, each with its `fields` to compare: name, leagues, and a seed for each event. Leagues and
     * events that are gone from the competition are left out.
     */
    private function flatten(array $items, ?string $parent = null, array $parentLeagues = []): array
    {
        $flat = [];

        foreach ($items as $item) {
            // competitors in a team are in its leagues
            $chosen = $item['kind'] === 'competitor' && $parent !== null ? $parentLeagues : $item['leagues'];
            $leagues = $this->leagueNames->keys()->intersect($chosen)->sort()->values()->all();
            $fields = ['name' => $item['name'], 'leagues' => $leagues];

            foreach ($item['seeds'] as $event => $seed) {
                if ($this->eventNames->has($event)) {
                    $fields["seeds:$event"] = CompetitionEntries::seedToMillis($seed);
                } else {
                    $this->hasMissing = true;
                }
            }

            $this->hasMissing = $this->hasMissing || count($leagues) < count($chosen);

            $flat[$item['id']] = ['id' => $item['id'], 'kind' => $item['kind'], 'parent' => $parent, 'fields' => $fields, 'answers' => $item['answers'] ?? []];
            $flat += $this->flatten($item['children'], $item['id'], $chosen);
        }

        return $flat;
    }

    // Reading it

    /**
     * What was sent, as a tree with what's different from what was last accepted. Anything taken out is there
     * too, marked removed. `state` is null the first time, when everything is new.
     */
    public function items(): array
    {
        $first = $this->base === [];
        $all = $this->new + $this->base;

        $tree = function (?string $parent) use (&$tree, $all, $first) {
            return collect($all)->filter(fn ($item) => $item['parent'] === $parent)->map(function ($item) use ($tree, $first) {
                $id = $item['id'];
                // a team's competitors follow its leagues, so say it once
                $followsTeam = $item['kind'] === 'competitor' && $item['parent'] !== null;
                $changes = collect($this->changes($id))->reject(fn ($_, $field) => $followsTeam && $field === 'leagues');
                $answers = isset($this->base[$id], $this->new[$id]) ? $this->answerChanges($this->base[$id]['answers'], $this->new[$id]['answers']) : [];

                return [
                    'id' => $id,
                    'kind' => $item['kind'],
                    'name' => $item['fields']['name'],
                    'state' => match (true) {
                        !isset($this->new[$id]) => 'removed',
                        $first => null,
                        !isset($this->base[$id]) => 'added',
                        $changes->isNotEmpty(), $answers !== [] => 'changed',
                        default => null,
                    },
                    'leagues' => $followsTeam ? '' : $this->pretty('leagues', $item['fields']['leagues']),
                    'seeds' => collect($item['fields'])->filter(fn ($_, $field) => str_starts_with($field, 'seeds:'))
                        ->map(fn ($seed, $field) => ['event' => $this->label($field), 'seed' => $this->pretty($field, $seed)])->values(),
                    'changes' => $changes->map(fn ($change, $field) => [
                        'label' => $this->label($field),
                        'from' => $this->pretty($field, $change[0]) ?: 'None',
                        'to' => $this->pretty($field, $change[1]) ?: 'None',
                    ])->values()->concat($answers),
                    'answers' => $this->answersInWords($item['answers']),
                    'children' => $tree($id),
                ];
            })->values()->all();
        };

        return $tree(null);
    }

    /**
     * Answers for the whole entry, and what's changed in them since it was last accepted.
     *
     * @return array{given: array<int, array{label: string, value: string}>, changes: array<int, array{label: string, from: string, to: string}>}
     */
    public function answers(): array
    {
        $answers = $this->entry->latestRevision->answers ?? [];
        $accepted = $this->entry->acceptedRevision;

        return [
            'given' => $this->answersInWords($answers),
            'changes' => $accepted && $this->entry->status !== 'withdrawn' ? $this->answerChanges($accepted->answers ?? [], $answers) : [],
        ];
    }

    /** What it came to when it was sent, and when it was last accepted if that's different */
    public function prices(): array
    {
        $sent = $this->entry->latestRevision;
        $accepted = $this->entry->acceptedRevision;

        return [
            'lines' => $sent->prices ?? [],
            'acceptedTotal' => $accepted && $accepted->total !== $sent->total ? $accepted->total : null,
        ];
    }

    private function answersInWords(array $answers): array
    {
        return $this->asked->intersectByKeys($answers)
            ->map(fn (EntryFormQuestion $question, $id) => ['label' => $question->label, 'value' => $question->answerType()->display($question, $answers[$id])])
            ->values()->all();
    }

    private function answerChanges(array $from, array $to): array
    {
        $display = fn (EntryFormQuestion $question, mixed $answer) => $answer === null ? 'None' : $question->answerType()->display($question, $answer);

        return $this->asked
            ->filter(fn ($_, $id) => ($from[$id] ?? null) !== ($to[$id] ?? null))
            ->map(fn (EntryFormQuestion $question, $id) => ['label' => $question->label, 'from' => $display($question, $from[$id] ?? null), 'to' => $display($question, $to[$id] ?? null)])
            ->values()->all();
    }

    /**
     * What the Organiser has to decide before it can be accepted. `same` is the answer that it's the one already
     * there, when there's only one it can be, and nothing else here could be it too.
     *
     * @return array<int, array{key: string, text: string, same: string|null, options: array<int, array{value: string, label: string}>}>
     */
    public function questions(): array
    {
        if ($this->questions !== null) {
            return $this->questions;
        }

        $questions = [];
        $gone = [];

        foreach ($this->new as $id => $item) {
            $kind = $item['kind'];
            $name = $item['fields']['name'];

            if (isset($this->links[$id])) {
                $entity = $this->linked($id);

                if (!$entity) {
                    $gone[$id] = true;
                    // what's in it went with it, and follows the same answer
                    if (!isset($gone[$item['parent']])) {
                        $questions[] = [
                            'key' => $id,
                            'text' => "The $kind $name was accepted before, but has since been removed from the competition.",
                            'options' => [
                                ['value' => self::LEAVE_OUT, 'label' => 'Leave it out'],
                                ['value' => self::ADD, 'label' => 'Add it again'],
                            ],
                        ];
                    }
                    continue;
                }

                foreach ($this->changes($id) as $field => [$from, $to]) {
                    $current = $this->current($entity, $field);

                    if ($current === $from || $current === $to) {
                        continue;
                    }

                    $questions[] = [
                        'key' => "$id:$field",
                        'text' => "{$this->label($field)} for the $kind $name has been changed by hand since it was accepted.",
                        'options' => [
                            ['value' => self::KEEP, 'label' => 'Keep the current one: ' . ($this->pretty($field, $current) ?: 'None')],
                            ['value' => self::REPLACE, 'label' => 'Use what they sent: ' . ($this->pretty($field, $to) ?: 'None')],
                        ],
                    ];
                }
                continue;
            }

            if (isset($gone[$item['parent']])) {
                continue;
            }

            [$usable, $taken] = $this->duplicates($item);

            if ($usable->isEmpty() && $taken->isEmpty()) {
                continue;
            }

            $describe = fn (Entity $entity) => match (true) {
                $entity instanceof Competitor => $entity->name . ($entity->getTeam ? ', in ' . trim($entity->getTeam->getFullname()) : ', with no team'),
                $entity instanceof CompetitionTeam => trim($entity->getFullname()),
                default => $entity->name,
            };

            $questions[] = [
                'key' => $id,
                'same' => $usable->count() === 1 ? (string) $usable->first()->id : null,
                'text' => $usable->isEmpty()
                    ? "Another online entry already added a $kind called $name."
                    : "There's already a $kind called $name in the competition.",
                'options' => [
                    ...$usable->map(fn (Entity $entity) => ['value' => (string) $entity->id, 'label' => "It's the same one. Use {$describe($entity)}"])->all(),
                    ['value' => self::ADD, 'label' => "It's a different $kind. Add it"],
                ],
            ];
        }

        // two of the same name can't both be the one that's there
        $is = fn ($question) => $this->new[$question['key']]['kind'] . $question['same'];
        $counts = collect($questions)->filter(fn ($question) => isset($question['same']))->countBy($is);

        return $this->questions = array_map(
            fn ($question) => [...$question, 'same' => isset($question['same']) && $counts[$is($question)] === 1 ? $question['same'] : null],
            $questions,
        );
    }

    /** Things to know before accepting */
    public function notices(): array
    {
        $notices = [];

        if ($this->hasMissing) {
            $notices[] = "Some leagues or seed times are for leagues or events that aren't in the competition any more, so they're left out.";
        }

        foreach ($this->removals()['blocked'] as $id => $reason) {
            $item = $this->base[$id] ?? null;
            $notices[] = 'The ' . ($item['kind'] ?? 'entry') . ' ' . ($item['fields']['name'] ?? '') . " was taken out of this entry, but stays in the competition because it $reason.";
        }

        return $notices;
    }

    /** Why Accept all would leave it for an Organiser to look at. Empty if it wouldn't */
    public function reasonsToSkip(): array
    {
        $questions = collect($this->questions());
        $isConflict = fn ($question) => str_contains($question['key'], ':');

        return array_values(array_filter([
            $questions->contains(fn ($q) => !$isConflict($q) && !isset($this->links[$q['key']])) ? 'has a name already in the competition' : null,
            $questions->contains(fn ($q) => $isConflict($q) || isset($this->links[$q['key']])) ? 'was changed by hand since it was accepted' : null,
            $this->hasMissing ? "has a league or event that isn't in the competition" : null,
            $this->removals()['blocked'] !== [] ? 'takes out something with results' : null,
        ]));
    }

    /**
     * How many of each kind it adds, less how many it removes. Anything there's a question about counts as added.
     *
     * @return array{club: int, team: int, competitor: int}
     */
    public function growth(): array
    {
        $growth = ['club' => 0, 'team' => 0, 'competitor' => 0];

        foreach ($this->new as $id => $item) {
            $growth[$item['kind']] += $this->linked($id) ? 0 : 1;
        }
        foreach ($this->removals()['remove'] as $entity) {
            $growth[$entity->getMorphClass()]--;
        }

        return $growth;
    }

    /** Whether it adds or removes anything while there are heats or SERC orders, which aren't updated for it */
    public function affectsOrders(): bool
    {
        return ($this->removals()['remove'] !== [] || collect($this->new)->contains(fn ($item) => !$this->linked($item['id'])))
            && self::hasOrders($this->comp);
    }

    public static function hasOrders(Competition $comp): bool
    {
        return Heat::whereIn('speed_event', $comp->getSpeedEvents()->select('id'))->exists()
            || Draw::whereIn('serc', $comp->getSERCs()->select('id'))->exists();
    }

    /**
     * The limits on the Entry form that growing by this much would go over.
     *
     * @param  array{club: int, team: int, competitor: int}  $growth
     * @return string[]
     */
    public static function overLimits(Competition $comp, array $growth): array
    {
        $over = [];

        foreach (['club' => $comp->getClubs, 'team' => $comp->getCompetitionTeams, 'competitor' => $comp->getCompetitors] as $kind => $existing) {
            $limit = $comp->entryForm?->{"{$kind}_limit"};
            $total = $existing->count() + $growth[$kind];

            if ($limit !== null && $growth[$kind] > 0 && $total > $limit) {
                $over[] = "$total " . Str::plural($kind, $total) . ", over your limit of $limit";
            }
        }

        return $over;
    }

    // Accepting it

    /**
     * Puts it in the competition. Call it in a transaction, holding locks on the entry and the competition, and
     * clear the competition's caches (CompetitionEntries::changed) after.
     *
     * @param  array<string, mixed>  $answers  to questions(), by key
     */
    public function accept(array $answers): void
    {
        $this->checkAnswers($answers);
        $entries = new CompetitionEntries($this->comp);

        /** @var array<string, ?Entity> $entities what each item is now, null when it's left out */
        $entities = [];
        $leftOut = [];

        foreach ($this->new as $id => $item) {
            $parent = $item['parent'] !== null ? $entities[$item['parent']] ?? null : null;

            if (isset($leftOut[$item['parent']]) || (isset($this->links[$id]) && ($answers[$id] ?? null) === self::LEAVE_OUT)) {
                $leftOut[$id] = true;
                continue;
            }

            if ($entity = $this->linked($id)) {
                $fields = collect($this->changes($id))
                    ->reject(fn ($_, $field) => ($answers["$id:$field"] ?? null) === self::KEEP)
                    ->map(fn ($change) => $change[1])
                    ->all();
                $moved = isset($this->base[$id]) && $this->base[$id]['parent'] !== $item['parent'];
                $entries->update($entity, $this->attributes($item, $fields, $moved ? $parent : null), $fields['leagues'] ?? null, $this->seeds($fields));
            } elseif (is_numeric($answers[$id] ?? null)) {
                $entity = $this->duplicates($item)[0]->firstWhere('id', (int) $answers[$id]);
                // leagues or seeds they didn't give leave what's there alone
                $entries->update($entity, $this->attributes($item, [], $parent), $item['fields']['leagues'] ?: null, $this->seeds($item['fields']));
            } else {
                $entity = $entries->create(
                    $item['kind'],
                    $this->attributes($item, $item['fields'], $parent),
                    $item['fields']['leagues'],
                    $this->seeds($item['fields']),
                );
            }

            $entities[$id] = $entity;
            OnlineEntryLink::updateOrCreate(
                ['online_entry' => $this->entry->id, 'item' => $id],
                ['entity_type' => $entity->getMorphClass(), 'entity_id' => $entity->id],
            );
        }

        // worked out again, as something may have moved out of what's being removed
        $this->removals = null;
        foreach ($this->removals()['remove'] as $entity) {
            $entries->delete($entity);
        }

        // Anything kept is the Organiser's to look after now
        OnlineEntryLink::where('online_entry', $this->entry->id)->whereNotIn('item', array_keys($this->new))->delete();
    }

    private function checkAnswers(array $answers): void
    {
        $errors = [];
        $used = [];

        foreach ($this->questions() as $question) {
            $answer = $answers[$question['key']] ?? null;
            $allowed = array_column($question['options'], 'value');

            if (!is_scalar($answer) || !in_array((string) $answer, $allowed, true)) {
                $errors["answers.{$question['key']}"] = 'Choose one.';
                continue;
            }

            if (is_numeric($answer)) {
                $entity = $this->new[$question['key']]['kind'] . $answer;
                if (isset($used[$entity])) {
                    $errors["answers.{$question['key']}"] = "You've already chosen this one for another.";
                }
                $used[$entity] = true;
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function attributes(array $item, array $fields, ?Entity $parent): array
    {
        $attributes = [];

        if (isset($fields['name'])) {
            $attributes[$item['kind'] === 'team' ? 'team' : 'name'] = $fields['name'];
        }
        if ($parent) {
            $attributes[$item['kind'] === 'team' ? 'club' : 'team'] = $parent->id;
        }

        return $attributes;
    }

    /** @return array<int, ?string> as CompetitionEntries::saveSeeds takes them */
    private function seeds(array $fields): array
    {
        $seeds = [];

        foreach ($fields as $field => $millis) {
            if (str_starts_with($field, 'seeds:')) {
                $seeds[(int) Str::after($field, ':')] = $millis === null ? null : $this->pretty($field, $millis);
            }
        }

        return $seeds;
    }

    // Working it out

    /**
     * What the Entrant changed about an item since it was accepted.
     *
     * @return array<string, array{0: mixed, 1: mixed}> old and new, by field
     */
    private function changes(string $id): array
    {
        if (!isset($this->base[$id], $this->new[$id])) {
            return [];
        }

        $from = $this->base[$id]['fields'];
        $to = $this->new[$id]['fields'];
        $changes = [];

        foreach (array_keys($from + $to) as $field) {
            if (($from[$field] ?? null) !== ($to[$field] ?? null)) {
                $changes[$field] = [$from[$field] ?? null, $to[$field] ?? null];
            }
        }

        return $changes;
    }

    private function current(Entity $entity, string $field): mixed
    {
        return match ($field) {
            'name' => $entity instanceof CompetitionTeam ? $entity->team : $entity->name,
            'leagues' => $entity->leagues->pluck('id')->sort()->values()->all(),
            default => ($seed = $entity->getSeeds->firstWhere('speed_event', (int) Str::after($field, ':'))) ? (int) $seed->seed : null,
        };
    }

    private function label(string $field): string
    {
        return match ($field) {
            'name' => 'Name',
            'leagues' => 'Leagues',
            default => $this->eventNames[(int) Str::after($field, ':')],
        };
    }

    private function pretty(string $field, mixed $value): string
    {
        return match (true) {
            $value === null => '',
            $field === 'name' => $value,
            $field === 'leagues' => collect($value)->map(fn ($id) => $this->leagueNames[$id])->join(', '),
            default => SpeedResult::prettyTime($value),
        };
    }

    /** What an item became, if it's still there */
    private function linked(string $id): ?Entity
    {
        $link = $this->links[$id] ?? null;

        return $link ? $this->existing($link['type'])->firstWhere('id', $link['id']) : null;
    }

    /** @return Collection<int, Entity> */
    private function existing(string $kind): Collection
    {
        return match ($kind) {
            'club' => $this->comp->getClubs,
            'team' => $this->comp->getCompetitionTeams,
            'competitor' => $this->comp->getCompetitors,
        };
    }

    /**
     * Entities an item may already be, by name. Two entries can share a club, but not a team or competitor.
     *
     * @return array{0: Collection<int, Entity>, 1: Collection<int, Entity>} ones it could use, and ones another entry has
     */
    private function duplicates(array $item): array
    {
        $name = self::normalise($item['fields']['name']);
        $matches = $this->existing($item['kind'])->filter(fn (Entity $entity) => self::normalise($this->current($entity, 'name')) === $name);

        if ($item['kind'] === 'team') {
            // most clubs have an A team, so it's only a match in the same club, or by its full name
            $parent = $this->new[$item['parent']] ?? null;
            $full = $parent ? self::normalise("{$parent['fields']['name']} {$item['fields']['name']}") : $name;
            $club = $parent ? $this->linked($parent['id'])?->id : null;
            $matches = $this->existing('team')->filter(fn (CompetitionTeam $team) => self::normalise(($team->getClub?->name ?? '') . ' ' . $team->team) === $full
                || ($club !== null && $team->club == $club && self::normalise($team->team) === $name));
        }

        $own = collect($this->links)->where('type', $item['kind'])->pluck('id');
        $matches = $matches->reject(fn (Entity $entity) => $own->contains($entity->id))->values();

        if ($item['kind'] === 'club' || $matches->isEmpty()) {
            return [$matches, collect()];
        }

        $taken = OnlineEntryLink::where('entity_type', $item['kind'])->whereIn('entity_id', $matches->pluck('id'))->pluck('entity_id');
        [$taken, $usable] = $matches->partition(fn (Entity $entity) => $taken->contains($entity->id));

        return [$usable->values(), $taken->values()];
    }

    private static function normalise(string $name): string
    {
        return mb_strtolower(Str::squish($name));
    }

    /**
     * What accepting takes out: anything accepted before that isn't in it now. Something with results stays,
     * and so does whatever it's in.
     *
     * @return array{remove: Entity[], blocked: array<string, string>} competitors first, and why each blocked item stays
     */
    private function removals(): array
    {
        if ($this->removals !== null) {
            return $this->removals;
        }

        $leaving = ['competitor' => [], 'team' => [], 'club' => []];
        foreach (array_diff_key($this->links, $this->new) as $id => $link) {
            if ($entity = $this->linked($id)) {
                $leaving[$link['type']][$id] = $entity;
            }
        }

        $ids = fn (array $entities) => array_map(fn (Entity $entity) => $entity->id, $entities);
        $blocked = [];

        foreach ($leaving['competitor'] as $id => $competitor) {
            if (self::hasResults($competitor)) {
                $blocked[$id] = 'has results';
            }
        }

        foreach ($leaving['team'] as $id => $team) {
            $inside = $team->getCompetitors()->get();
            $leavingInside = array_intersect($ids($leaving['competitor']), $inside->pluck('id')->all());

            $reason = match (true) {
                self::hasResults($team), array_intersect_key($leavingInside, $blocked) !== [] => 'has results',
                $inside->count() > count($leavingInside) => "has competitors this entry didn't add",
                default => null,
            };

            if ($reason) {
                $blocked[$id] = $reason;
                // a team that stays keeps everyone in it
                $blocked += array_fill_keys(array_keys($leavingInside), "is in a team that $reason");
            }
        }

        $removedTeams = $ids(array_diff_key($leaving['team'], $blocked));

        foreach ($leaving['club'] as $id => $club) {
            // Shared with another entry, or with teams of its own: it stays, and there's nothing to say about it
            $shared = OnlineEntryLink::where('entity_type', 'club')->where('entity_id', $club->id)->where('online_entry', '!=', $this->entry->id)->exists();

            if ($shared || $club->getTeams()->whereNotIn('id', $removedTeams)->exists() || self::hasResults($club)) {
                unset($leaving['club'][$id]);
            }
        }

        $remove = array_values(array_diff_key($leaving['competitor'] + $leaving['team'] + $leaving['club'], $blocked));

        return $this->removals = ['remove' => $remove, 'blocked' => $blocked];
    }

    /** A recorded Time, Mark, Place or Violation */
    private static function hasResults(Entity $entity): bool
    {
        return $entity->speedResults()->whereNotNull('result')->exists()
            || $entity->sercResults()->whereNotNull('result')->exists()
            || $entity->heats()->whereHas('oofs')->exists()
            || $entity->disqualifications()->exists()
            || $entity->penalties()->exists()
            || ViolationSubmission::whereMorphedTo('entity', $entity)->exists();
    }
}
