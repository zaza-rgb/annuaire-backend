<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventRegistration extends Model
{
    protected $fillable = [
        'event_id', 'user_id', 'entry_code', 'status', 'checked_in_at',
        // Formulaire de renseignements
        'last_name', 'first_names', 'full_name', 'nationality', 'residence_country', 'residence_city',
        'email', 'phone', 'consent_at', 'locale',
    ];

    protected $casts = [
        'checked_in_at' => 'datetime',
    ];

    // Code lisible : sans 0/O ni 1/I, pour être saisi à la main si le QR ne passe pas.
    public static function newEntryCode(): string
    {
        do {
            $code = '';
            $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
            for ($i = 0; $i < 8; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (static::where('entry_code', $code)->exists());

        return $code;
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}