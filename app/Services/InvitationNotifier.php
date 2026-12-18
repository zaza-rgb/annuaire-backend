<?php

namespace App\Services;

use App\Models\EventInvitationRequest;
use App\Models\EventOrder;
use App\Support\MailTexts;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

// Lot K, événement payant : e-mails envoyés pendant l'examen de la demande de lettre.
class InvitationNotifier
{
    private const T = [
        'fr' => [
            'subject' => 'Paiement reçu : votre demande de lettre est en cours d’examen',
            'body'    => "Nous avons bien reçu votre paiement (commande n° :id, :amount). L'organisateur examine votre demande de lettre d'invitation. Dès qu'elle est acceptée, vous recevrez par e-mail votre lettre, votre reçu et votre code QR. Si elle est refusée, votre paiement vous est remboursé.",
            'refund'  => 'Votre paiement va être remboursé.',
        ],
        'en' => [
            'subject' => 'Payment received: your letter request is being reviewed',
            'body'    => 'We have received your payment (order no. :id, :amount). The organizer is reviewing your request for a letter of invitation. As soon as it is accepted, you will receive your letter, your receipt and your QR code by e-mail. If it is declined, your payment will be refunded.',
            'refund'  => 'Your payment will be refunded.',
        ],
        'pt' => [
            'subject' => 'Pagamento recebido: seu pedido de carta está em análise',
            'body'    => 'Recebemos seu pagamento (pedido n.º :id, :amount). O organizador está analisando seu pedido de carta convite. Assim que for aceito, você receberá por e-mail sua carta, seu recibo e seu código QR. Se for recusado, seu pagamento será reembolsado.',
            'refund'  => 'Seu pagamento será reembolsado.',
        ],
    ];

    public static function refundNote(?string $locale): string
    {
        return self::T[MailTexts::normalize($locale)]['refund'] ?? self::T['fr']['refund'];
    }

    // Accusé de paiement : pas de code QR, il part avec la lettre
    public static function awaiting(EventOrder $order, EventInvitationRequest $r): bool
    {
        try {
            $lang = MailTexts::normalize($r->locale ?? $order->locale);
            $t = self::T[$lang] ?? self::T['fr'];
            $body = strtr($t['body'], [
                ':id'     => $order->id,
                ':amount' => MailTexts::money($order->amount_cents, $order->currency, $lang),
            ]);

            Mail::html('<div style="font-family:Arial,sans-serif"><h2 style="color:#4b263c">' . e($order->event?->title) . '</h2><p>' . e($body) . '</p></div>',
                function ($m) use ($order, $t) {
                    $m->to($order->email)->subject($t['subject']);
                });

            return true;
        } catch (\Throwable $e) {
            Log::error('E-mail d’attente de lettre non envoyé : ' . $e->getMessage(), ['order' => $order->id]);

            return false;
        }
    }
}
