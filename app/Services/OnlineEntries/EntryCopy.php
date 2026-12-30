<?php

namespace App\Services\OnlineEntries;

use App\Models\Competition;
use App\Models\CompetitionSpeedEvent;
use App\Models\EntryForm;
use App\Models\EntryFormQuestion;
use App\Models\League;
use App\Models\OnlineEntry;
use App\Models\OnlineEntryRevision;
use Illuminate\Support\Str;

/**
 * A past Online entry as a draft for another competition, and what didn't carry over. It copies what was last
 * sent. The other form can ask for different things, so Leagues are matched by name, seed times by the kind of
 * speed event, and answers only where both forms' Questions came from the same template.
 */
class EntryCopy
{
    /** For the new competition, through EntryContent's rules */
    public readonly array $items;

    public readonly array $answers;

    /** What was left behind, each a line to show whoever's copying it. Never says what an answer was */
    public readonly array $lost;

    /** @var array<int, string> in the past competition, by id */
    private array $leagueNames;

    /** @var array<string, int> the new competition's, by name in small letters */
    private array $leagues;

    /** @var array<int, int> past speed event to new */
    private array $events;

    /** @var array<int, string> past speed events, by id */
    private array $eventNames;

    /** @var array<int, EntryFormQuestion> the new form's Question for each past one's id */
    private array $questions;

    /** @var array<int, EntryFormQuestion> as they were asked */
    private array $asked;

    private array $lostLeagues = [];

    private array $lostEvents = [];

    private array $lostQuestions = [];

    /** @var array<string, true> kinds of item the new form has no place for */
    private array $lostKinds = [];

    private EntryContent $content;

    public function __construct(private OnlineEntry $from, private EntryForm $form, private Competition $comp)
    {
        $this->content = new EntryContent($form, $comp);
        $revision = self::revision($from);

        $this->leagueNames = League::where('competition', $from->competition)->pluck('name', 'id')->all();
        $this->leagues = !$form->ask_leagues ? [] : $comp->getLeagues->mapWithKeys(fn ($league) => [mb_strtolower(trim($league->name)) => $league->id])->all();
        $this->matchEvents();
        $this->matchQuestions($revision);

        $source = $revision->content;
        $names = $this->withoutRemovedNames($source);
        $answers = $this->answers($revision->answers ?? []);

        // a form for clubs, copied from one that wasn't: its teams go in a club to name
        if ($this->content->levels()[0] === 'club' && !array_filter($source, fn ($item) => $item['kind'] === 'club')) {
            $teams = $this->at(1, $names);
            $items = $teams ? [$this->item('club', '', $teams)] : [];
        } else {
            $items = $this->at(0, $names);
        }

        $this->items = $this->content->clean($items) ?: $this->content->blank();
        $this->answers = $this->content->cleanAnswers($answers);
        $this->lost = $this->lostInWords($names !== $source);
    }

    /** Whether there's anything to copy: it's been sent, and isn't only names that were taken out */
    public static function canCopy(OnlineEntry $entry): bool
    {
        $content = self::revision($entry)->content ?? [];

        return $content !== [] && (!$entry->names_removed_at || $content[0]['kind'] !== 'competitor');
    }

    private static function revision(OnlineEntry $entry): ?OnlineEntryRevision
    {
        return $entry->standingRevision();
    }

    /** Competitors whose names were taken out are left out, not copied as "Name removed" */
    private function withoutRemovedNames(array $items): array
    {
        if (!$this->from->names_removed_at) {
            return $items;
        }

        return array_values(array_map(
            fn ($item) => [...$item, 'children' => $this->withoutRemovedNames($item['children'])],
            array_filter($items, fn ($item) => $item['kind'] !== 'competitor'),
        ));
    }

    /**
     * The new form's items at one of its levels, from past items at any. One it has no place for is passed over,
     * and what's in it kept if it can be, so a club's teams can go on a form for teams.
     */
    private function at(int $level, array $items, array $teamLeagues = []): array
    {
        $kind = $this->content->levels()[$level] ?? null;
        $found = [];

        foreach ($items as $item) {
            // competitors in a team have its leagues, which they need if they're now on their own
            $leagues = $item['leagues'] ?: $teamLeagues;

            if ($item['kind'] === $kind) {
                $found[] = $this->item($kind, $item['name'], $this->at($level + 1, $item['children'], $leagues), [
                    'leagues' => $this->leagues($this->content->takesLeagues($level) ? $leagues : $item['leagues']),
                    'seeds' => $this->seeds($item['seeds']),
                    'answers' => $this->answers($item['answers'] ?? []),
                ]);
            } else {
                if (!in_array($item['kind'], $this->content->levels()) || $item['kind'] === 'competitor') {
                    $this->lostKinds[$item['kind']] = true;
                }
                array_push($found, ...$this->at($level, $item['children'], $leagues));
            }
        }

        return $found;
    }

