<?php

namespace App\Services\OnlineEntries\Questions;

use App\Models\EntryFormQuestion;

/** One of a list, stored as the choice's id so rewording it doesn't change what was picked */
class ChoiceQuestion extends QuestionType
{
    public function clean(EntryFormQuestion $question, mixed $answer): mixed
    {
        return is_string($answer) && $this->choice($question, $answer) ? $answer : null;
    }

    public function fromText(EntryFormQuestion $question, string $text): mixed
    {
        return collect($question->choices)->first(fn ($choice) => mb_strtolower(trim($choice['label'])) === mb_strtolower($text))['id'] ?? null;
    }

    public function problem(EntryFormQuestion $question, mixed $answer): ?string
    {
        return $answer === null && $question->required ? 'Choose one.' : null;
    }

    public function price(EntryFormQuestion $question, mixed $answer): ?array
    {
        $choice = $this->choice($question, $answer);

        return $choice && $choice['price']
            ? ['key' => "question.{$question->id}.{$choice['id']}", 'label' => "{$question->label}: {$choice['label']}", 'quantity' => 1, 'unit' => $choice['price']]
            : null;
    }

    public function display(EntryFormQuestion $question, mixed $answer): string
    {
        return $this->choice($question, $answer)['label'] ?? '';
    }

    public function tally(EntryFormQuestion $question, mixed $answer): ?array
    {
        return ['key' => (string) $answer, 'label' => $this->display($question, $answer), 'count' => 1];
    }

    private function choice(EntryFormQuestion $question, mixed $id): ?array
    {
        return collect($question->choices)->firstWhere('id', $id);
    }
}
