<?php

namespace App\Services;

use App\Models\Event;
use App\Models\EventOrder;
use Illuminate\Support\Facades\Http;

// Passerelle « Payement » (Mobile Money Flooz et Mixx, en XOF).
// La référence PAY-... de la passerelle est gardée dans la colonne stripe_session_id.
class PayementGateway
{
    public static function configured(): bool
    {
        return (string) config('services.payement.secret_key') !== '';
    }

    public static function handles(EventOrder $order): bool
    {
        return str_starts_with((string) $order->stripe_session_id, 'PAY-');
    }

    private static function http()
    {
        return Http::withHeaders(['X-Secret-Key' => config('services.payement.secret_key')])
            ->acceptJson()->timeout(20);
    }

    private static function url(string $path): string
    {
        return rtrim(config('services.payement.url'), '/') . $path;
    }

    // Jeton de retour signé : personne ne peut deviner celui d'une autre commande.
    public static function token(int $orderId): string
    {
        return "mm.{$orderId}." . hash_hmac('sha256', "payement:{$orderId}", config('app.key'));
    }

    public static function orderFromToken(string $token): ?EventOrder
    {
        $id = (int) (explode('.', $token)[1] ?? 0);

        return $id && hash_equals(self::token($id), $token) ? EventOrder::find($id) : null;
    }

    public static function create(EventOrder $order, Event $event): array
    {
        $front = config('afroponte.frontend_url');
        $api = rtrim(config('app.url'), '/');
        $body = [
            'amount'         => $order->currency === 'XOF'
                ? intdiv($order->amount_cents, 100)
                : (int) ceil($order->amount_cents / 100 * (float) config('services.payement.brl_xof')),
            'title'          => mb_substr($event->title . ' - ' . $order->ticket_name, 0, 200),
            'customer_name'  => $order->participant['full_name'] ?? null,
            'customer_email' => $order->email,
            'customer_phone' => $order->participant['phone'] ?? null,
            'return_url'     => "{$front}/payment/success?event={$event->id}&session_id=" . self::token($order->id),
        ];
        // En local, la passerelle ne peut pas joindre le serveur : le statut est vérifié au retour.
        if (!preg_match('/localhost|127\.0\.0\.1/', $api)) {
            $body['webhook_url'] = "{$api}/api/v1/payement/webhook";
        }

        $data = self::http()->post(self::url('/payments/create'), $body)->throw()->json('data');
        if (empty($data['reference']) || empty($data['checkout_url'])) {
            throw new \RuntimeException('Réponse inattendue de la passerelle de paiement.');
        }

        return $data;
    }

    public static function status(string $reference): array
    {
        return (array) self::http()->get(self::url('/payments/' . rawurlencode($reference) . '/status'))
            ->throw()->json('data');
    }

    public static function receiptUrl(string $reference): string
    {
        return preg_replace('#/api/v1/?$#', '', config('services.payement.url')) . '/pay/' . $reference;
    }
}
