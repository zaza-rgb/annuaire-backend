<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BusinessView extends Model
{
    // Pas de colonne updated_at : seule la date de création est enregistrée
    const UPDATED_AT = null;

    protected $fillable = ['business_id', 'user_id', 'type'];

    public function business()
    {
        return $this->belongsTo(Business::class);
    }
}
