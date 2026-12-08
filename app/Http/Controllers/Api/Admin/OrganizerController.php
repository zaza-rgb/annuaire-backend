<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\MerchantNotification;
use Illuminate\Http\Request;

class OrganizerController extends Controller
{
    // GET /api/v1/admin/organizers
    public function index(Request $request)
    {
        $data = $request->validate(['per_page' => 'sometimes|integer|min:1|max:100']);

        return User::with('organizerProfile')
            ->where('role', 'organizer')
            ->orderByDesc('id')
            ->paginate($data['per_page'] ?? 20)
            ->through(fn ($u) => $this->present($u));
    }

    // PATCH /api/v1/admin/organizers/{id}/verification  { verified: true|false }
    public function verification(Request $request, $id)
    {
        $request->validate(['verified' => 'required|boolean']);

        $user = User::with('organizerProfile')->where('role', 'organizer')->find($id);

        if (!$user) {
            return response()->json(['message' => 'Organisateur introuvable.'], 404);
        }

        $profile = $user->organizerProfile;
        $verified = $request->boolean('verified');

        if (!$profile || ($verified && !$profile->isComplete())) {
            return response()->json([
                'message' => "Le profil de l'organisateur est incomplet.",
                'code'    => 'profile_incomplete',
            ], 409);
        }

        $wasVerified = (bool) $profile->verified_at;

        $profile->forceFill([
            'verified_at' => $verified ? now() : null,
            'verified_by' => $verified ? $request->user()->id : null,
        ])->save();

        if ($verified && !$wasVerified) {
            rescue(fn () => $user->notify(new MerchantNotification('organizer_verified')));
        }

        return response()->json($this->present($user));
    }

    private function present(User $u): array
    {
        $p = $u->organizerProfile;

        return [
            'id'                => $u->id,
            'name'              => $u->name,
            'email'             => $u->email,
            'organization_name' => $p?->organization_name,
            'city'              => $p?->city,
            'phone'             => $p?->phone,
            'profile_complete'  => (bool) $p?->isComplete(),
            'verified'          => (bool) $p?->verified_at,
        ];
    }
}
