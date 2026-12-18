<?php

namespace App\Services;

use App\Models\Event;
use App\Models\EventOrder;
use Illuminate\Support\Facades\Http;

// Appels à l'API Stripe (Checkout), sans paquet supplémentaire.
class StripeCheckout
{
    private const URL = 'https://api.stripe.com/v1/checkout/sessions';

    public static function configured(): bool
    {
        return (string) config('services.stripe.secret') !== '';
    }

    private static function http()
    {
        return Http::withToken(config('services.stripe.secret'))->timeout(20)->asForm()
            // Version figée : « embedded_page » n'existe qu'à partir de celle-ci
            ->withHeaders(['Stripe-Version' => '2026-03-25.dahlia']);
    }

    public static function create(EventOrder $order, Event $event, string $method = 'card'): array
    {
        $front = config('afroponte.frontend_url');

        return self::http()->post(self::URL, [
            'mode'                => 'payment',
            // Une seule devise : pas de conversion proposée au client selon son pays
            'adaptive_pricing'    => ['enabled' => 'false'],
            'payment_method_types' => [$method === 'pix' ? 'pix' : 'card'],
            // Formulaire Stripe affiché dans la page d'AfroPonte
            'ui_mode'             => 'embedded_page',
            // Le client reste sur le site ; redirection seulement si le moyen de paiement l'exige
            'redirect_on_completion' => 'if_required',
            'customer_email'      => $order->email,
            'client_reference_id' => (string) $order->id,
            'expires_at'          => $order->expires_at->timestamp,
            // {CHECKOUT_SESSION_ID} est remplacé par Stripe
            'return_url'          => "{$front}/payment/success?event={$event->id}&session_id={CHECKOUT_SESSION_ID}",
            'line_items'          => [[
                'quantity'   => 1,
                'price_data' => [
                    'currency'     => strtolower($order->currency),
                    'unit_amount'  => $order->amount_cents,
                    'product_data' => ['name' => mb_substr($event->title . ' - ' . $order->ticket_name, 0, 250)],
                ],
            ]],
        ])->throw()->json();
    }

    public static function retrieve(string $sessionId): array
    {
        return self::http()->get(self::URL . '/' . rawurlencode($sessionId))->throw()->json();
    }

    // Rembourse la totalité du paiement d'une commande. Renvoie l'identifiant du remboursement.
    // Une clé d'idempotence évite un double remboursement si l'appel est répété.
    public static function refund(EventOrder $order): string
    {
        $session = self::retrieve($order->stripe_session_id);
        $intent = $session['payment_intent'] ?? null;
        if (!$intent) {
            throw new \RuntimeException('Paiement introuvable chez Stripe pour la commande ' . $order->id);
        }

        $response = self::http()
            ->withHeaders(['Idempotency-Key' => 'afroponte-refund-order-' . $order->id])
            ->post('https://api.stripe.com/v1/refunds', [
                'payment_intent' => $intent,
                'reason'         => 'requested_by_customer',
                'metadata'       => ['order_id' => (string) $order->id],
            ]);

        if ($response->failed()) {
            // Déjà remboursé (par exemple depuis le tableau de bord Stripe) : rien de plus à faire
            if ($response->json('error.code') === 'charge_already_refunded') {
                return 'already_refunded';
            }
            $response->throw();
        }

        return (string) $response->json('id');
    }

    // Ferme une session abandonnée pour qu'elle ne puisse plus être payée.
    public static function expire(string $sessionId): void
    {
        try {
            self::http()->post(self::URL . '/' . rawurlencode($sessionId) . '/expire');
        } catch (\Throwable $e) {
            report($e);
        }
    }

    // Signature du webhook : HMAC SHA256 de « horodatage.contenu », 5 minutes de tolérance.
    public static function validSignature(string $payload, ?string $header, string $secret): bool
    {
        $time = null;
        $signatures = [];
        foreach (explode(',', (string) $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($key === 't') {
                $time = (int) $value;
            } elseif ($key === 'v1') {
                $signatures[] = $value;
            }
        }
        if (!$time || abs(time() - $time) > 300) {
            return false;
        }
        $expected = hash_hmac('sha256', $time . '.' . $payload, $secret);

        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }
}
