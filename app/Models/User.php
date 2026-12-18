<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password',
    'phone',
    'language_id',])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
       use HasApiTokens, HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /** Organisateur en attente de validation par l'administrateur (accès limité). */
    public function isPendingOrganizer(): bool
    {
        return $this->role === 'organizer' && $this->status === 'pending';
    }

    /** Peut ouvrir une session : compte actif, ou organisateur en attente. */
    public function canAuthenticate(): bool
    {
        return $this->status === 'active' || $this->isPendingOrganizer();
    }

    /**
     * Code à 6 chiffres envoyé par e-mail à chaque connexion : commerçants (Entreprise) et organisateurs.
     * L'administrateur aussi si TWO_FACTOR_EMAIL_ADMIN=true.
     */
    public function usesEmailTwoFactor(): bool
    {
        if (! config('afroponte.two_factor_email_enabled')) {
            return false;
        }

        if ($this->role === 'admin') {
            return (bool) config('afroponte.two_factor_email_admin');
        }

        return in_array($this->role, ['merchant', 'organizer'], true);
    }

    /**
     * Profil complet ? Organisateur : d'après organizer_profiles (lot B).
     * Commerçant : d'après merchant_profiles (lot C).
     * Autres rôles : toujours vrai.
     */
    public function hasCompleteProfile(): bool
    {
        if ($this->role === 'organizer') {
            return $this->organizerProfile?->isComplete() ?? false;
        }

        if ($this->role === 'merchant') {
            return $this->merchantProfile?->isComplete() ?? false;
        }

        return true;
    }

    /**
     * Ce qui manque pour soumettre un événement (lot B, étendu au compte Entreprise au lot H) :
     * 'email', 'profile'. Liste vide = le compte peut soumettre.
     */
    public function missingForSubmission(): array
    {
        $missing = [];

        if (config('verification.require_email') && ! $this->hasVerifiedEmail()) {
            $missing[] = 'email';
        }

        if (! $this->hasCompleteProfile()) {
            $missing[] = 'profile';
        }

        return $missing;
    }

    /**
     * Ce qui manque pour créer une fiche (lot C) : 'email', 'profile'.
     * Seuls les commerçants sont concernés : liste vide pour les autres rôles.
     */
    public function missingForBusiness(): array
    {
        if ($this->role !== 'merchant') {
            return [];
        }

        $missing = [];

        if (config('verification.require_email') && ! $this->hasVerifiedEmail()) {
            $missing[] = 'email';
        }

        if (! $this->hasCompleteProfile()) {
            $missing[] = 'profile';
        }

        return $missing;
    }

    /** Comptes qui peuvent créer et gérer des événements : Organisateur et Entreprise (rôle merchant). */
    public const EVENT_HOST_ROLES = ['organizer', 'merchant'];

    public function canHostEvents(): bool
    {
        return in_array($this->role, self::EVENT_HOST_ROLES, true);
    }

    /** Profil qui accompagne les événements : profil Organisateur ou profil Entreprise. */
    public function hostProfile(): OrganizerProfile|MerchantProfile|null
    {
        return match ($this->role) {
            'organizer' => $this->organizerProfile,
            'merchant'  => $this->merchantProfile,
            default     => null,
        };
    }

    public function organizerProfile()
    {
        return $this->hasOne(OrganizerProfile::class);
    }

    public function merchantProfile()
    {
        return $this->hasOne(MerchantProfile::class);
    }

    /**
     * Représentation du compte renvoyée par l'API (register, login, challenge, GET /me, PATCH /me).
     * Une seule source : AuthController::userData() et ProfileController l'utilisent toutes les deux.
     */
    public function apiData(): array
    {
        return array_merge(
            $this->only(['id', 'name', 'email', 'phone', 'role', 'status', 'language_id']),
            [
                'email_verified' => $this->hasVerifiedEmail(),
                'email_verification_required' => (bool) config('verification.require_email'),
                'two_factor_method' => $this->usesEmailTwoFactor() ? 'email' : null,
                'profile_complete' => $this->hasCompleteProfile(),
            ]
        );
    }

    public function language()
    {
        return $this->belongsTo(Language::class);
    }

    public function ownedBusinesses()
    {
        return $this->hasMany(Business::class, 'owner_id');
    }

    public function proposedBusinesses()
    {
        return $this->hasMany(Business::class, 'proposed_by');
    }

    public function favoriteBusinesses()
    {
        return $this->belongsToMany(Business::class, 'favorites')->withTimestamps();
    }

    public function reviews()
    {
        return $this->hasMany(Review::class);
    }

    public function photos()
    {
        return $this->hasMany(Photo::class);
    }

    public function reports()
    {
        return $this->hasMany(Report::class);
    }

    public function claims()
    {
        return $this->hasMany(Claim::class);
    }

    public function conversations()
    {
        return $this->hasMany(Conversation::class);
    }

    public function messages()
    {
        return $this->hasMany(Message::class);
    }
}
