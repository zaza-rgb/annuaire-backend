<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OrganizerProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class OrganizerProfileController extends Controller
{
    // GET /api/v1/organizer/profile : le profil (vide tant que l'organisateur ne l'a pas rempli)
    public function show(Request $request): JsonResponse
    {
        $profile = $request->user()->organizerProfile ?? new OrganizerProfile();

        return response()->json($this->payload($profile));
    }

    // PUT /api/v1/organizer/profile : créer ou mettre à jour (champs partiels acceptés).
    // Avec un logo (multipart/form-data) : POST + champ « _method=PUT », car PHP ne lit pas le multipart d'un vrai PUT.
    public function update(Request $request): JsonResponse
    {
        // Numéros : on retire espaces, tirets, points et parenthèses avant de vérifier le format.
        foreach (['phone', 'whatsapp'] as $field) {
            if (is_string($request->input($field))) {
                $request->merge([$field => preg_replace('/[\s\-\.\(\)]/', '', $request->input($field))]);
            }
        }

        // Ancienne valeur « church_or_community » encore envoyée par le front : lue comme « institution » (v4)
        if ($request->input('organizer_type') === 'church_or_community') {
            $request->merge(['organizer_type' => 'institution']);
        }

        $data = $request->validate([
            'organization_name' => ['sometimes', 'required', 'string', 'max:120'],
            'organizer_type' => ['sometimes', 'required', Rule::in(OrganizerProfile::TYPES)],
            'phone' => ['sometimes', 'required', 'regex:/^\+[1-9]\d{6,14}$/'],
            'whatsapp' => ['sometimes', 'nullable', 'regex:/^\+[1-9]\d{6,14}$/'],
            'city' => ['sometimes', 'required', 'string', 'max:100'],
            'description' => ['sometimes', 'required', 'string', 'max:1000'],
            'logo' => ['sometimes', 'nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'remove_logo' => ['sometimes', 'boolean'],
        ], [
            'phone.regex' => 'Entrez un numéro valide avec l’indicatif du pays.',
            'whatsapp.regex' => 'Entrez un numéro WhatsApp valide avec l’indicatif du pays.',
        ]);

        $user = $request->user();
        $profile = $user->organizerProfile()->firstOrNew([]);
        $profile->fill(Arr::only($data, ['organization_name', 'organizer_type', 'phone', 'whatsapp', 'city', 'description']));

        if ($request->hasFile('logo')) {
            if ($profile->logo_path) {
                Storage::disk('public')->delete($profile->logo_path);
            }
            $profile->logo_path = $request->file('logo')->store('organizer-logos', 'public');
        } elseif ($request->boolean('remove_logo') && $profile->logo_path) {
            Storage::disk('public')->delete($profile->logo_path);
            $profile->logo_path = null;
        }

        $profile->save();
        $user->unsetRelation('organizerProfile');

        return response()->json($this->payload($profile));
    }

    private function payload(OrganizerProfile $profile): array
    {
        return [
            'organization_name' => $profile->organization_name,
            'organizer_type' => $profile->organizer_type,
            'phone' => $profile->phone,
            'whatsapp' => $profile->whatsapp,
            'city' => $profile->city,
            'description' => $profile->description,
            'logo_url' => $profile->logo_url,
            'is_complete' => $profile->isComplete(),
            'missing' => $profile->missing(),
        ];
    }
}
