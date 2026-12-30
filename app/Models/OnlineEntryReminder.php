<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A reminder email that's gone out about an Online entry. See App\Services\OnlineEntries\EntryReminders.
 */
class OnlineEntryReminder extends Model
{
    public $timestamps = false;

    protected $fillable = ['online_entry', 'kind', 'counts_from', 'sent_at'];

    protected $casts = ['counts_from' => 'datetime', 'sent_at' => 'datetime'];
}
