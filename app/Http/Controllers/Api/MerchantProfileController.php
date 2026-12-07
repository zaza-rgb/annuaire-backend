<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MerchantProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

class MerchantProfileController extends Controller
{
    // GET /api/v1/merchant/profile : le profil (vide tant que le commerçant ne l'a pas rempli)
    public function show(Request $request): JsonResponse
    {
        $profile = $request->user()->merchantProfile ?? new MerchantProfile();

        return response()->json($this->payload($profile));
    }

    // PUT /api/v1/merchant/profile : créer ou mettre à jour (champs partiels acceptés).
    public function update(Request $request): JsonResponse
    {
        // Numéros : on retire espaces, tirets, points et parenthèses avant de vérifier le format.
        foreach (['phone', 'whatsapp'] as $field) {
            if (is_string($request->input($field))) {
                $request->merge([$field => preg_replace('/[\s\-\.\(\)]/', '', $request->input($field))]);
            }
        }

        $data = $request->validate([
            'phone' => ['sometimes', 'required', 'regex:/^\+55\d{10,11}$/'],
            'whatsapp' => ['sometimes', 'nullable', 'regex:/^\+55\d{10,11}$/'],
            'city' => ['sometimes', 'required', 'string', 'max:100'],
            'seller_type' => ['sometimes', 'required', Rule::in(MerchantProfile::TYPES)],
            'tax_id' => ['sometimes', 'nullable', 'string', 'max:20'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ], [
            'phone.regex' => 'Le numéro doit commencer par +55 suivi de 10 ou 11 chiffres.',
            'whatsapp.regex' => 'Le numéro WhatsApp doit commencer par +55 suivi de 10 ou 11 chiffres.',
        ]);

        $user = $request->user();
        $profile = $user->merchantProfile()->firstOrNew([]);
        $profile->fill(Arr::only($data, ['phone', 'whatsapp', 'city', 'seller_type', 'tax_id', 'description']));
        $profile->save();

        $user->unsetRelation('merchantProfile');

        return response()->json($this->payload($profile));
    }

    private function payload(MerchantProfile $profile): array
    {
        return [
            'phone' => $profile->phone,
            'whatsapp' => $profile->whatsapp,
            'city' => $profile->city,
            'seller_type' => $profile->seller_type,
            'tax_id' => $profile->tax_id,
            'description' => $profile->description,
            'is_complete' => $profile->isComplete(),
            'missing' => $profile->missing(),
        ];
    }
}
