<?php

namespace App\Services\OnlineEntries;

use App\Models\Competition;
use App\Models\EntryFormQuestion;
use App\Models\OnlineEntry;

/**
 * Who asked for what: everyone in a competition's Online entries with their answers, as the rows of a spreadsheet.
 * Answers for a team or the whole entry have rows of their own, so each is there once and a column adds up.
 *
 * What's accepted stands until a change to it is, so an accepted entry is listed as it was accepted.
 */
class PeopleList
{
    /** @return array{headings: string[], rows: array<int, array<int, string>>} */
    public static function for(Competition $comp): array
    {
        $current = $comp->entryForm?->questions->keyBy('id') ?? collect();
        $leagues = $comp->getLeagues()->pluck('name', 'id');
        $questions = [];
        $rows = [];

        foreach ($comp->onlineEntries()->acceptedOrWaiting()->with('acceptedRevision', 'latestRevision', 'accounts')->oldest()->get() as $entry) {
            $revision = $entry->acceptedRevision ?? $entry->latestRevision;
            $asked = $revision->askedQuestions();
            $questions += $asked->all();

            foreach (self::rowsOf($revision->content, $revision->answers ?? [], $asked->pluck('scope')->unique()->all()) as $row) {
                $rows[] = [
                    'entry' => [
                        self::status($entry), $row['club'], $row['team'], $row['competitor'], $row['for'],
                        $leagues->only($row['leagues'])->join(', '), $entry->accounts->pluck('name')->join(', '),
                    ],
                    'answers' => $asked->where('scope', $row['scope'])
                        ->filter(fn (EntryFormQuestion $question) => isset($row['answers'][$question->id]))
                        ->map(fn (EntryFormQuestion $question) => $question->answerType()->display($question, $row['answers'][$question->id]))
                        ->all(),
                ];
            }
        }

        // in the form's order, with anything no longer asked last
        $columns = collect($questions)->sortBy(fn ($question, $id) => [
            ($current[$id] ?? null)?->archived_at === null && isset($current[$id]) ? $current[$id]->position : PHP_INT_MAX, $id,
        ]);

        return [
            'headings' => ['Status', 'Club', 'Team', 'Competitor', 'Row for', 'Leagues', 'Sent by', ...$columns->map(fn ($question, $id) => $current[$id]->label ?? $question->label)->values()],
            'rows' => array_map(fn ($row) => [...$row['entry'], ...$columns->keys()->map(fn ($id) => $row['answers'][$id] ?? '')], $rows),
        ];
    }

    private static function status(OnlineEntry $entry): string
    {
        return match (true) {
            $entry->accepted_revision === null => 'Pending',
            !$entry->needsReview() => 'Accepted',
            $entry->status === 'withdrawn' => 'Accepted, withdrawal pending',
            default => 'Accepted, changes pending',
        };
    }

    /**
     * A row for each competitor, and for each team and the entry itself when they were asked something. A team
     * with nobody in it always has one, so it isn't missed.
     *
     * @param  string[]  $scopes  that have Questions
     */
    private static function rowsOf(array $items, array $answers, array $scopes): array
    {
        $rows = [];

        if (in_array(EntryContent::ENTRY, $scopes, true)) {
            $rows[] = [
                'scope' => EntryContent::ENTRY, 'for' => 'Whole entry', 'club' => $items[0]['kind'] === 'club' ? $items[0]['name'] : '',
                'team' => '', 'competitor' => '', 'leagues' => [], 'answers' => $answers,
            ];
        }

        $visit = function (array $item, array $in) use (&$visit, &$rows, $scopes) {
            // competitors in a team are in its leagues
            $in = [...$in, $item['kind'] => $item['name'], 'leagues' => $item['leagues'] ?: $in['leagues']];

            if ($item['kind'] === 'competitor' || ($item['kind'] === 'team' && ($item['children'] === [] || in_array('team', $scopes, true)))) {
                $rows[] = [...$in, 'scope' => $item['kind'], 'for' => ucfirst($item['kind']), 'answers' => $item['answers'] ?? []];
            }

            foreach ($item['children'] as $child) {
                $visit($child, $in);
            }
        };

        foreach ($items as $item) {
            $visit($item, ['club' => '', 'team' => '', 'competitor' => '', 'leagues' => []]);
        }

        return $rows;
    }
}
