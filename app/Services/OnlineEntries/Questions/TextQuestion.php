<?php

namespace App\Services\OnlineEntries\Questions;

use App\Models\EntryFormQuestion;
use Illuminate\Support\Str;

class TextQuestion extends QuestionType
{
    public const LONGEST = 500;

    public function clean(EntryFormQuestion $question, mixed $answer): mixed
    {
        $text = is_scalar($answer) ? mb_substr(Str::squish((string) $answer), 0, self::LONGEST) : '';

        return $text === '' ? null : $text;
    }
}
