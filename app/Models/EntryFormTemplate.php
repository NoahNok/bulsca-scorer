<?php

namespace App\Models;

use App\Models\Organisation\Organisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * An organisation's copy of an Entry form, to start other competitions' from. It's copied in, not linked, so
 * changing it doesn't change forms already made from it.
 */
class EntryFormTemplate extends Model
{
    /** What's copied. Not when it's open, the day to pay by or the Entry code, which are each competition's own */
    private const SETTINGS = [
        'show_enter', 'enters', 'ask_competitors', 'ask_leagues', 'ask_seeds', 'intro', 'contact_email', 'club_limit', 'team_limit', 'competitor_limit',
        'club_price', 'team_price', 'competitor_price', 'how_to_pay', 'keep_months',
        'remind_unsent', 'remind_sent_back', 'remind_waiting', 'remind_closed', 'remind_payment',
    ];

    private const QUESTION = ['scope', 'type', 'label', 'help', 'required', 'choices', 'unit_price', 'min', 'max', 'template_key'];

    protected $fillable = ['name'];

    protected $casts = ['settings' => 'array', 'questions' => 'array'];

    public function getOrganisation()
    {
        return $this->belongsTo(Organisation::class, 'organisation');
    }

    /** Takes a copy of a form as it is now */
    public function copyFrom(EntryForm $form): void
    {
        DB::transaction(function () use ($form) {
            $questions = $form->questions()->whereNull('archived_at')->get();

            // the form it came from shares the keys, so answers to it can be copied too
            $questions->whereNull('template_key')->each(fn ($question) => $question->update(['template_key' => (string) Str::uuid()]));

            $this->settings = $form->only(self::SETTINGS);
            $this->questions = $questions->map->only(self::QUESTION)->values()->all();
            $this->save();
        });
    }

    /** Makes a competition's form from this, or starts its form again. It mustn't have any Online entries */
    public function copyTo(Competition $comp): void
    {
        DB::transaction(function () use ($comp) {
            $form = $comp->entryForm()->first() ?? new EntryForm();
            $form->forceFill([...array_intersect_key($this->settings, array_flip(self::SETTINGS)), 'competition' => $comp->id])->save();
            $form->questions()->delete();

            foreach ($this->questions as $position => $question) {
                $form->questions()->create([...$question, 'position' => $position + 1]);
            }
        });
    }
}
