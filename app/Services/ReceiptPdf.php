<?php

namespace App\Services;

use App\Models\EventOrder;
use App\Support\MailTexts;
use Dompdf\Dompdf;

// Reçu de paiement d'un billet, en PDF, dans la langue choisie à l'achat.
class ReceiptPdf
{
    private const T = [
        'fr' => ['title' => 'Reçu de paiement', 'number' => 'Reçu n°', 'date' => 'Date', 'event' => 'Événement', 'ticket' => 'Billet',
                 'buyer' => 'Acheteur', 'email' => 'E-mail', 'method' => 'Payé par', 'total' => 'Total payé', 'order' => 'Commande n°'],
        'en' => ['title' => 'Payment receipt', 'number' => 'Receipt no.', 'date' => 'Date', 'event' => 'Event', 'ticket' => 'Ticket',
                 'buyer' => 'Buyer', 'email' => 'E-mail', 'method' => 'Paid with', 'total' => 'Total paid', 'order' => 'Order no.'],
        'pt' => ['title' => 'Recibo de pagamento', 'number' => 'Recibo n.º', 'date' => 'Data', 'event' => 'Evento', 'ticket' => 'Ingresso',
                 'buyer' => 'Comprador', 'email' => 'E-mail', 'method' => 'Pago com', 'total' => 'Total pago', 'order' => 'Pedido n.º'],
    ];

    public static function number(EventOrder $order): string
    {
        return 'AP-' . str_pad((string) $order->id, 6, '0', STR_PAD_LEFT);
    }

    public static function pdf(EventOrder $order): string
    {
        $lang = MailTexts::normalize($order->locale);
        $t = self::T[$lang] ?? self::T['fr'];
        $p = $order->participant ?? [];
        $buyer = trim(($p['last_name'] ?? '') . ' ' . ($p['first_names'] ?? ''));

        $rows = [
            $t['event']  => $order->event?->title,
            $t['ticket'] => $order->ticket_name,
            $t['buyer']  => $buyer,
            $t['email']  => $order->email,
            $t['method'] => PayementGateway::handles($order) ? 'Mobile Money' : 'Stripe',
            $t['order']  => $order->id,
            $t['date']   => ($order->paid_at ?? $order->updated_at)?->format('d/m/Y H:i'),
        ];

        $html = '<meta charset="utf-8"><body style="font-family:DejaVu Sans;font-size:11pt;color:#222;margin:30px">'
            . '<div style="border-bottom:3px solid #c96a43;padding-bottom:10px;margin-bottom:24px">'
            . '<span style="font-size:20pt;color:#4b263c"><b>afro</b><span style="color:#c96a43"><b>ponte</b></span></span>'
            . '<span style="float:right;text-align:right"><b>' . e($t['title']) . '</b><br>' . e($t['number']) . ' ' . e(self::number($order)) . '</span></div>'
            . '<table style="width:100%;border-collapse:collapse">';
        foreach ($rows as $label => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $html .= '<tr><td style="padding:8px 0;border-bottom:1px solid #eadfe6;color:#6b5a66;width:35%">' . e($label)
                . '</td><td style="padding:8px 0;border-bottom:1px solid #eadfe6">' . e((string) $value) . '</td></tr>';
        }
        $html .= '</table><p style="margin-top:26px;font-size:15pt;text-align:right"><span style="color:#6b5a66;font-size:11pt">'
            . e($t['total']) . '</span> <b>' . e(MailTexts::money($order->amount_cents, $order->currency, $lang)) . '</b></p></body>';

        $pdf = new Dompdf();
        $pdf->loadHtml($html);
        $pdf->setPaper('A4');
        $pdf->render();

        return $pdf->output();
    }
}
