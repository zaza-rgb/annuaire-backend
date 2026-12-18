<?php

namespace App\Services;

use App\Models\EventOrder;
use App\Models\EventRegistration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use App\Support\MailTexts;

// Rembourse une commande payée : remboursement chez Stripe, commande « refunded », billet annulé, e-mail.
class OrderRefunder
{
    /**
     * @throws \DomainException si la commande n'est pas payée
     * @throws \Throwable si Stripe refuse ou ne répond pas (la commande n'est alors pas modifiée)
     */
    public static function refund(EventOrder $order, ?string $reason = null): EventOrder
    {
        if ($order->status === 'refunded') {
            return $order;
        }
        if (!in_array($order->status, ['paid', 'to_refund'], true)) {
            throw new \DomainException("Cette commande n'est pas payée.");
        }

        // Mobile Money : pas de remboursement par l'API, l'admin envoie l'argent à la main avant de valider.
        $refundId = PayementGateway::handles($order) ? 'manual' : StripeCheckout::refund($order);
        $changed = false;

        $order = DB::transaction(function () use ($order, $refundId, $reason, &$changed) {
            $order = EventOrder::where('id', $order->id)->lockForUpdate()->firstOrFail();
            if ($order->status === 'refunded') {
                return $order;
            }

            $order->update([
                'status'           => 'refunded',
                'stripe_refund_id' => $refundId,
                'refunded_at'      => now(),
                'refund_reason'    => $reason ? mb_substr($reason, 0, 255) : null,
            ]);

            // Le billet remboursé n'est plus valable à l'entrée
            if ($order->registration_id) {
                EventRegistration::where('id', $order->registration_id)->update(['status' => 'cancelled']);
            }
            $changed = true;

            return $order;
        });

        if ($changed) {
            self::notify($order);
        }

        return $order;
    }

    private static function notify(EventOrder $order): void
    {
        try {
            // Langue choisie à l'achat (commande), sinon celle de l'inscription, sinon français
            $lang = MailTexts::normalize($order->locale ?? $order->registration?->locale);
            $title = $order->event?->title ?? MailTexts::plain('refund.event', $lang);
            $amount = MailTexts::money($order->amount_cents, $order->currency, $lang);
            $subject = MailTexts::plain('refund.subject', $lang, ['title' => $title]);

            $html = '<div style="font-family:Arial,sans-serif">'
                . '<h2 style="color:#4b263c">' . e($subject) . '</h2>'
                . '<p>' . MailTexts::t('refund.done', $lang, ['amount' => $amount, 'id' => $order->id]) . '</p>'
                . '<p>' . MailTexts::t('refund.delay', $lang) . '</p>'
                . '<p>' . MailTexts::t('refund.code', $lang) . '</p></div>';

            Mail::html($html, function ($message) use ($order, $subject) {
                $message->to($order->email)->subject($subject);
            });
        } catch (\Throwable $e) {
            Log::error('E-mail de remboursement non envoyé : ' . $e->getMessage(), ['order' => $order->id]);
        }
    }
}
