<?php

namespace App\Models;

use App\Services\OnlineEntries\Questions\QuestionType;
use Illuminate\Database\Eloquent\Model;

/**
 * Something an Organiser asks for on their Entry form beyond names, Leagues and seed times. What each type
 * accepts, costs and counts as is in its App\Services\OnlineEntries\Questions class.
 */
class EntryFormQuestion extends Model
{
    /** Who it's asked about: the Online entry once, or each team or competitor in it */
    public const SCOPES = ['entry', 'team', 'competitor'];

    /** The most an Entry form can ask at once */
    public const MOST = 50;

    /** What's kept with an Online entry when it's sent */
    private const SNAPSHOT = ['id', 'scope', 'type', 'label', 'choices', 'unit_price'];

    protected $fillable = ['scope', 'type', 'label', 'help', 'required', 'choices', 'unit_price', 'min', 'max', 'position', 'template_key'];

    protected $casts = [
        'required' => 'boolean',
        'choices' => 'array',
        'unit_price' => 'integer',
        'min' => 'integer',
        'max' => 'integer',
        'archived_at' => 'datetime',
    ];

    public function form()
    {
        return $this->belongsTo(EntryForm::class, 'entry_form');
    }

    public function answerType(): QuestionType
    {
        return QuestionType::for($this->type);
    }

    public function snapshot(): array
    {
        return $this->only(self::SNAPSHOT);
    }

    /** One as it was asked, from a revision. Only to read */
    public static function fromSnapshot(array $snapshot): self
    {
        return (new self())->forceFill($snapshot);
    }

    /** For a page that asks it, or shows its answers */
    public function shape(): array
    {
        return [
            'id' => $this->id,
            'scope' => $this->scope,
            'type' => $this->type,
            'label' => $this->label,
            'help' => $this->help,
            'required' => (bool) $this->required,
            'choices' => $this->choices ?? [],
            'unitPrice' => $this->unit_price,
            'min' => $this->min,
            'max' => $this->max,
        ];
    }
}
