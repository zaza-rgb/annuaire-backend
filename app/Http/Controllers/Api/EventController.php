<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventOrder;
use App\Models\EventRegistration;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage; // PHOTO
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EventController extends Controller
{
    private const CURRENCIES = ['BRL', 'EUR', 'USD', 'XOF'];

    private const PHONE_REGEX = 'regex:/^\+[1-9]\d{6,14}$/';

    // Après une décision de l'administrateur, l'organisateur corrige puis renvoie en validation
    private const TO_FIX = ['rejected', 'complement_requested', 'unpublished'];

    // Liste publique : événements approuvés et pas encore terminés.
    // Avec lat, lng et radius (km) : seulement les événements qui ont des coordonnées
    // dans ce rayon, du plus proche au plus lointain.
    public function index(Request $request)
    {
        $data = $request->validate([
            'city'              => 'sometimes|string|max:100',
            'language_id'       => 'sometimes|integer|exists:languages,id',
            'event_category_id' => 'sometimes|integer|exists:event_categories,id',
            'date_from'         => 'sometimes|date',
            'date_to'           => 'sometimes|date|after_or_equal:date_from',
            'lat'               => 'nullable|numeric|between:-90,90|required_with:lng,radius',
            'lng'               => 'nullable|numeric|between:-180,180|required_with:lat,radius',
            'radius'            => 'nullable|numeric|min:0.1|max:100|required_with:lat,lng',
            'format'            => ['sometimes', Rule::in(Event::FORMATS)],
            'per_page'          => 'sometimes|integer|min:1|max:50',
        ]);

        $query = $this->publicQuery()->where('ends_at', '>=', now());

        if (isset($data['city'])) {
            $query->where('city', 'like', '%' . $data['city'] . '%');
        }

        if (isset($data['language_id'])) {
            $query->whereHas('languages', fn ($q) => $q->where('languages.id', $data['language_id']));
        }

        if (isset($data['event_category_id'])) {
            $query->where('event_category_id', $data['event_category_id']);
        }

        if (isset($data['format'])) {
            $query->where('format', $data['format']);
        }

        if (isset($data['date_from'])) {
            $query->whereDate('starts_at', '>=', $data['date_from']);
        }

        if (isset($data['date_to'])) {
            $query->whereDate('starts_at', '<=', $data['date_to']);
        }

        $nearby = isset($data['lat']);

        if ($nearby) {
            // Formule de Haversine : distance en km (même formule que les commerces)
            $distance = '(6371 * acos(least(1, greatest(-1,
                cos(radians(?)) * cos(radians(latitude)) * cos(radians(longitude) - radians(?))
                + sin(radians(?)) * sin(radians(latitude))
            ))))';

            $query->whereNotNull('latitude')
                ->whereNotNull('longitude')
                ->selectRaw("$distance as distance_km", [$data['lat'], $data['lng'], $data['lat']])
                ->having('distance_km', '<=', $data['radius'])
                ->orderBy('distance_km');
        }

        return $query->orderBy('starts_at')
            ->paginate($data['per_page'] ?? 20)
            ->through(function (Event $event) use ($nearby) {
                $userId = request()->user('sanctum')?->id;
                $data = $this->present($event) + [
                    'is_own' => $userId !== null && (int) $userId === (int) $event->organizer_id,
                ];

                return $nearby ? $data + ['distance_km' => round($event->distance_km, 1)] : $data;
            });
    }

    // Fiche publique : seulement un événement approuvé.
    public function show($id)
    {
        $event = $this->publicQuery()->find($id);

        if (!$event) {
            return response()->json(['message' => 'Événement introuvable.'], 404);
        }

        // is_own : la personne connectée est l'organisateur de cet événement.
        $user = request()->user('sanctum');

        return response()->json($this->present($event) + [
            'is_own' => $user !== null && (int) $user->id === (int) $event->organizer_id,
        ]);
    }

    // Création. Avec "draft": true, seul le titre est obligatoire et l'événement
    // reste en brouillon (statut "draft") ; le blocage e-mail / sécurité / profil
    // ne s'applique pas (middleware avec allow-drafts). Sinon il part en attente de validation.
    //
    // Entrée libre : "registration_required": false (pas d'inscription, capacity facultative).
    // Places illimitées : "unlimited_capacity": true (capacity enregistrée à null).
    public function store(Request $request)
    {
        $isDraft = $request->boolean('draft');
        // Format : présentiel (par défaut), en ligne ou hybride. L'ancien champ is_online est encore lu.
        $format = $this->requestedFormat($request) ?? 'in_person';
        $needsVenue = Event::formatNeedsVenue($format);
        $needsUrl = Event::formatNeedsOnlineUrl($format);
        $unlimited = $request->boolean('unlimited_capacity');
        // Sans le champ, l'inscription est obligatoire (même valeur par défaut que le front)
        $registrationRequired = $request->has('registration_required')
            ? $request->boolean('registration_required')
            : true;
        // Le nombre de places n'est obligatoire que si l'inscription l'est et que les places ne sont pas illimitées
        $capacityRequired = $registrationRequired && !$unlimited;

        $this->normalizePhones($request);

        $phoneRule = ['nullable', self::PHONE_REGEX];

        $rules = [
            'draft'                 => 'sometimes|boolean',
            'title'                 => 'required|string|max:150',
            'description'           => 'nullable|string|max:5000',
            'latitude'              => 'nullable|numeric|between:-90,90',
            'longitude'             => 'nullable|numeric|between:-180,180',
            'photo'                 => 'nullable|image|mimes:jpg,jpeg,png,webp|max:4096', // PHOTO
            'format'                => ['sometimes', Rule::in(Event::FORMATS)],
            'is_online'             => 'sometimes|boolean', // ancien champ, remplacé par format
            'online_url'            => ['nullable', 'url', 'max:500'],
            'country_code'          => 'sometimes|string|size:2',
            'registration_required' => 'sometimes|boolean',
            'unlimited_capacity'    => 'sometimes|boolean',
            'is_free'               => 'sometimes|boolean',
            'currency'              => ['sometimes', Rule::in(self::CURRENCIES)],
            'contact_email'         => 'nullable|email|max:150',
            'contact_phone'         => $phoneRule,
            'contact_whatsapp'      => $phoneRule,
        ] + self::infoRules(false);

        if ($isDraft) {
            $rules += [
                'event_category_id' => 'nullable|exists:event_categories,id',
                'language_ids'      => 'nullable|array',
                'language_ids.*'    => 'integer|exists:languages,id',
                'starts_at'         => 'nullable|date|after:now',
                'ends_at'           => 'nullable|date',
                'city'              => 'nullable|string|max:100',
                'address'           => 'nullable|string|max:255',
                'capacity'          => 'nullable|integer|min:1|max:100000',
            ];
        } else {
            $rules += [
                'event_category_id' => 'required|exists:event_categories,id',
                'language_ids'      => 'required|array|min:1',
                'language_ids.*'    => 'integer|exists:languages,id',
                'starts_at'         => 'required|date|after:now',
                'ends_at'           => 'required|date|after:starts_at',
                'city'              => [Rule::requiredIf($needsVenue), 'nullable', 'string', 'max:100'],
                'address'           => [Rule::requiredIf($needsVenue), 'nullable', 'string', 'max:255'],
                'capacity'          => [Rule::requiredIf($capacityRequired), 'nullable', 'integer', 'min:1', 'max:100000'],
            ];
            $rules['online_url'] = [Rule::requiredIf($needsUrl), 'nullable', 'url', 'max:500'];
        }

        $data = $request->validate($rules);

        // Gratuit ou payant (gratuit par défaut). Un événement payant a des billets : il se crée d'abord en brouillon.
        $isFree = $request->has('is_free') ? $request->boolean('is_free') : true;
        if (!$isFree && !$isDraft) {
            throw ValidationException::withMessages([
                'is_free' => ["Un événement payant s'enregistre d'abord en brouillon : ajoutez ensuite ses billets, puis envoyez-le en validation."],
            ]);
        }
        if (!$isFree && !$registrationRequired) {
            throw ValidationException::withMessages([
                'registration_required' => ['Un événement payant exige une inscription (billet).'],
            ]);
        }

        // Brouillon : si les deux dates sont données, la fin doit venir après le début.
        if ($isDraft && !empty($data['starts_at']) && !empty($data['ends_at'])
            && Carbon::parse($data['ends_at'])->lte(Carbon::parse($data['starts_at']))) {
            throw ValidationException::withMessages([
                'ends_at' => ['La fin doit être après le début.'],
            ]);
        }

        // Lot I : la date limite d'inscription ne peut pas dépasser la fin de l'événement.
        if (!empty($data['registration_deadline']) && !empty($data['ends_at'])
            && Carbon::parse($data['registration_deadline'])->gt(Carbon::parse($data['ends_at']))) {
            throw ValidationException::withMessages([
                'registration_deadline' => ["La date limite d'inscription doit être avant la fin de l'événement."],
            ]);
        }

        // PHOTO : rangée dans storage/app/public/events (même disque que les photos de fiches)
        $photoPath = $request->hasFile('photo')
            ? $request->file('photo')->store('events', 'public')
            : null;

        $event = Event::create(array_merge(
            Arr::only($data, [
                'title', 'description', 'event_category_id', 'starts_at', 'ends_at',
                'city', 'address', 'latitude', 'longitude',
                'online_url', 'contact_email', 'contact_phone', 'contact_whatsapp',
            ]),
            Arr::only($data, Event::INFO_FIELDS),
            [
                'format'                => $format,
                'registration_required' => $registrationRequired,
                'is_free'               => $isFree,
                // Les organisateurs sont au Brésil : une seule devise
                'currency'              => 'BRL',
                // Places illimitées : capacity reste vide, même si un nombre est envoyé
                'unlimited_capacity'    => $unlimited,
                'capacity'              => $unlimited ? null : ($data['capacity'] ?? null),
                'country_code'          => 'BR',
                'photo_path'            => $photoPath, // PHOTO
                'organizer_id'          => $request->user()->id,
                // Le statut est fixé par le serveur : brouillon, ou en attente de l'admin.
                'status'                => $isDraft ? 'draft' : 'pending',
            ]
        ));

        if (!empty($data['language_ids'])) {
            $event->languages()->sync($data['language_ids']);
        }

        $event->refresh();

        return response()->json($event->load(['category', 'languages']), 201);
    }

    // Modification partielle par l'organisateur propriétaire.
    // PHOTO : avec une image, le front envoie un POST avec _method=PUT (PHP ne lit pas un PUT multipart).
    // Un brouillon reste un brouillon : seul POST /organizer/events/{id}/submit le fait passer en attente.
    //
    // Brouillon périmé (date de fin passée) : refusé en 409 draft_expired, sauf si la requête
    // envoie de nouvelles dates (starts_at ou ends_at) ; la nouvelle fin doit alors être dans le futur.
    // Un autre événement dont la fin est passée reste refusé (« Cet événement est terminé. »).
    public function update(Request $request, $id)
    {
        $event = Event::find($id);

        if (!$event) {
            return response()->json(['message' => 'Événement introuvable.'], 404);
        }

        if ($event->organizer_id !== $request->user()->id) {
            return response()->json(['message' => 'Cet événement ne vous appartient pas.'], 403);
        }

        if ($event->status === 'cancelled') {
            return response()->json(['message' => 'Un événement annulé ne peut pas être modifié.'], 409);
        }

        $expiredDraft = $event->status === 'draft' && $event->ends_at?->isPast();

        if ($expiredDraft) {
            if (!$request->hasAny(['starts_at', 'ends_at'])) {
                return $this->draftExpired();
            }
        } elseif ($event->ends_at?->isPast()) {
            return response()->json(['message' => 'Cet événement est terminé.'], 409);
        }

        $this->normalizePhones($request);

        // Les champs peuvent être vidés (null) pour retravailler un brouillon ; pour un
        // événement qui n'est pas un brouillon, checkComplete() refuse plus bas ce qui manque.
        // status et organizer_id ne sont pas acceptés ici : ils sont ignorés.
        $data = $request->validate([
            'title'                 => 'sometimes|string|max:150',
            'description'           => 'sometimes|nullable|string|max:5000',
            'event_category_id'     => 'sometimes|nullable|exists:event_categories,id',
            'language_ids'          => 'sometimes|array',
            'language_ids.*'        => 'integer|exists:languages,id',
            'starts_at'             => 'sometimes|nullable|date|after:now',
            'ends_at'               => 'sometimes|nullable|date',
            'city'                  => 'sometimes|nullable|string|max:100',
            'address'               => 'sometimes|nullable|string|max:255',
            'latitude'              => 'sometimes|nullable|numeric|between:-90,90',
            'longitude'             => 'sometimes|nullable|numeric|between:-180,180',
            'capacity'              => 'sometimes|nullable|integer|min:1|max:100000',
            'unlimited_capacity'    => 'sometimes|boolean',
            'photo'                 => 'sometimes|image|mimes:jpg,jpeg,png,webp|max:4096', // PHOTO
            'format'                => ['sometimes', Rule::in(Event::FORMATS)],
            'is_online'             => 'sometimes|boolean', // ancien champ, remplacé par format
            'online_url'            => 'sometimes|nullable|url|max:500',
            'country_code'          => 'sometimes|string|size:2',
            'registration_required' => 'sometimes|boolean',
            'is_free'               => 'sometimes|boolean',
            'currency'              => ['sometimes', Rule::in(self::CURRENCIES)],
            'contact_email'         => 'sometimes|nullable|email|max:150',
            'contact_phone'         => ['sometimes', 'nullable', self::PHONE_REGEX],
            'contact_whatsapp'      => ['sometimes', 'nullable', self::PHONE_REGEX],
        ] + self::infoRules(true));

        if (empty($data)) {
            return response()->json(['message' => 'Aucun champ à modifier.'], 422);
        }

        // Les booléens sont lus par $request->boolean() : en multipart, "false" arrive en texte
        // et le cast d'Eloquent le prendrait pour vrai.
        foreach (['registration_required', 'unlimited_capacity', 'is_free'] as $flag) {
            if (array_key_exists($flag, $data)) {
                $data[$flag] = $request->boolean($flag);
            }
        }

        // Format : le champ format, sinon l'ancien is_online ; is_online n'est jamais enregistré tel quel.
        $newFormat = $this->requestedFormat($request);
        unset($data['is_online']);
        if ($newFormat !== null) {
            $data['format'] = $newFormat;
        }

        // Places illimitées : capacity est vidée, même si un nombre est envoyé en même temps.
        if (!empty($data['unlimited_capacity'])) {
            $data['capacity'] = null;
        }

        // La fin doit rester après le début, même si un seul des deux est modifié.
        $start = array_key_exists('starts_at', $data) ? ($data['starts_at'] ? Carbon::parse($data['starts_at']) : null) : $event->starts_at;
        $end = array_key_exists('ends_at', $data) ? ($data['ends_at'] ? Carbon::parse($data['ends_at']) : null) : $event->ends_at;

        // Brouillon périmé : la date de fin passée doit être remplacée par une date à venir.
        if ($expiredDraft && $end && $end->isPast()) {
            throw ValidationException::withMessages([
                'ends_at' => ['La date de fin de ce brouillon est passée : indique une nouvelle date de fin à venir.'],
            ]);
        }

        $deadline = array_key_exists('registration_deadline', $data)
            ? ($data['registration_deadline'] ? Carbon::parse($data['registration_deadline']) : null)
            : $event->registration_deadline;
        if ($deadline && $end && $deadline->gt($end)) {
            throw ValidationException::withMessages([
                'registration_deadline' => ["La date limite d'inscription doit être avant la fin de l'événement."],
            ]);
        }

        if ($start && $end && $end->lte($start)) {
            throw ValidationException::withMessages([
                'ends_at' => ['La fin doit être après le début.'],
            ]);
        }

        $registered = EventRegistration::where('event_id', $event->id)
            ->where('status', 'registered')
            ->count();

        // Entrée libre : impossible une fois que des personnes sont inscrites (leurs codes seraient perdus).
        if (array_key_exists('registration_required', $data)
            && $data['registration_required'] === false
            && $event->registration_required
            && $registered > 0) {
            return response()->json([
                'message' => "Il y a déjà {$registered} " . ($registered > 1 ? 'inscrits' : 'inscrit') . " : l'événement ne peut plus passer en entrée libre.",
                'code'    => 'has_registrations',
            ], 409);
        }

        // On ne peut pas réduire les places sous le nombre d'inscrits.
        if (isset($data['capacity']) && $data['capacity'] < $registered) {
            throw ValidationException::withMessages([
                'capacity' => ["Il y a déjà {$registered} inscrits : le nombre de places ne peut pas être plus bas."],
            ]);
        }

        $event->fill(Arr::only($data, [
            'title', 'description', 'event_category_id', 'starts_at', 'ends_at',
            'city', 'address', 'latitude', 'longitude', 'capacity',
            'format', 'online_url', 'registration_required', 'is_free',
            'contact_email', 'contact_phone', 'contact_whatsapp',
        ]));
        // Lot I : ces informations ne demandent pas de nouvelle validation de l'administrateur
        $event->fill(Arr::only($data, Event::INFO_FIELDS));

        // Un nombre de places précis remplace « illimitées » ; « illimitées » vide capacity (voir plus haut).
        if (array_key_exists('unlimited_capacity', $data)) {
            $event->unlimited_capacity = $data['unlimited_capacity'];
        } elseif (!empty($data['capacity'])) {
            $event->unlimited_capacity = false;
        }

        // Pays et devise ne sont plus modifiables : les anciens événements gardent les leurs

        // Gratuit -> payant : seulement depuis un brouillon (les billets s'ajoutent avant l'envoi en validation).
        // Payant -> gratuit : possible partout, les billets sont supprimés à l'enregistrement.
        if ($event->isDirty('is_free') && !$event->is_free && $event->getOriginal('is_free')) {
            if ($event->status !== 'draft') {
                throw ValidationException::withMessages([
                    'is_free' => ["Le passage à un événement payant n'est possible que depuis un brouillon : dupliquez l'événement en brouillon, puis ajoutez ses billets."],
                ]);
            }
        }
        if (!$event->is_free && !$event->registration_required) {
            throw ValidationException::withMessages([
                'registration_required' => ['Un événement payant exige une inscription (billet).'],
            ]);
        }
        $switchedToFree = $event->isDirty('is_free') && $event->is_free;

        // Revalidation par l'administrateur : événement refusé, à compléter ou dépublié qui est modifié, ou événement
        // approuvé dont le titre, la description, la ville, l'adresse, le format, le lien en ligne, l'inscription obligatoire ou la photo changent.
        $resubmit = in_array($event->status, self::TO_FIX, true)
            || ($event->status === 'approved' && (
                $event->isDirty(['title', 'description', 'country_code', 'city', 'address', 'format', 'online_url', 'registration_required', 'is_free'])
                || $request->hasFile('photo')
            ));

        // Repartir en validation demande les mêmes conditions que la soumission :
        // pas de contournement du blocage par PUT.
        if ($resubmit) {
            $missing = $request->user()->missingForSubmission();

            if ($missing !== []) {
                return $this->verificationRequired($missing);
            }
        }

        // Un événement qui n'est pas un brouillon doit rester complet.
        if ($event->status !== 'draft') {
            $languageCount = isset($data['language_ids']) ? count($data['language_ids']) : $event->languages()->count();
            $this->checkComplete($event, $languageCount, false);
        }

        if ($resubmit) {
            $event->status = 'pending';
            $event->moderation_reason = null; // le motif reste dans l'historique
        }

        // PHOTO : la nouvelle image est rangée après toutes les vérifications ci-dessus
        $oldPhoto = $event->photo_path;
        if ($request->hasFile('photo')) {
            $event->photo_path = $request->file('photo')->store('events', 'public');
        }

        $event->save();

        if ($switchedToFree) {
            $event->tickets()->delete();
        }

        // PHOTO : l'ancienne image est supprimée seulement après l'enregistrement
        if ($oldPhoto && $oldPhoto !== $event->photo_path) {
            Storage::disk('public')->delete($oldPhoto);
        }

        if (isset($data['language_ids'])) {
            $event->languages()->sync($data['language_ids']);
        }

        return response()->json($event->load(['category', 'languages']));
    }

    // Soumission d'un brouillon (ou renvoi d'un événement refusé, à compléter ou dépublié) à l'administrateur.
    // Le blocage e-mail / sécurité / profil est fait avant, par EnsureOrganizerCanSubmit.
    public function submit(Request $request, $id)
    {
        $event = Event::find($id);

        if (!$event) {
            return response()->json(['message' => 'Événement introuvable.'], 404);
        }

        if ($event->organizer_id !== $request->user()->id) {
            return response()->json(['message' => 'Cet événement ne vous appartient pas.'], 403);
        }

        if (!in_array($event->status, ['draft', ...self::TO_FIX], true)) {
            return response()->json([
                'message' => 'Cet événement ne peut pas être soumis dans son état actuel.',
                'code'    => 'not_submittable',
            ], 409);
        }

        if ($event->ends_at?->isPast()) {
            // Un brouillon périmé a un message dédié (modifier les dates ou le supprimer)
            return $event->status === 'draft'
                ? $this->draftExpired()
                : response()->json(['message' => 'Cet événement est terminé.'], 409);
        }

        // Mêmes champs obligatoires que la création directe ; le début doit être à venir.
        $this->checkComplete($event, $event->languages()->count(), true);

        // Premier événement payant : une preuve du lieu est exigée avant la revue
        if ($missing = $this->venueProofMissing($event)) {
            return $missing;
        }

        $event->status = 'pending';
        $event->moderation_reason = null;
        $event->save();

        return response()->json($event->load(['category', 'languages']));
    }

    // Premier événement payant en présentiel ou hybride : au moins un justificatif « venue » (réservation ou
    // autorisation du lieu) qui n'est pas rejeté. Un organisateur qui a déjà un événement payant publié en est dispensé.
    // Le contrôle du contenu reste fait par l'administrateur dans la fiche de revue.
    private function venueProofMissing(Event $event)
    {
        if ($event->is_free || !Event::formatNeedsVenue($event->format)) {
            return null;
        }

        $hadPaidEvent = Event::where('organizer_id', $event->organizer_id)
            ->where('id', '!=', $event->id)
            ->where('is_free', false)
            ->where('status', 'approved')
            ->exists();
        if ($hadPaidEvent) {
            return null;
        }

        $hasProof = $event->documents()->where('type', 'venue')->where('status', '!=', 'rejected')->exists();
        if ($hasProof) {
            return null;
        }

        $message = "Pour votre premier événement payant, ajoutez une preuve du lieu (réservation ou autorisation) dans les justificatifs.";

        return response()->json([
            'message' => $message,
            'code'    => 'venue_document_required',
            'errors'  => ['documents' => [$message]],
        ], 422);
    }

    // Annulation par l'organisateur propriétaire.
    public function cancel(Request $request, $id)
    {
        $event = Event::find($id);

        if (!$event) {
            return response()->json(['message' => 'Événement introuvable.'], 404);
        }

        if ($event->organizer_id !== $request->user()->id) {
            return response()->json(['message' => 'Cet événement ne vous appartient pas.'], 403);
        }

        if ($event->status === 'cancelled') {
            return response()->json(['message' => 'Cet événement est déjà annulé.'], 409);
        }

        if ($event->ends_at?->isPast()) {
            return response()->json(['message' => 'Cet événement est terminé.'], 409);
        }

        $event->status = 'cancelled';
        $event->save();

        // Les billets déjà payés doivent être remboursés : ils passent à « À rembourser »
        // (page admin « Ventes »), et l'admin rembourse avec le bouton « Rembourser ».
        EventOrder::where('event_id', $event->id)->where('status', 'paid')->update(['status' => 'to_refund']);

        // Prévient les autres inscrits (gratuits ou sans paiement) ; une panne d'e-mail n'annule pas l'annulation
        rescue(fn () => \App\Services\EventCancellationNotifier::notify($event));

        return response()->json($event->load(['category', 'languages']));
    }

    // Mes événements organisés : tous les statuts, y compris brouillons, passés et annulés.
    // Forme complète (contacts et messages de modération) : l'organisateur ne voit que les siens.
    public function organized(Request $request)
    {
        $data = $request->validate([
            'status'   => 'sometimes|in:draft,pending,approved,rejected,complement_requested,unpublished,cancelled',
            'per_page' => 'sometimes|integer|min:1|max:100',
        ]);

        $query = Event::where('organizer_id', $request->user()->id)
            ->with(['category.translations', 'languages', 'organizer:id,name,role', 'organizer.organizerProfile', 'organizer.merchantProfile', 'photos'])
            ->withCount([
                'registrations as registered_count' => fn ($q) => $q->where('status', 'registered'),
                'registrations as checked_in_count' => fn ($q) => $q->where('status', 'registered')->whereNotNull('checked_in_at'),
            ]);

        if (isset($data['status'])) {
            $query->where('status', $data['status']);
        }

        return $query->orderByDesc('starts_at')
            ->paginate($data['per_page'] ?? 20)
            ->through(fn (Event $event) => array_merge($this->present($event, true), [
                'checked_in_count' => $event->checked_in_count,
            ]));
    }

    // Aperçu d'un de mes événements, tous statuts (brouillon, refusé, annulé, passé),
    // en forme complète : sert au formulaire pour rouvrir un brouillon et à l'affichage du motif d'un refus.
    public function organizerShow(Request $request, $id)
    {
        $event = Event::with(['category.translations', 'languages', 'organizer:id,name,role', 'organizer.organizerProfile', 'organizer.merchantProfile', 'photos'])
            ->withCount([
                'registrations as registered_count' => fn ($q) => $q->where('status', 'registered'),
                'registrations as checked_in_count' => fn ($q) => $q->where('status', 'registered')->whereNotNull('checked_in_at'),
            ])
            ->find($id);

        if (!$event) {
            return response()->json(['message' => 'Événement introuvable.'], 404);
        }

        if ($event->organizer_id !== $request->user()->id) {
            return response()->json(['message' => 'Cet événement ne vous appartient pas.'], 403);
        }

        return response()->json(array_merge($this->present($event, true), [
            'checked_in_count' => $event->checked_in_count,
        ]));
    }

    // Suppression définitive, réservée aux brouillons (un événement soumis s'annule avec cancel).
    // Un brouillon périmé peut toujours être supprimé.
    public function destroy(Request $request, $id)
    {
        $event = Event::find($id);

        if (!$event) {
            return response()->json(['message' => 'Événement introuvable.'], 404);
        }

        if ($event->organizer_id !== $request->user()->id) {
            return response()->json(['message' => 'Cet événement ne vous appartient pas.'], 403);
        }

        if ($event->status !== 'draft') {
            return response()->json([
                'message' => 'Seul un brouillon peut être supprimé. Un événement soumis peut être annulé.',
                'code'    => 'not_deletable',
            ], 409);
        }

        $photo = $event->photo_path;
        $galleryPaths = $event->photos()->pluck('file_path')->all();
        $documentPaths = $event->documents()->pluck('file_path')->all();

        $event->languages()->detach();
        $event->delete(); // les lignes event_photos et event_documents partent avec (clé étrangère en cascade)

        // PHOTO : supprimée seulement après la suppression de l'événement
        if ($photo) {
            Storage::disk('public')->delete($photo);
        }

        // Galerie : fichiers supprimés après l'événement
        if ($galleryPaths !== []) {
            Storage::disk('public')->delete($galleryPaths);
        }

        // Justificatifs : disque privé
        if ($documentPaths !== []) {
            Storage::disk('local')->delete($documentPaths);
        }

        return response()->noContent();
    }

    private function publicQuery()
    {
        return Event::where('status', 'approved')
            ->with(['category.translations', 'languages', 'organizer:id,name,role', 'organizer.organizerProfile', 'organizer.merchantProfile', 'photos'])
            ->withCount(['registrations as registered_count' => fn ($q) => $q->where('status', 'registered')]);
    }

    // Numéros : espaces, tirets, parenthèses et points retirés (comme le profil)
    private function normalizePhones(Request $request): void
    {
        foreach (['contact_phone', 'contact_whatsapp'] as $field) {
            if ($request->filled($field)) {
                $request->merge([$field => preg_replace('/[\s\-().]/', '', $request->input($field))]);
            }
        }
    }

    // Champs obligatoires pour partir en validation (mêmes règles que POST /events sans draft).
    // Lève une erreur 422 avec un message par champ manquant.
    private function checkComplete(Event $event, int $languageCount, bool $requireFutureStart): void
    {
        $errors = [];

        if (blank($event->title)) {
            $errors['title'] = ['Le titre est obligatoire.'];
        }
        if (!$event->event_category_id) {
            $errors['event_category_id'] = ['La catégorie est obligatoire.'];
        }
        if ($languageCount < 1) {
            $errors['language_ids'] = ['Choisis au moins une langue.'];
        }

        $start = $event->starts_at ? Carbon::parse($event->starts_at) : null;
        $end = $event->ends_at ? Carbon::parse($event->ends_at) : null;

        if (!$start) {
            $errors['starts_at'] = ['La date de début est obligatoire.'];
        } elseif ($requireFutureStart && !$start->isFuture()) {
            $errors['starts_at'] = ['La date de début doit être dans le futur.'];
        }
        if (!$end) {
            $errors['ends_at'] = ['La date de fin est obligatoire.'];
        } elseif ($start && $end->lte($start)) {
            $errors['ends_at'] = ['La fin doit être après le début.'];
        }

        // Présentiel : ville et adresse. En ligne : lien. Hybride : les trois.
        if (Event::formatNeedsOnlineUrl($event->format) && blank($event->online_url)) {
            $errors['online_url'] = ['Le lien de l\'événement en ligne est obligatoire.'];
        }
        if (Event::formatNeedsVenue($event->format)) {
            if (blank($event->city)) {
                $errors['city'] = ['La ville est obligatoire.'];
            }
            if (blank($event->address)) {
                $errors['address'] = ['L\'adresse est obligatoire.'];
            }
        }

        // Le nombre de places n'est exigé que si l'inscription est obligatoire et les places non illimitées.
        if ($event->registration_required && !$event->unlimited_capacity && !$event->capacity) {
            $errors['capacity'] = ['Le nombre de places est obligatoire.'];
        }

        // Événement payant : inscription obligatoire et au moins un billet.
        if (!$event->is_free) {
            if (!$event->registration_required) {
                $errors['registration_required'] = ['Un événement payant exige une inscription (billet).'];
            }
            if (!$event->tickets()->exists()) {
                $errors['tickets'] = ['Ajoutez au moins un billet : un événement payant en a besoin.'];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    // Brouillon dont la date de fin est passée : modifier les dates ou le supprimer.
    private function draftExpired()
    {
        return response()->json([
            'message' => 'La date de cet événement est passée. Modifie les dates ou supprime le brouillon.',
            'code'    => 'draft_expired',
        ], 409);
    }

    // Même réponse que le middleware EnsureOrganizerCanSubmit (organisateur et compte Entreprise)
    private function verificationRequired(array $missing)
    {
        return response()->json([
            'message' => "Avant de soumettre un événement, termine ces étapes.",
            'code'    => 'verification_required',
            'missing' => $missing,
        ], 403);
    }

    // Forme d'un événement.
    // Publique (par défaut) : pas d'e-mail ni d'id interne de l'organisateur, pas de contacts
    // ni de messages de modération ; le lien en ligne est caché si l'inscription est obligatoire.
    // Complète ($owner = true) : seulement pour l'organisateur propriétaire (route organized).
    // places_left est null quand les places sont illimitées ou quand l'entrée est libre.
    private function present(Event $event, bool $owner = false): array
    {
        $registrationRequired = (bool) $event->registration_required;

        $data = [
            'id'                    => $event->id,
            'title'                 => $event->title,
            'description'           => $event->description,
            'photo_path'            => $event->photo_path,
            'format'                => $event->format,
            // Ancien champ gardé le temps d'adapter le front : vrai seulement pour un événement 100 % en ligne
            'is_online'             => $event->format === 'online',
            'online_url'            => ($owner || !$registrationRequired) ? $event->online_url : null,
            'country_code'          => $event->country_code,
            'city'                  => $event->city,
            'address'               => $event->address,
            'latitude'              => $event->latitude !== null ? (float) $event->latitude : null,
            'longitude'             => $event->longitude !== null ? (float) $event->longitude : null,
            'starts_at'             => $event->starts_at?->format('Y-m-d H:i:s'),
            'ends_at'               => $event->ends_at?->format('Y-m-d H:i:s'),
            'capacity'              => $event->capacity,
            'unlimited_capacity'    => (bool) $event->unlimited_capacity,
            'registration_required' => $registrationRequired,
            'is_free'               => (bool) $event->is_free,
            'currency'              => $event->currency,
            'tickets'               => $event->is_free ? [] : $event->tickets->map->present()->values(),
            'registered_count'      => $event->registered_count,
            'places_left'           => ($registrationRequired && $event->capacity !== null)
                ? max(0, $event->capacity - $event->registered_count)
                : null,
            'category'              => $event->category
                ? ['id' => $event->category->id, 'code' => $event->category->code, 'name' => $event->category->name]
                : null,
            'languages'             => $event->languages->map(fn ($l) => ['id' => $l->id, 'code' => $l->code, 'name' => $l->name])->values(),
            // Galerie : 5 photos au maximum, de la plus ancienne à la plus récente (l'affiche est photo_path)
            // Lot I : informations de la page de l'événement
            'info'                  => collect(Event::INFO_FIELDS)->mapWithKeys(fn ($f) => [$f => $f === 'registration_deadline' ? $event->registration_deadline?->format('Y-m-d H:i:s') : $event->{$f}])->all(),
            'photos'                => $event->photos->map(fn ($p) => ['id' => $p->id, 'file_path' => $p->file_path])->values(),
            'organizer'             => $this->presentOrganizer($event),
        ];

        if ($owner) {
            $data += [
                'status'            => $event->status,
                'contact_email'     => $event->contact_email,
                'contact_phone'     => $event->contact_phone,
                'contact_whatsapp'  => $event->contact_whatsapp,
                'moderation_reason' => $event->moderation_reason,
                'admin_message'     => $event->admin_message,
            ];
        }

        return $data;
    }

    // Organisateur : profil public seulement (ni téléphone, ni WhatsApp, ni e-mail).
    // host_type : « organizer » (compte Organisateur) ou « business » (compte Entreprise).
    // Pour une Entreprise, organization_name, organizer_type et logo_url sont vides : son profil n'a pas ces champs.
    private function presentOrganizer(Event $event): array
    {
        $user = $event->organizer;
        $isOrganizer = $user->role === 'organizer';
        $profile = $isOrganizer ? $user->organizerProfile : $user->merchantProfile;

        return [
            'host_type'         => $isOrganizer ? 'organizer' : 'business',
            'name'              => $user->name,
            'organization_name' => $isOrganizer ? $profile?->organization_name : null,
            'organizer_type'    => $isOrganizer ? $profile?->organizer_type : null,
            'city'              => $profile?->city,
            'logo_url'          => $isOrganizer ? $profile?->logo_url : null,
        ];
    }

    // Règles de validation des informations du lot I (toutes facultatives).
    // $partial : modification (« sometimes »), sinon création.
    private static function infoRules(bool $partial): array
    {
        $p = $partial ? 'sometimes|' : '';

        return [
            'official_website'      => $p . 'nullable|url|max:500',
            'target_audience'       => $p . 'nullable|string|max:255',
            'access_conditions'     => $p . 'nullable|string|max:1000',
            'min_age'               => $p . 'nullable|integer|min:0|max:99',
            'registration_deadline' => $p . 'nullable|date',
            'program'               => $p . 'nullable|string|max:5000',
            'transport_info'        => $p . 'nullable|string|max:1000',
            'accommodation_info'    => $p . 'nullable|string|max:1000',
            'catering_info'         => $p . 'nullable|string|max:1000',
            'accessibility_info'    => $p . 'nullable|string|max:1000',
            'refund_policy'         => $p . 'nullable|string|max:1000',
        ];
    }

    // Format demandé : le champ format, sinon l'ancien booléen is_online (vrai = en ligne, faux = présentiel).
    // null si la requête ne parle pas du format.
    private function requestedFormat(Request $request): ?string
    {
        if ($request->filled('format')) {
            return (string) $request->input('format');
        }

        if ($request->has('is_online')) {
            return $request->boolean('is_online') ? 'online' : 'in_person';
        }

        return null;
    }
}
