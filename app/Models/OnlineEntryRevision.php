<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * An Online entry as it was sent. Never changed, as sending again makes another, except to
 * take names out of it (OnlineEntry::removeNames()) or delete its answers (deleteAnswers()).
 */
class OnlineEntryRevision extends Model
{
    protected $fillable = ['user', 'content', 'answers', 'questions', 'prices', 'total'];

    protected $casts = ['content' => 'array', 'answers' => 'array', 'questions' => 'array', 'prices' => 'array', 'total' => 'integer'];

    /** @return Collection<int, EntryFormQuestion> as they were asked, by id. None once the answers are deleted */
    public function askedQuestions(): Collection
    {
        return collect($this->questions)->map(EntryFormQuestion::fromSnapshot(...))->keyBy('id');
    }
}
