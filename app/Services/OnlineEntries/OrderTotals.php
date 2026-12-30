<?php

namespace App\Services\OnlineEntries;

use App\Models\Competition;
use App\Models\EntryFormQuestion;
use App\Models\OnlineEntry;
use App\Models\OnlineEntryLink;
use App\Models\OnlineEntryRevision;

/**
 * What everyone asked for, added up for each Question: shirts by size, meals, social numbers. What's been
 * accepted, and pending: how that would change if everything waiting for review was accepted. An accepted entry
 * with a change waiting only has the difference pending, which can be less than nothing.
 */
class OrderTotals
{
    /**
     * A row is a count, or one written answer and who gave it, which is 1 in either `accepted` or `pending`.
     *
     * @return array<int, array{id: int, label: string, scope: string, rows: array<int, array{answer: string, accepted: int|float, pending: int|float, who: string|null}>}>
     */
    public static function for(Competition $comp): array
    {
        $current = $comp->entryForm?->questions->keyBy('id') ?? collect();
        $totals = [];

        $add = function (array $given, string $column, int $sign = 1) use (&$totals, $current) {
            ['question' => $question, 'answer' => $answer, 'who' => $who] = $given;
            $id = $question->id;
            // what it's called now, if it's still there
            $totals[$id] ??= ['id' => $id, 'label' => $current[$id]->label ?? $question->label, 'scope' => $question->scope, 'rows' => []];
            $tally = $question->answerType()->tally($question, $answer);

            if (!$tally) {
                // a written answer that's being replaced still stands, so it isn't taken off
                if ($sign > 0) {
                    $totals[$id]['rows'][] = [
                        'answer' => $question->answerType()->display($question, $answer),
                        'accepted' => (int) ($column === 'accepted'), 'pending' => (int) ($column === 'pending'), 'who' => $who,
                    ];
                }

                return;
            }

            $row = &$totals[$id]['rows'][$tally['key']];
            $row ??= ['answer' => self::choiceLabel($current[$id] ?? null, $tally['key']) ?? $tally['label'], 'accepted' => 0, 'pending' => 0, 'who' => null];
            $row[$column] = round($row[$column] + $sign * $tally['count'], 4) + 0;
        };

        $entries = $comp->onlineEntries()
            ->where(fn ($query) => $query->whereNotNull('accepted_revision')->orWhere(fn ($query) => $query->needsReview()))
            ->with('acceptedRevision', 'latestRevision')->oldest()->get();

        foreach ($entries as $entry) {
            $accepted = self::answersIn($entry, $entry->acceptedRevision);

            foreach ($accepted as $given) {
                $add($given, 'accepted');
            }

            if (!$entry->needsReview()) {
                continue;
            }

            // accepting a withdrawal takes it all out
            $waiting = $entry->status === 'withdrawn' ? [] : self::answersIn($entry, $entry->latestRevision);

            foreach ($waiting as $key => $given) {
                if (($accepted[$key]['answer'] ?? null) !== $given['answer']) {
                    $add($given, 'pending');
                }
            }
            foreach ($accepted as $key => $given) {
                if (($waiting[$key]['answer'] ?? null) !== $given['answer']) {
                    $add($given, 'pending', -1);
                }
            }
        }

        // in the form's order, with choices in theirs, and anything no longer asked last
        $positions = $current->map(fn (EntryFormQuestion $question) => $question->archived_at ? PHP_INT_MAX : $question->position);

        return collect($totals)
            ->map(function ($total) use ($current) {
                $order = array_flip(array_column($current[$total['id']]->choices ?? [], 'id'));

                return [...$total, 'rows' => collect($total['rows'])->sortBy(fn ($_, $key) => $order[$key] ?? count($order))->values()->all()];
            })
            ->sortBy(fn ($total) => [$positions[$total['id']] ?? PHP_INT_MAX, $total['id']])
            ->values()->all();
    }

    /**
     * Every answer in a version of an entry, by what it's about and the Question.
     *
     * @return array<string, array{question: EntryFormQuestion, answer: mixed, who: string}>
     */
    private static function answersIn(OnlineEntry $entry, ?OnlineEntryRevision $revision): array
    {
        if (!$revision) {
            return [];
        }

        $asked = $revision->askedQuestions();
        $items = EntryContent::flatten($revision->content);
        $names = array_column($items, 'name', 'id');
        $given = [];

        $collect = function (string $id, string $scope, string $who, array $answers) use (&$given, $asked) {
            foreach ($answers as $question => $answer) {
                if (($asked[$question] ?? null)?->scope === $scope) {
                    $given["$id.$question"] = ['question' => $asked[$question], 'answer' => $answer, 'who' => $who];
                }
            }
        };

        $collect(EntryContent::ENTRY, EntryContent::ENTRY, $entry->title(), $revision->answers ?? []);

        foreach ($items as $item) {
            $parent = $names[$item['parent']] ?? null;
            $who = $item['kind'] === 'team' ? trim("$parent {$item['name']}") : $item['name'] . ($parent ? " ($parent)" : '');
            $collect($item['id'], $item['kind'], $who, $item['answers'] ?? []);
        }

        return $given;
    }

    /**
     * How many clubs, teams and competitors online entries have in the competition, and pending, for the kinds the
     * form takes. Accepted entries can share a club, so it's what they became that's counted.
     *
     * @return array<int, array{label: string, accepted: int, pending: int}>
     */
    public static function entered(Competition $comp): array
    {
        $links = OnlineEntryLink::whereIn('online_entry', $comp->onlineEntries()->whereNotNull('accepted_revision')->select('id'))
            ->get()->groupBy('entity_type')->map->pluck('entity_id');
        $growth = $comp->onlineEntries()->needsReview()->with('acceptedRevision', 'latestRevision')->get()
            ->map(fn (OnlineEntry $entry) => (new EntryReview($entry, $comp))->growth());

        return collect($comp->entryForm?->levels())->map(fn (string $kind) => [
            'label' => ucfirst($kind) . 's',
            // not any since removed by hand
            'accepted' => (match ($kind) {
                'club' => $comp->getClubs(),
                'team' => $comp->getCompetitionTeams(),
                'competitor' => $comp->getCompetitors(),
            })->whereIn('id', $links[$kind] ?? [])->count(),
            'pending' => $growth->sum($kind),
        ])->all();
    }

    private static function choiceLabel(?EntryFormQuestion $question, string $key): ?string
    {
        return collect($question?->choices)->firstWhere('id', $key)['label'] ?? null;
    }
}
