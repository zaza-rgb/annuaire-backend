<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventInvitationRequest extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['passport_number', 'passport_issued_on', 'passport_expires_on', 'passport_path'];

    // Données du passeport chiffrées dans la base (clé APP_KEY)
    protected $casts = [
        'passport_number'     => 'encrypted',
        'passport_issued_on'  => 'encrypted',
        'passport_expires_on' => 'encrypted',
        'consent_at'          => 'datetime',
    ];

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    // Commande du billet, pour un événement payant
    public function order()
    {
        return $this->belongsTo(EventOrder::class, 'order_id');
    }
}
