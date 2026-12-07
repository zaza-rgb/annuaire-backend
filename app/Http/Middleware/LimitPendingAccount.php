<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Organisateur en attente de validation : accès limité (décision 1 du 07/12/2026).
 * Seules les routes ci-dessous restent ouvertes ; tout le reste répond 403 « account_pending ».
 */
class LimitPendingAccount
{
    private const ALLOWED = [
        'api/v1/me',
        'api/v1/logout',
        'api/v1/email/verification-notification',
        'api/v1/two-factor/*',
        'api/v1/organizer/profile', // lot B : profil organisateur (à venir)
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->status === 'pending' && ! $request->is(...self::ALLOWED)) {
            return response()->json([
                'message' => 'Compte en attente de validation par un administrateur.',
                'code' => 'account_pending',
            ], 403);
        }

        return $next($request);
    }
}
