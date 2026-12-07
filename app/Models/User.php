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
#[Hidden(['password', 'remember_token',
    'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_step',
    'two_factor_confirmed_at'])]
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
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'two_factor_last_step' => 'integer',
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

    /** Google Authenticator est activé quand le premier code a été confirmé. */
    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_confirmed_at !== null;
    }

    /** Code par e-mail à chaque connexion : commerçants et organisateurs, sauf s'ils ont activé Google Authenticator. */
    public function usesEmailTwoFactor(): bool
    {
        return (bool) config('afroponte.two_factor_email_enabled')
            && in_array($this->role, ['merchant', 'organizer'], true)
            && ! $this->hasTwoFactorEnabled();
    }

    /** Deuxième étape demandée à la connexion : 'totp' (Google Authenticator), 'email' ou null. */
    public function loginSecondFactor(): ?string
    {
        if ($this->hasTwoFactorEnabled()) {
            return 'totp';
        }

        return $this->usesEmailTwoFactor() ? 'email' : null;
    }

    /** Une double authentification est-elle en place ? (exigé pour qu'un organisateur soumette un événement) */
    public function hasSecondFactor(): bool
    {
        return $this->loginSecondFactor() !== null;
    }

    /** Google Authenticator : réservé aux commerçants, organisateurs et administrateurs (pas aux visiteurs ni aux particuliers). */
    public function canUseTwoFactor(): bool
    {
        return in_array($this->role, ['merchant', 'organizer', 'admin'], true);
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
     * Ce qui manque pour soumettre un événement (lot B) : 'email', 'second_factor', 'profile'.
     * Liste vide = l'organisateur peut soumettre.
     */
    public function missingForSubmission(): array
    {
        $missing = [];

        if (! $this->hasVerifiedEmail()) {
            $missing[] = 'email';
        }

        if (! $this->hasSecondFactor()) {
            $missing[] = 'second_factor';
        }

        if (! $this->hasCompleteProfile()) {
            $missing[] = 'profile';
        }

        return $missing;
    }

    /**
     * Ce qui manque pour créer une fiche (lot C) : 'email', 'profile'.
     * Seuls les commerçants sont concernés : liste vide pour les autres rôles.
     * Google Authenticator reste facultatif.
     */
    public function missingForBusiness(): array
    {
        if ($this->role !== 'merchant') {
            return [];
        }

        $missing = [];

        if (! $this->hasVerifiedEmail()) {
            $missing[] = 'email';
        }

        if (! $this->hasCompleteProfile()) {
            $missing[] = 'profile';
        }

        return $missing;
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
                'two_factor_available' => $this->canUseTwoFactor(),   // Google Authenticator possible
                'two_factor_enabled' => $this->hasTwoFactorEnabled(), // Google Authenticator activé
                'two_factor_method' => $this->loginSecondFactor(),    // 'totp', 'email' ou null
                'second_factor_active' => $this->hasSecondFactor(),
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
