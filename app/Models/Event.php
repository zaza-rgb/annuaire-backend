<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Event extends Model
{
    protected $fillable = [
        'title', 'description', 'photo_path', 'city', 'address',
        'is_online', 'online_url', 'country_code',
        'latitude', 'longitude', 'starts_at', 'ends_at', 'capacity', 'unlimited_capacity',
        'registration_required', 'contact_email', 'contact_phone', 'contact_whatsapp',
        'status', 'moderation_reason', 'admin_message',
        'event_category_id', 'organizer_id',
    ];

    protected $casts = [
        'starts_at' => 'datetime:Y-m-d H:i:s',
        'ends_at' => 'datetime:Y-m-d H:i:s',
        'is_online' => 'boolean',
        'registration_required' => 'boolean',
        'unlimited_capacity' => 'boolean',
    ];

    public function category()
    {
        return $this->belongsTo(EventCategory::class, 'event_category_id');
    }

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

    public function registrations()
    {
        return $this->hasMany(EventRegistration::class);
    }
}
