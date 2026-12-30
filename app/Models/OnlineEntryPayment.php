<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An amount an Organiser recorded as received for an Online entry. Never edited or deleted, only reversed, so
 * a mistake can be traced.
 */
class OnlineEntryPayment extends Model
{
    protected $fillable = ['amount', 'paid_on', 'note', 'recorded_by', 'reversed_at', 'reversed_by'];

    protected $casts = ['amount' => 'integer', 'paid_on' => 'date', 'reversed_at' => 'datetime'];

    public function recordedBy()
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function reversedBy()
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }
}
