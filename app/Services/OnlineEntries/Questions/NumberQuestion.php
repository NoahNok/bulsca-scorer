<?php

namespace App\Services\OnlineEntries\Questions;

use App\Models\EntryFormQuestion;

class NumberQuestion extends QuestionType
{
    public function clean(EntryFormQuestion $question, mixed $answer): mixed
    {
        $text = is_scalar($answer) ? mb_substr(trim((string) $answer), 0, 30) : '';

        return match (true) {
            $text === '' => null,
            preg_match('/\A-?\d{1,9}(\.\d{1,4})?\z/', $text) === 1 => $text + 0,
            default => $text,
        };
    }

    public function problem(EntryFormQuestion $question, mixed $answer): ?string
    {
        return match (true) {
            $answer === null => parent::problem($question, $answer),
            is_string($answer) => 'Enter a number.',
            default => $this->outOfRange($question, $answer),
        };
    }

    public function tally(EntryFormQuestion $question, mixed $answer): ?array
    {
        return ['key' => 'total', 'label' => 'Total', 'count' => $answer];
    }
}
