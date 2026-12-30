<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An Online entry as it was sent. Never changed, as sending again makes another, except to
 * take names out of it (OnlineEntry::removeNames()).
 */
class OnlineEntryRevision extends Model
{
    protected $fillable = ['user', 'content'];

    protected $casts = ['content' => 'array'];
}
