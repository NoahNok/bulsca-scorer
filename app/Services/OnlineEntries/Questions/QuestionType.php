<?php

namespace App\Services\OnlineEntries\Questions;

use App\Models\EntryFormQuestion;

/**
 * What one type of Question accepts, costs and counts as. A new type is a class here, its input in
 * QuestionField.svelte, and its price in questions.ts if it has one.
 */
abstract class QuestionType
{
    /** @var array<string, class-string<self>> */
    public const TYPES = [
        'text' => TextQuestion::class,
        'number' => NumberQuestion::class,
        'choice' => ChoiceQuestion::class,
        'tick' => TickQuestion::class,
        'date' => DateQuestion::class,
        'quantity' => QuantityQuestion::class,
    ];

    /** Whether it can have a price of its own, for each one. A choice's prices are on its choices */
    public const PRICED = ['tick', 'quantity'];

    /** Whether it can have a minimum and maximum */
    public const RANGED = ['number', 'quantity'];

    public static function for(string $type): self
    {
        return new (self::TYPES[$type]);
    }

    /**
     * An answer as it's stored, or null when there isn't one. Something typed that isn't right yet is kept, for
     * problem() to point out.
     */
    abstract public function clean(EntryFormQuestion $question, mixed $answer): mixed;

    /**
     * What this type's own input would send for an answer in a pasted list, which is never empty. Null when it
     * can't be one, or as it is when problem() can say what's wrong.
     */
    public function fromText(EntryFormQuestion $question, string $text): mixed
    {
        return $text;
    }

    /** What's wrong with an answer from clean(), if anything is */
    public function problem(EntryFormQuestion $question, mixed $answer): ?string
    {
        return $answer === null && $question->required ? 'Answer this.' : null;
    }

    /**
     * What an answer costs.
     *
     * @return array{key: string, label: string, quantity: int, unit: int}|null
     */
    public function price(EntryFormQuestion $question, mixed $answer): ?array
    {
        return null;
    }

    /** An answer in words */
    public function display(EntryFormQuestion $question, mixed $answer): string
    {
        return (string) $answer;
    }

    /**
     * How an answer adds to the order totals: under what heading, and how many. Null to list each answer with who
     * gave it.
     *
     * @return array{key: string, label: string, count: int|float}|null
     */
    public function tally(EntryFormQuestion $question, mixed $answer): ?array
    {
        return null;
    }

    protected function outOfRange(EntryFormQuestion $question, int|float $answer): ?string
    {
        return match (true) {
            $question->min !== null && $answer < $question->min => "Enter {$question->min} or more.",
            $question->max !== null && $answer > $question->max => "Enter {$question->max} or fewer.",
            default => null,
        };
    }
}
