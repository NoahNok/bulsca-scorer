<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An amount an Organiser recorded as received for an Online entry, or below nothing for a refund, so adding
 * them up gives what's been paid. Never edited or deleted, only reversed, so
 * a mistake can be traced.
 */
class OnlineEntryPayment extends Model
{
    protected $fillable = ['amount', 'paid_on', 'note', 'recorded_by', 'reversed_at', 'reversed_by'];

    protected $casts = ['amount' => 'integer', 'paid_on' => 'date', 'reversed_at' => 'datetime'];

    public function isRefund(): bool
    {
        return $this->amount < 0;
    }

    public function recordedBy()
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function reversedBy()
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }
}
