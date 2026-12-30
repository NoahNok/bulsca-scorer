<?php

namespace App\Services\OnlineEntries\Questions;

use App\Models\EntryFormQuestion;
use DateTimeImmutable;

class DateQuestion extends QuestionType
{
    public function clean(EntryFormQuestion $question, mixed $answer): mixed
    {
        $text = is_scalar($answer) ? mb_substr(trim((string) $answer), 0, 30) : '';

        return $text === '' ? null : $text;
    }

    public function problem(EntryFormQuestion $question, mixed $answer): ?string
    {
        return $answer !== null && !$this->date($answer) ? 'Enter a date.' : parent::problem($question, $answer);
    }

    public function display(EntryFormQuestion $question, mixed $answer): string
    {
        return $this->date($answer)?->format('j F Y') ?? $answer;
    }

    private function date(string $answer): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $answer);

        // 31 February rolls over to March, so it has to come out as it went in
        return $date && $date->format('Y-m-d') === $answer ? $date : null;
    }
}