    /** With its own id, as it's a different Online entry */
    private function item(string $kind, string $name, array $children, array $more = []): array
    {
        return ['id' => (string) Str::uuid(), 'kind' => $kind, 'name' => $name, 'leagues' => [], 'seeds' => [], ...$more, 'children' => $children];
    }

    private function leagues(array $ids): array
    {
        $matched = [];

        foreach ($ids as $id) {
            $name = $this->leagueNames[$id] ?? null;
            $league = $name === null ? null : $this->leagues[mb_strtolower(trim($name))] ?? null;

            if ($league) {
                $matched[] = $league;
            } else {
                $this->lostLeagues[$name ?? 'One that was deleted'] = true;
            }
        }

        return $matched;
    }

    private function seeds(array $seeds): array
    {
        $matched = [];

        foreach ($seeds as $event => $seed) {
            if (isset($this->events[$event])) {
                $matched[$this->events[$event]] = $seed;
            } else {
                $this->lostEvents[$this->eventNames[$event] ?? 'An event that was deleted'] = true;
            }
        }

        return $matched;
    }

    private function answers(array $answers): array
    {
        $matched = [];

        foreach ($answers as $id => $answer) {
            $question = $this->questions[$id] ?? null;
            // through its own rules, as a choice may have been taken off this form
            $clean = $question?->answerType()->clean($question, $answer);

            if ($clean !== null) {
                $matched[$question->id] = $clean;
            } elseif (isset($this->asked[$id])) {
                $this->lostQuestions[$this->asked[$id]->label] = true;
            }
        }

        return $matched;
    }

    /** By the kind of speed event and who it scores. One seed time for everything isn't comparable with one per event */
    private function matchEvents(): void
    {
        $past = $this->from->getCompetition;
        $wanted = array_column($this->content->events(), 'id');
        $kindOf = fn (CompetitionSpeedEvent $event) => "{$event->event}.{$event->scorable_entity}";

        $new = $this->comp->getSpeedEvents->whereIn('id', $wanted)->keyBy($kindOf);
        $comparable = (bool) $past->seed_per_event === (bool) $this->comp->seed_per_event;
        $this->events = [];
        $this->eventNames = [];

        foreach ($past->getSpeedEvents as $event) {
            $this->eventNames[$event->id] = $past->seed_per_event ? $event->getName() : 'Seed time';
            $match = $comparable ? $new->pull($kindOf($event)) : null;

            if ($match) {
                $this->events[$event->id] = $match->id;
            }
        }
    }

    private function matchQuestions(OnlineEntryRevision $revision): void
    {
        $this->asked = $revision->askedQuestions()->all();
        $new = $this->content->questions()->whereNotNull('template_key')->keyBy('template_key');

        $this->questions = EntryFormQuestion::whereIn('id', array_keys($this->asked))->whereNotNull('template_key')->pluck('template_key', 'id')
            ->map(fn (string $key, int $id) => $this->matches($new->get($key), $this->asked[$id]))
            ->filter()->all();
    }

    private function matches(?EntryFormQuestion $new, EntryFormQuestion $asked): ?EntryFormQuestion
    {
        return $new && $new->type === $asked->type && $new->scope === $asked->scope ? $new : null;
    }

    private function lostInWords(bool $namesRemoved): array
    {
        $list = fn (array $names) => implode(', ', array_keys($names));

        return array_values(array_filter([
            isset($this->lostKinds['club']) ? "Your club, as this form doesn't ask for one" : null,
            isset($this->lostKinds['team']) ? "Your teams, as this form is for individuals" : null,
            isset($this->lostKinds['competitor']) ? "Your competitors, as this form doesn't have a place for them" : null,
            $namesRemoved ? "Your competitors, as you removed their names" : null,
            $this->lostLeagues ? 'Leagues: ' . $list($this->lostLeagues) : null,
            $this->lostEvents ? 'Seed times: ' . $list($this->lostEvents) : null,
            $this->from->answers_deleted_at ? "Your answers to the Organiser's questions, as they've been deleted" : null,
            $this->lostQuestions ? 'Answers: ' . $list($this->lostQuestions) : null,
        ]));
    }
}
