<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class OrganizerProfile extends Model
{
    // Statut de la structure (cahier des charges v4) : particulier, association, entreprise ou institution
    public const TYPES = ['individual', 'association', 'business', 'institution'];

    // Champs sans lesquels le profil n'est pas complet (le logo et le WhatsApp sont facultatifs).
    public const REQUIRED = ['organization_name', 'organizer_type', 'phone', 'city', 'description'];

    protected $fillable = [
        'organization_name',
        'organizer_type',
        'phone',
        'whatsapp',
        'city',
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

    public function getLogoUrlAttribute(): ?string
    {
        return $this->logo_path ? Storage::disk('public')->url($this->logo_path) : null;
    }
}
