<?php

namespace App\Services\OnlineEntries;

use App\Models\EntryForm;
use App\Models\EntryFormQuestion;
use Illuminate\Support\Collection;

/**
 * What an Online entry costs, in pence: a line for each thing with a price, and the total. Worked out when it's
 * sent and kept with it, so later prices don't change it. questions.ts does the same for the running total on
 * the page, which has to agree before it can be sent.
 */
class EntryPrices
{
    /** Lines about entering, rather than for answers */
    public const FEE = 'fee';

    public const EXTRA = 'extra';

    /**
     * @param  Collection<int, EntryFormQuestion>  $questions
     * @return array<int, array{key: string, kind: string, label: string, quantity: int, unit: int, amount: int}>
     */
    public static function lines(EntryForm $form, Collection $questions, array $items, array $answers): array
    {
        $lines = [];
        $add = function (string $kind, array $line) use (&$lines) {
            $quantity = ($lines[$line['key']]['quantity'] ?? 0) + $line['quantity'];
            $lines[$line['key']] = [
                'key' => $line['key'], 'kind' => $kind, 'label' => $line['label'],
                'quantity' => $quantity, 'unit' => $line['unit'], 'amount' => $quantity * $line['unit'],
            ];
        };

        $answered = ['entry' => [$answers], 'team' => [], 'competitor' => []];

        foreach (EntryContent::flatten($items) as $item) {
            if ($price = $form->{"{$item['kind']}_price"}) {
                $add(self::FEE, ['key' => "fee.{$item['kind']}", 'label' => ucfirst($item['kind']) . ' entry', 'quantity' => 1, 'unit' => $price]);
            }
            $answered[$item['kind']][] = $item['answers'] ?? [];
        }

        foreach ($questions as $question) {
            foreach ($answered[$question->scope] as $given) {
                $answer = $given[$question->id] ?? null;

                if ($answer !== null && ($line = $question->answerType()->price($question, $answer))) {
                    $add(self::EXTRA, $line);
                }
            }
        }

        return array_values($lines);
    }

    public static function total(array $lines): int
    {
        return array_sum(array_column($lines, 'amount'));
    }

    /** The same total without saying what was chosen, for once the answers are deleted */
    public static function merged(array $lines): array
    {
        return collect([self::FEE => 'Entry fees', self::EXTRA => 'Extras'])
            ->map(function (string $label, string $kind) use ($lines) {
                $amount = self::total(array_filter($lines, fn ($line) => $line['kind'] === $kind));

                return ['key' => $kind, 'kind' => $kind, 'label' => $label, 'quantity' => 1, 'unit' => $amount, 'amount' => $amount];
            })
            ->filter(fn ($line) => $line['amount'] > 0)
            ->values()->all();
    }
}
