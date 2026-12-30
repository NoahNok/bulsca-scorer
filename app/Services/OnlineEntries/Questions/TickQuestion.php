<?php

namespace App\Services\OnlineEntries\Questions;

use App\Models\EntryFormQuestion;

class TickQuestion extends QuestionType
{
    public function clean(EntryFormQuestion $question, mixed $answer): mixed
    {
        return in_array($answer, [true, 1, '1', 'true'], true) ?: null;
    }

    public function fromText(EntryFormQuestion $question, string $text): mixed
    {
        return match (true) {
            in_array(mb_strtolower($text), ['yes', 'y', 'true', '1', 'x', '✓', '✔'], true) => true,
            in_array(mb_strtolower($text), ['no', 'n', 'false', '0', '-'], true) => false,
            default => null,
        };
    }

    public function problem(EntryFormQuestion $question, mixed $answer): ?string
    {
        return $answer === null && $question->required ? 'Tick this to send your entry.' : null;
    }

    public function price(EntryFormQuestion $question, mixed $answer): ?array
    {
        return $question->unit_price && $answer === true
            ? ['key' => "question.{$question->id}", 'label' => $question->label, 'quantity' => 1, 'unit' => $question->unit_price]
            : null;
    }

    public function display(EntryFormQuestion $question, mixed $answer): string
    {
        return 'Yes';
    }

    public function tally(EntryFormQuestion $question, mixed $answer): ?array
    {
        return ['key' => 'yes', 'label' => 'Yes', 'count' => 1];
    }
}
