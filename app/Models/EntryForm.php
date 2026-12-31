<?php

namespace App\Models;

use App\Services\OnlineEntries\EntryContent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What an Organiser asks for when people enter their competition online: who enters, what they fill in, when
 * it's open and whether it needs an Entry code. See "Online entries" in GLOSSARY.md.
 */
class EntryForm extends Model
{
    /** Who sends an Online entry: a contact for a club or team, or people entering themselves */
    public const ENTERS = ['club', 'team', 'individual'];

    /** Opening and closing times are UK times to everyone, wherever the server or the browser is */
    public const TIMEZONE = 'Europe/London';

    /** An Entry code, once it's in capitals */
    public const CODE_FORMAT = '/^[A-Z0-9]{4,20}$/';

    /** Generated codes leave out characters that look alike: 0/O and 1/I/L */
    private const CODE_CHARACTERS = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    /** How long answers are kept after the competition, in months */
    public const KEEP_MONTHS = [1, 24];

    protected $guarded = ['id', 'competition'];

    protected $attributes = [
        'enabled' => false,
        'show_enter' => true,
        'enters' => 'club',
        'ask_competitors' => true,
        'ask_leagues' => true,
        'ask_seeds' => true,
        'keep_months' => 6,
        'remind_unsent' => true,
        'remind_sent_back' => true,
        'remind_waiting' => true,
        'remind_closed' => true,
        'remind_payment' => true,
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'show_enter' => 'boolean',
        'opens_at' => 'datetime',
        'closes_at' => 'datetime',
        'club_price' => 'integer',
        'team_price' => 'integer',
        'competitor_price' => 'integer',
        'keep_months' => 'integer',
        'ask_competitors' => 'boolean',
        'ask_leagues' => 'boolean',
        'ask_seeds' => 'boolean',
        'remind_unsent' => 'boolean',
        'remind_sent_back' => 'boolean',
        'remind_waiting' => 'boolean',
        'remind_closed' => 'boolean',
        'remind_payment' => 'boolean',
        'pay_by' => 'date',
        'closed_email_for' => 'datetime',
        'waiting_email_at' => 'datetime',
    ];

    // only given to Organisers, on purpose
    protected $hidden = ['code'];

    /** Every Question, removed ones included, in order */
    public function questions()
    {
        return $this->hasMany(EntryFormQuestion::class, 'entry_form')->orderBy('position')->orderBy('id');
    }

    /** The kinds of item its entries have, from the top down */
    public function levels(): array
    {
        return EntryContent::levelsFor($this);
    }

    /** Anyone has sent anything through it, so what was asked has to go on making sense */
    public function hasBeenSent(): bool
    {
        return OnlineEntryRevision::whereIn('online_entry', OnlineEntry::where('competition', $this->competition)->select('id'))->exists();
    }

    /** The day answers are deleted, by retention:prune */
    public function answersDeletedOn(): Carbon
    {
        return $this->getCompetition->when->copy()->startOfDay()->addMonthsNoOverflow($this->keep_months);
    }

    /** When the day to pay by starts, in the UK. Reminders count from it */
    public function payByStarts(): ?Carbon
    {
        return $this->pay_by ? Carbon::parse($this->pay_by->toDateString(), self::TIMEZONE)->utc() : null;
    }

    public function getCompetition()
    {
        return $this->belongsTo(Competition::class, 'competition');
    }

    /**
     * off (or never turned on), scheduled (opens later), open or closed.
     */
    public function status(): string
    {
        return match (true) {
            !$this->enabled => 'off',
            $this->closes_at !== null && $this->closes_at->isPast() => 'closed',
            $this->opens_at !== null && $this->opens_at->isFuture() => 'scheduled',
            default => 'open',
        };
    }

    public function isOpen(): bool
    {
        return $this->status() === 'open';
    }

    public function needsCode(): bool
    {
        return $this->code !== null;
    }

    /** Capitals and spaces around it don't matter */
    public function acceptsCode(?string $code): bool
    {
        return !$this->needsCode() || hash_equals($this->code, self::normaliseCode($code));
    }

    public static function normaliseCode(?string $code): string
    {
        return strtoupper(trim((string) $code));
    }

    public static function generateCode(int $length = 6): string
    {
        $code = '';

        for ($i = 0; $i < $length; $i++) {
            $code .= self::CODE_CHARACTERS[random_int(0, strlen(self::CODE_CHARACTERS) - 1)];
        }

        return $code;
    }

    /** A UK time from a datetime-local input, as the UTC time to store */
    public static function fromLocalInput(?string $time): ?Carbon
    {
        return $time ? Carbon::createFromFormat('!Y-m-d\TH:i', $time, self::TIMEZONE)->utc() : null;
    }

    /** A stored time as a datetime-local input shows it, in UK time */
    public static function toLocalInput(?Carbon $time): string
    {
        return $time?->copy()->setTimezone(self::TIMEZONE)->format('Y-m-d\TH:i') ?? '';
    }

    /** A stored time in words, in UK time: "Friday 5 June 2026 at 18:00" */
    public static function inWords(Carbon $time): string
    {
        return $time->copy()->setTimezone(self::TIMEZONE)->format('l j F Y \a\t H:i');
    }
}
