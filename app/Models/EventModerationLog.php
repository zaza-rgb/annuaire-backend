<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventModerationLog extends Model
{
    // Une trace ne se modifie pas : seulement created_at
    const UPDATED_AT = null;

    protected $fillable = [
        'event_id', 'admin_id', 'action', 'from_status', 'to_status', 'reason', 'document_id',
    ];

    public function admin()
    {
        return $this->belongsTo(User::class, 'admin_id');
    }
}
