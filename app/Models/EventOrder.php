<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

// Commande d'un billet payant.
class EventOrder extends Model
{
    protected $fillable = [
        'event_id', 'ticket_type_id', 'user_id', 'registration_id', 'ticket_name', 'amount_cents', 'currency',
        'email', 'participant', 'status', 'stripe_session_id', 'expires_at', 'paid_at',
        'stripe_refund_id', 'refunded_at', 'refund_reason', 'locale',
    ];

    protected $casts = [
        'participant'  => 'array',
        'amount_cents' => 'integer',
        'expires_at'   => 'datetime',
        'paid_at'      => 'datetime',
        'refunded_at'  => 'datetime',
    ];

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    // Commandes qui bloquent une place : paiement en cours, pas encore expiré.
    public function scopeHolding(Builder $query): Builder
    {
        return $query->where('status', 'pending')->where('expires_at', '>', now());
    }
}
