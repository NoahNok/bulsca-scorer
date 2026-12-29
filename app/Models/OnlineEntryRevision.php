<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An Online entry as it was sent. Never changed: sending again makes another.
 */
class OnlineEntryRevision extends Model
{
    protected $fillable = ['user', 'content'];

    protected $casts = ['content' => 'array'];
}
