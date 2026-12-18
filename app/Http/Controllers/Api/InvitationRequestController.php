<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventInvitationRequest;
use App\Support\MailTexts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class InvitationRequestController extends Controller
{
    public function store(Request $request, $id)
    {
        $user = $request->user('sanctum');
        $request->merge(['phone' => preg_replace('/[\s\-().]/', '', (string) $request->input('phone'))]);

        $data = $request->validate([
            'last_name'           => 'required|string|max:80',
            'first_names'         => 'required|string|max:120',
            'nationality'         => 'required|alpha|size:2',
            'residence_country'   => 'required|alpha|size:2',
            'residence_city'      => 'required|string|max:100',
            'email'               => 'required|email|max:255',
            'phone'               => ['required', 'regex:/^\+[1-9]\d{6,14}$/'],
            'passport_number'     => ['required', 'regex:/^(?=.*[A-Za-z0-9])[A-Za-z0-9\- ]{5,20}$/'],
            'passport_issued_on'  => 'required|date|before_or_equal:today',
            'passport_expires_on' => 'required|date|after:today',
            'passport_file'       => 'required|file|mimes:pdf,jpg,jpeg,png|max:5120',
            'accept_terms'        => 'accepted',
        ], [
            'required'                           => 'Veuillez remplir tous les champs.',
            'email.email'                        => 'Adresse e-mail non valide.',
            'phone.regex'                        => 'Numéro de téléphone non valide.',
            'passport_number.regex'              => 'Numéro de passeport : 5 à 20 lettres, chiffres, tirets ou espaces.',
            'passport_issued_on.before_or_equal' => 'La date de délivrance ne peut pas être dans le futur.',
            'passport_expires_on.after'          => 'Ce passeport est expiré.',
            'passport_file.mimes'                => 'La copie doit être un PDF, un JPG ou un PNG.',
            'passport_file.max'                  => 'La copie dépasse 5 Mo.',
            'passport_file.uploaded'             => "La copie n'a pas pu être envoyée (fichier trop lourd ?).",
        ]);

        $event = Event::where('id', $id)->where('status', 'approved')->first();
        if (!$event) {
            return response()->json(['message' => 'Événement introuvable.'], 404);
        }

        $email = Str::lower($data['email']);
        if (($user && ($user->role === 'admin' || (int) $user->id === (int) $event->organizer_id))
            || $email === Str::lower((string) $event->organizer?->email)) {
            return response()->json(['message' => 'Ce compte ne peut pas demander une invitation pour cet événement.'], 403);
        }

        if ($event->ends_at->isPast() || !$event->registration_required
            || ($event->registration_deadline && $event->registration_deadline->isPast())) {
            return response()->json(['message' => "Les demandes d'invitation ne sont pas ouvertes pour cet événement."], 409);
        }

        if ($data['passport_expires_on'] <= $event->ends_at->toDateString()) {
            return response()->json(['message' => "Le passeport doit rester valable après la fin de l'événement."], 422);
        }

        $invitation = EventInvitationRequest::firstOrNew(['event_id' => $event->id, 'email' => $email]);
        if ($invitation->exists && $invitation->status !== 'refused') {
            return response()->json(['message' => 'Une demande existe déjà pour cette adresse.'], 409);
        }

        $old = $invitation->passport_path;
        unset($data['accept_terms'], $data['passport_file']);
        $invitation->fill(array_merge($data, [
            'user_id'           => $user?->id,
            'email'             => $email,
            'nationality'       => strtoupper($data['nationality']),
            'residence_country' => strtoupper($data['residence_country']),
            'passport_number'   => strtoupper($data['passport_number']),
            // Disque privé : aucune adresse publique
            'passport_path'     => $request->file('passport_file')->store('passports/' . $event->id, 'local'),
            'status'            => 'pending',
            'refusal_reason'    => null,
            'locale'            => MailTexts::fromRequest($request),
            'consent_at'        => now(),
        ]))->save();

        if ($old) {
            Storage::disk('local')->delete($old);
        }

        return response()->json(['status' => 'pending'], 201);
    }
}
