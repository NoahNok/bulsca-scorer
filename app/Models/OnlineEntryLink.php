<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Ties a club, team or competitor in an Online entry to the Entity it became when it was accepted, so a later
 * version changes the same one. The Entity may since have been removed by hand.
 */
class OnlineEntryLink extends Model
{
    protected $fillable = ['online_entry', 'item', 'entity_type', 'entity_id'];

    public function entity()
    {
        return $this->morphTo();
    }
}
