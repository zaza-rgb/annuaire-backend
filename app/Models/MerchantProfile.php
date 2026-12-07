<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MerchantProfile extends Model
{
    public const TYPES = ['individual', 'company'];

    // Champs sans lesquels le profil n'est pas complet (WhatsApp, CPF/CNPJ et description sont facultatifs).
    public const REQUIRED = ['phone', 'city', 'seller_type'];

    protected $fillable = [
        'phone',
        'whatsapp',
        'city',
        'seller_type',
        'tax_id',
        'description',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** Champs obligatoires encore vides. */
    public function missing(): array
    {
        return array_values(array_filter(
            self::REQUIRED,
            fn (string $field) => blank($this->{$field})
        ));
    }

    public function isComplete(): bool
    {
        return $this->missing() === [];
    }
}
