<?php

namespace App\Support;

use Illuminate\Http\Request;

// Textes des e-mails (billet, remboursement, annulation) en français, anglais et portugais,
// et choix de la langue d'après la requête du visiteur.
class MailTexts
{
    public const LOCALES = ['fr', 'en', 'pt'];

    private const TEXTS = [
        'ticket.subject'   => ['fr' => 'Votre billet : :title', 'en' => 'Your ticket: :title', 'pt' => 'Seu ingresso: :title'],
        'ticket.show_code' => ['fr' => "Présentez ce code à l'entrée.", 'en' => 'Show this code at the entrance.', 'pt' => 'Apresente este código na entrada.'],
        'ticket.receipt'   => [
            'fr' => 'Reçu n° :id · :ticket · :amount · payé le :date',
            'en' => 'Receipt no. :id · :ticket · :amount · paid on :date',
            'pt' => 'Recibo n.º :id · :ticket · :amount · pago em :date',
        ],

        'refund.subject'   => ['fr' => 'Remboursement : :title', 'en' => 'Refund: :title', 'pt' => 'Reembolso: :title'],
        'refund.event'     => ['fr' => 'votre événement', 'en' => 'your event', 'pt' => 'seu evento'],
        'refund.done'      => [
            'fr' => 'Votre paiement de <b>:amount</b> (reçu n° :id) a été remboursé.',
            'en' => 'Your payment of <b>:amount</b> (receipt no. :id) has been refunded.',
            'pt' => 'Seu pagamento de <b>:amount</b> (recibo n.º :id) foi reembolsado.',
        ],
        'refund.delay'     => [
            'fr' => "Le délai d'affichage sur votre relevé dépend de votre banque, en général quelques jours.",
            'en' => 'How long it takes to appear on your statement depends on your bank, usually a few days.',
            'pt' => 'O prazo para aparecer no seu extrato depende do seu banco, geralmente alguns dias.',
        ],
        'refund.code'      => [
            'fr' => "Le code d'entrée de ce billet n'est plus valable.",
            'en' => 'The entry code for this ticket is no longer valid.',
            'pt' => 'O código de entrada deste ingresso não é mais válido.',
        ],

        'cancel.subject'   => ['fr' => 'Événement annulé : :title', 'en' => 'Event cancelled: :title', 'pt' => 'Evento cancelado: :title'],
        'cancel.hello'     => ['fr' => 'Bonjour :name,', 'en' => 'Hello :name,', 'pt' => 'Olá, :name,'],
        'cancel.intro'     => [
            'fr' => "Nous sommes désolés : l'événement <b>:title</b>:date:city n'aura pas lieu.",
            'en' => 'We are sorry: the event <b>:title</b>:date:city will not take place.',
            'pt' => 'Sentimos muito: o evento <b>:title</b>:date:city não vai acontecer.',
        ],
        'cancel.date'      => ['fr' => ' prévu le <b>:date</b>', 'en' => ' scheduled for <b>:date</b>', 'pt' => ' marcado para <b>:date</b>'],
        'cancel.city'      => ['fr' => ' à :city', 'en' => ' in :city', 'pt' => ' em :city'],
        'cancel.reason'    => ['fr' => 'Motif : :reason', 'en' => 'Reason: :reason', 'pt' => 'Motivo: :reason'],
        'cancel.footer'    => [
            'fr' => "Votre code d'entrée n'est plus valable. Aucun paiement n'a été effectué pour cette inscription.",
            'en' => 'Your entry code is no longer valid. No payment was made for this registration.',
            'pt' => 'Seu código de entrada não é mais válido. Nenhum pagamento foi feito para esta inscrição.',
        ],
    ];

    /** Texte traduit ; les valeurs de $vars sont protégées (e()), le gabarit reste tel quel. */
    public static function t(string $key, ?string $locale, array $vars = []): string
    {
        $text = self::TEXTS[$key][self::normalize($locale)];

        foreach ($vars as $name => $value) {
            $text = str_replace(':' . $name, e((string) $value), $text);
        }

        return $text;
    }

    /** Texte brut (objet d'un e-mail) : aucune protection HTML, les valeurs sont insérées telles quelles. */
    public static function plain(string $key, ?string $locale, array $vars = []): string
    {
        $text = self::TEXTS[$key][self::normalize($locale)];

        foreach ($vars as $name => $value) {
            $text = str_replace(':' . $name, (string) $value, $text);
        }

        return $text;
    }

    /** Montant selon l'usage de la langue : 1 234,50 (fr), 1,234.50 (en), 1.234,50 (pt). */
    public static function money(int $cents, string $currency, ?string $locale): string
    {
        [$dec, $thousands] = match (self::normalize($locale)) {
            'en'    => ['.', ','],
            'pt'    => [',', '.'],
            default => [',', ' '],
        };

        return number_format($cents / 100, $currency === 'XOF' ? 0 : 2, $dec, $thousands) . ' ' . $currency;
    }

    /** fr, en ou pt ; « pt-BR » donne pt ; toute autre valeur donne fr. */
    public static function normalize(?string $locale): string
    {
        $short = strtolower(substr(trim((string) $locale), 0, 2));

        return in_array($short, self::LOCALES, true) ? $short : 'fr';
    }

    /** Langue du visiteur : champ « locale » s'il est envoyé, sinon en-tête Accept-Language (envoyé par le front), sinon fr. */
    public static function fromRequest(Request $request): string
    {
        if ($request->filled('locale')) {
            return self::normalize($request->input('locale'));
        }

        // « pt-BR,pt;q=0.9,en;q=0.8 » : première langue connue, dans l'ordre de l'en-tête
        foreach (explode(',', (string) $request->header('Accept-Language')) as $tag) {
            $short = strtolower(substr(trim($tag), 0, 2));
            if (in_array($short, self::LOCALES, true)) {
                return $short;
            }
        }

        return 'fr';
    }
}
