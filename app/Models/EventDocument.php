<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventDocument extends Model
{
    // file_path ne sort jamais dans une réponse JSON : le fichier est privé.
    protected $fillable = ['event_id', 'original_name', 'file_path', 'mime_type', 'size'];

    protected $hidden = ['file_path'];

    public function event()
    {
        return $this->belongsTo(Event::class);
    }
}
