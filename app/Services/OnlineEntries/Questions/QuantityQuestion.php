<?php

namespace App\Services\OnlineEntries\Questions;

use App\Models\EntryFormQuestion;

/** How many of something, such as polo shirts. None is the same as no answer, so a minimum is only for those who want some */
class QuantityQuestion extends QuestionType
{
    public function clean(EntryFormQuestion $question, mixed $answer): mixed
    {
        $text = is_scalar($answer) ? mb_substr(trim((string) $answer), 0, 30) : '';

        return match (true) {
            $text === '' => null,
            preg_match('/\A\d{1,5}\z/', $text) === 1 => (int) $text ?: null,
            default => $text,
        };
    }

    public function problem(EntryFormQuestion $question, mixed $answer): ?string
    {
        return match (true) {
            $answer === null => parent::problem($question, $answer),
            is_string($answer) => 'Enter a whole number.',
            default => $this->outOfRange($question, $answer),
        };
    }

    public function price(EntryFormQuestion $question, mixed $answer): ?array
    {
        return $question->unit_price && is_int($answer)
            ? ['key' => "question.{$question->id}", 'label' => $question->label, 'quantity' => $answer, 'unit' => $question->unit_price]
            : null;
    }

    public function tally(EntryFormQuestion $question, mixed $answer): ?array
    {
        return ['key' => 'total', 'label' => 'Total', 'count' => $answer];
    }
}
