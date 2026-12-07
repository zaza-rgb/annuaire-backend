<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class Photo extends Model
{
    protected $fillable = ['business_id', 'user_id', 'review_id', 'is_cover', 'file_path', 'status'];

    protected $casts = [
        'is_cover' => 'boolean',
    ];

    public function business()
    {
        return $this->belongsTo(Business::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function review()
    {
        return $this->belongsTo(Review::class);
    }

    /**
     * Cette photo devient LA photo principale de la fiche : les autres photos principales
     * (l'ancienne, ou une tentative refusée) sont supprimées, ligne et fichier.
     * Les photos de galerie et les photos d'avis ne sont pas touchées.
     */
    public function replaceOtherCovers(): void
    {
        static::where('business_id', $this->business_id)
            ->whereNull('review_id')
            ->where('is_cover', true)
            ->where('id', '!=', $this->id)
            ->get()
            ->each(function (Photo $old) {
                Storage::disk('public')->delete($old->file_path);
                $old->delete();
            });
    }
}
