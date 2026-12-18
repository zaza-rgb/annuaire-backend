<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventDocument extends Model
{
    // Types de justificatifs (cahier des charges v4, section 6)
    public const TYPES = [
        'poster',    // affiche ou programme officiel
        'venue',     // preuve de réservation ou d'autorisation du lieu
        'identity',  // document d'identification de l'organisateur
        'partners',  // accords des partenaires ou intervenants
        'pricing',   // grille tarifaire
        'services',  // justificatifs des prestations ou prises en charge annoncées
        'other',
    ];

    // Statut donné par l'administrateur
    public const STATUSES = ['pending', 'verified', 'rejected'];

    // file_path ne sort jamais dans une réponse JSON : le fichier est privé.
    protected $fillable = [
        'event_id', 'type', 'status', 'status_reason', 'reviewed_by', 'reviewed_at',
        'original_name', 'file_path', 'mime_type', 'size',
    ];

    protected $hidden = ['file_path'];

    protected $casts = [
        'reviewed_at' => 'datetime:Y-m-d H:i:s',
    ];

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** Forme commune (organisateur et administrateur), sans chemin de fichier. */
    public function apiData(): array
    {
        return [
            'id'            => $this->id,
            'type'          => $this->type,
            'status'        => $this->status,
            'status_reason' => $this->status_reason,
            'reviewed_at'   => $this->reviewed_at?->format('Y-m-d H:i:s'),
            'original_name' => $this->original_name,
            'mime_type'     => $this->mime_type,
            'size'          => $this->size,
            'created_at'    => $this->created_at?->format('Y-m-d H:i:s'),
        ];
    }
}
