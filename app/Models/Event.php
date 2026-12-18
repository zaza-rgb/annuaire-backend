<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Event extends Model
{
    // Format de l'événement (remplace l'ancien booléen is_online)
    public const FORMATS = ['in_person', 'online', 'hybrid'];

    protected $fillable = [
        'title', 'description', 'photo_path', 'city', 'address',
        'format', 'online_url', 'country_code',
        'official_website', 'target_audience', 'access_conditions', 'min_age', 'registration_deadline',
        'program', 'transport_info', 'accommodation_info', 'catering_info', 'accessibility_info',
        'refund_policy', 'is_free', 'currency',
        'latitude', 'longitude', 'starts_at', 'ends_at', 'capacity', 'unlimited_capacity',
        'registration_required', 'contact_email', 'contact_phone', 'contact_whatsapp',
        'status', 'moderation_reason', 'admin_message',
        'event_category_id', 'organizer_id',
    ];

    protected $casts = [
        'starts_at' => 'datetime:Y-m-d H:i:s',
        'ends_at' => 'datetime:Y-m-d H:i:s',
        'registration_required' => 'boolean',
        'unlimited_capacity' => 'boolean',
        'is_free' => 'boolean',
        'registration_deadline' => 'datetime:Y-m-d H:i:s',
    ];

    /** Lot I : champs d'information facultatifs de la page d'un événement. */
    public const INFO_FIELDS = [
        'official_website', 'target_audience', 'access_conditions', 'min_age', 'registration_deadline',
        'program', 'transport_info', 'accommodation_info', 'catering_info', 'accessibility_info',
        'refund_policy',
    ];

    /** Un lien en ligne est exigé : en ligne ou hybride. */
    public static function formatNeedsOnlineUrl(?string $format): bool
    {
        return in_array($format, ['online', 'hybrid'], true);
    }

    /** Une ville et une adresse sont exigées : présentiel ou hybride. */
    public static function formatNeedsVenue(?string $format): bool
    {
        return in_array($format ?? 'in_person', ['in_person', 'hybrid'], true);
    }

    public function category()
    {
        return $this->belongsTo(EventCategory::class, 'event_category_id');
    }

    // Compte qui organise : rôle organizer ou merchant (compte Entreprise). Le nom de colonne reste organizer_id.
    public function organizer()
    {
        return $this->belongsTo(User::class, 'organizer_id');
    }

    public function languages()
    {
        return $this->belongsToMany(Language::class, 'event_languages');
    }

    public function photos()
    {
        return $this->hasMany(EventPhoto::class)->orderBy('id');
    }

    public function documents()
    {
        return $this->hasMany(EventDocument::class)->orderBy('id');
    }

    public function tickets()
    {
        return $this->hasMany(EventTicketType::class, 'event_id')->orderBy('price_cents')->orderBy('id');
    }

    public function registrations()
    {
        return $this->hasMany(EventRegistration::class);
    }
}
