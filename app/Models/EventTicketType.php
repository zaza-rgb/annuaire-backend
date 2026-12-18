<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// Type de billet d'un événement payant (ex. « Normal », « VIP »).
class EventTicketType extends Model
{
    protected $fillable = [
        'event_id', 'name', 'description', 'price_cents', 'quantity', 'sales_start', 'sales_end',
    ];

    protected $casts = [
        'price_cents' => 'integer',
        'quantity'    => 'integer',
        'sales_start' => 'datetime:Y-m-d H:i:s',
        'sales_end'   => 'datetime:Y-m-d H:i:s',
    ];

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    // Billets vendus ou réservés par un paiement en cours.
    public function soldCount(?int $exceptOrderId = null): int
    {
        return EventOrder::where('ticket_type_id', $this->id)
            ->when($exceptOrderId, fn ($q) => $q->where('id', '!=', $exceptOrderId))
            ->where(function ($q) {
                // Un billet payé puis annulé ne compte plus
                $q->where(fn ($p) => $p->where('status', 'paid')->whereNotNull('registration_id'))
                  ->orWhere(fn ($p) => $p->holding());
            })
            ->count();
    }

    // Vente ouverte maintenant ?
    public function onSale(): bool
    {
        return (!$this->sales_start || $this->sales_start->isPast())
            && (!$this->sales_end || $this->sales_end->isFuture());
    }

    public function present(): array
    {
        return [
            'id'          => $this->id,
            'name'        => $this->name,
            'description' => $this->description,
            'price'       => $this->price_cents / 100,
            'price_cents' => $this->price_cents,
            'quantity'    => $this->quantity,
            'sales_start' => $this->sales_start?->format('Y-m-d H:i:s'),
            'sales_end'   => $this->sales_end?->format('Y-m-d H:i:s'),
            'on_sale'     => $this->onSale(),
            'sold_out'    => $this->quantity !== null && $this->soldCount() >= $this->quantity,
        ];
    }
}
