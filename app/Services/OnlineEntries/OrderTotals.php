<?php

namespace App\Services\OnlineEntries;

use App\Models\Competition;
use App\Models\EntryFormQuestion;
use App\Models\OnlineEntryLink;

/**
 * What everyone in the competition asked for, added up for each Question: shirts by size, meals, social numbers.
 * Only from what's been accepted.
 */
class OrderTotals
{
    /**
     * @return array<int, array{id: int, label: string, scope: string, rows: array<int, array{answer: string, count: int|float|null, who: string|null}>}>
     *                                                                                                                                                    a row is a count, or one written answer and who gave it
     */
    public static function for(Competition $comp): array
    {
        $current = $comp->entryForm?->questions->keyBy('id') ?? collect();
        $totals = [];

        foreach ($comp->onlineEntries()->whereNotNull('accepted_revision')->with('acceptedRevision')->oldest()->get() as $entry) {
            $revision = $entry->acceptedRevision;
            $asked = $revision->askedQuestions();
            $items = EntryContent::flatten($revision->content);
            $names = array_column($items, 'name', 'id');

            $given = [['scope' => 'entry', 'who' => $entry->title(), 'answers' => $revision->answers ?? []]];
            foreach ($items as $item) {
                $parent = $names[$item['parent']] ?? null;
                $given[] = [
                    'scope' => $item['kind'],
                    'who' => $item['kind'] === 'team' ? trim("$parent {$item['name']}") : $item['name'] . ($parent ? " ($parent)" : ''),
                    'answers' => $item['answers'] ?? [],
                ];
            }

            foreach ($given as ['scope' => $scope, 'who' => $who, 'answers' => $answers]) {
                foreach ($answers as $id => $answer) {
                    $question = $asked[$id] ?? null;

                    if (!$question || $question->scope !== $scope) {
                        continue;
                    }

                    // what it's called now, if it's still there
                    $totals[$id] ??= ['id' => $id, 'label' => $current[$id]->label ?? $question->label, 'scope' => $scope, 'rows' => []];
                    $tally = $question->answerType()->tally($question, $answer);

                    if (!$tally) {
                        $totals[$id]['rows'][] = ['answer' => $question->answerType()->display($question, $answer), 'count' => null, 'who' => $who];
                        continue;
                    }

                    $row = &$totals[$id]['rows'][$tally['key']];
                    $row ??= ['answer' => self::choiceLabel($current[$id] ?? null, $tally['key']) ?? $tally['label'], 'count' => 0, 'who' => null];
                    $row['count'] += $tally['count'];
                    unset($row);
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
     * How many clubs, teams and competitors the accepted entries have in the competition, for the kinds the form
     * takes. Two entries can share a club, so it's what they became that's counted.
     *
     * @return array<int, array{label: string, count: int}>
     */
    public static function entered(Competition $comp): array
    {
        $links = OnlineEntryLink::whereIn('online_entry', $comp->onlineEntries()->whereNotNull('accepted_revision')->select('id'))
            ->get()->groupBy('entity_type')->map->pluck('entity_id');

        return collect($comp->entryForm?->levels())->map(fn (string $kind) => [
            'label' => ucfirst($kind) . 's',
            // not any since removed by hand
            'count' => (match ($kind) {
                'club' => $comp->getClubs(),
                'team' => $comp->getCompetitionTeams(),
                'competitor' => $comp->getCompetitors(),
            })->whereIn('id', $links[$kind] ?? [])->count(),
        ])->all();
    }

    private static function choiceLabel(?EntryFormQuestion $question, string $key): ?string
    {
        return collect($question?->choices)->firstWhere('id', $key)['label'] ?? null;
    }
}
