<?php

namespace App\Services;

use App\Models\EventOrder;
use App\Models\EventRegistration;
use App\Support\MailTexts;
use Endroid\QrCode\Builder\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Part\DataPart;

// Envoie le billet (code QR) à l'adresse du participant, dans la langue choisie à l'inscription.
class TicketMailer
{
    public static function send(EventRegistration $registration, ?EventOrder $order = null, ?string $letterPdf = null): bool
    {
        try {
            $event = $registration->event;
            $lang = MailTexts::normalize($registration->locale);
            $png = (new Builder(data: $registration->entry_code, size: 300, margin: 10))->build()->getString();

            // Reçu, pour un billet payé
            $receipt = $order
                ? '<p>' . MailTexts::t('ticket.receipt', $lang, [
                    'id'     => $order->id,
                    'ticket' => $order->ticket_name,
                    'amount' => MailTexts::money($order->amount_cents, $order->currency, $lang),
                    'date'   => $order->paid_at?->format('d/m/Y'),
                ]) . '</p>'
                : '';

            // Lettre d'invitation jointe (événement payant : tout part dans le même e-mail)
            $letterNote = [
                'fr' => "Votre lettre d'invitation est jointe à ce message.",
                'en' => 'Your letter of invitation is attached to this message.',
                'pt' => 'Sua carta convite está anexada a esta mensagem.',
            ][$lang] ?? '';
            $letter = $letterPdf ? '<p>' . e($letterNote) . '</p>' : '';

            $html = '<div style="font-family:Arial,sans-serif;text-align:center">'
                . '<h2 style="color:#4b263c">' . e($event->title) . '</h2>'
                . '<p>' . e($registration->full_name) . '</p>'
                . '<p>' . e($event->starts_at->format('d/m/Y H:i')) . ' · ' . e($event->city) . '</p>'
                . '<img src="cid:billet.png" alt="QR" width="300">'
                . '<p style="font-size:22px;letter-spacing:4px"><b>' . e($registration->entry_code) . '</b></p>'
                . '<p>' . MailTexts::t('ticket.show_code', $lang) . '</p>' . $receipt . $letter . '</div>';

            $subject = MailTexts::plain('ticket.subject', $lang, ['title' => $event->title]);

            $receiptPdf = null;
            if ($order) {
                try {
                    $receiptPdf = ReceiptPdf::pdf($order);
                } catch (\Throwable $e) {
                    Log::warning('Reçu PDF non généré : ' . $e->getMessage(), ['order' => $order->id]);
                }
            }

            Mail::html($html, function ($message) use ($registration, $subject, $png, $letterPdf, $receiptPdf, $order) {
                $message->to($registration->email)->subject($subject);
                if ($letterPdf) {
                    $message->attachData($letterPdf, 'invitation.pdf', ['mime' => 'application/pdf']);
                }
                if ($receiptPdf) {
                    $message->attachData($receiptPdf, 'recu-' . ReceiptPdf::number($order) . '.pdf', ['mime' => 'application/pdf']);
                }
                $message->getSymfonyMessage()->addPart((new DataPart($png, 'billet.png', 'image/png'))->asInline());
            });

            return true;
        } catch (\Throwable $e) {
            Log::error('Billet non envoyé : ' . $e->getMessage(), ['registration' => $registration->id]);

            return false;
        }
    }
}
