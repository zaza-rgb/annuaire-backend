<?php

namespace App\Services;

use App\Models\Event;
use App\Models\EventOrder;
use App\Models\EventRegistration;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use App\Support\MailTexts;

// Prévient par e-mail les inscrits d'un événement annulé (ou dépublié avec remboursement).
// Les acheteurs d'un billet payé reçoivent déjà l'e-mail de remboursement (OrderRefunder) : ils sont exclus ici.
class EventCancellationNotifier
{
    /**
     * @return int nombre d'e-mails envoyés
     */
    public static function notify(Event $event, ?string $reason = null): int
    {
        // Inscriptions encore valables, sans billet payé (payé, à rembourser ou remboursé)
        $paidRegistrationIds = EventOrder::where('event_id', $event->id)
            ->whereIn('status', ['paid', 'to_refund', 'refunded'])
            ->whereNotNull('registration_id')
            ->pluck('registration_id');

        $registrations = EventRegistration::where('event_id', $event->id)
            ->where('status', 'registered')
            ->whereNotNull('email')
            ->whereNotIn('id', $paidRegistrationIds)
            ->get();

        $sent = 0;
        $done = [];

        foreach ($registrations as $registration) {
            $email = mb_strtolower(trim($registration->email));
            if ($email === '' || isset($done[$email])) {
                continue; // une seule lettre par adresse
            }
            $done[$email] = true;

            if (self::send($event, $registration, $email, $reason)) {
                $sent++;
            }
        }

        return $sent;
    }

    private static function send(Event $event, EventRegistration $registration, string $email, ?string $reason): bool
    {
        try {
            $lang = MailTexts::normalize($registration->locale);
            $title = $event->title;
            $date  = $event->starts_at?->format('d/m/Y H:i');
            $subject = MailTexts::plain('cancel.subject', $lang, ['title' => $title]);

            // Date et ville sont protégées avant d'entrer dans la phrase ; le titre est protégé à son tour
            $intro = str_replace(':title', e($title), MailTexts::plain('cancel.intro', $lang, [
                'date' => $date ? MailTexts::t('cancel.date', $lang, ['date' => $date]) : '',
                'city' => $event->city ? MailTexts::t('cancel.city', $lang, ['city' => $event->city]) : '',
            ]));

            $html = '<div style="font-family:Arial,sans-serif">'
                . '<h2 style="color:#4b263c">' . e($subject) . '</h2>'
                . '<p>' . MailTexts::t('cancel.hello', $lang, ['name' => $registration->full_name]) . '</p>'
                . '<p>' . $intro . '</p>'
                . ($reason ? '<p>' . MailTexts::t('cancel.reason', $lang, ['reason' => $reason]) . '</p>' : '')
                . '<p>' . MailTexts::t('cancel.footer', $lang) . '</p>'
                . '</div>';

            Mail::html($html, function ($message) use ($email, $subject) {
                $message->to($email)->subject($subject);
            });

            return true;
        } catch (\Throwable $e) {
            Log::error('E-mail d\'annulation non envoyé : ' . $e->getMessage(), [
                'registration' => $registration->id,
            ]);

            return false;
        }
    }
}
