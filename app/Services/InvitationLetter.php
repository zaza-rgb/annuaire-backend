<?php

namespace App\Services;

use App\Models\EventInvitationRequest;
use App\Support\MailTexts;
use Dompdf\Dompdf;

// Lettre d'invitation nominative en PDF, dans la langue du participant
class InvitationLetter
{
    private const T = [
        'fr' => ['title' => "Lettre d'invitation", 'body' => "Nous avons le plaisir d'inviter :name, de nationalité :nat, titulaire du passeport n° :passport, à participer à l'événement « :event », du :start au :end, à l'adresse suivante : :place.", 'visa' => "Cette lettre ne garantit pas l'obtention du visa. La décision appartient aux autorités consulaires. Elle n'engage aucune prise en charge financière.", 'date' => 'Fait le :date'],
        'en' => ['title' => 'Letter of invitation', 'body' => 'We are pleased to invite :name, nationality :nat, holder of passport no. :passport, to attend the event “:event”, from :start to :end, at the following address: :place.', 'visa' => 'This letter does not guarantee a visa. The decision rests with the consular authorities. It implies no financial support.', 'date' => 'Issued on :date'],
        'pt' => ['title' => 'Carta convite', 'body' => 'Temos o prazer de convidar :name, de nacionalidade :nat, titular do passaporte n.º :passport, para participar do evento “:event”, de :start a :end, no seguinte endereço: :place.', 'visa' => 'Esta carta não garante a obtenção do visto. A decisão cabe às autoridades consulares. Não implica nenhum apoio financeiro.', 'date' => 'Emitida em :date'],
    ];

    public static function pdf(EventInvitationRequest $r): string
    {
        $lang = MailTexts::normalize($r->locale);
        $t = self::T[$lang] ?? self::T['fr'];
        $event = $r->event;
        $country = fn ($c) => class_exists(\Locale::class) ? \Locale::getDisplayRegion('-' . $c, $lang) : $c;

        $body = strtr($t['body'], array_map(fn ($v) => '<b>' . e($v) . '</b>', [
            ':name'     => $r->last_name . ' ' . $r->first_names,
            ':nat'      => $country($r->nationality),
            ':passport' => $r->passport_number,
            ':event'    => $event->title,
            ':start'    => $event->starts_at->format('d/m/Y'),
            ':end'      => $event->ends_at->format('d/m/Y'),
            ':place'    => collect([$event->address, $event->city])->filter()->implode(', '),
        ]));

        $pdf = new Dompdf();
        $pdf->loadHtml('<meta charset="utf-8"><body style="font-family:DejaVu Sans;font-size:12pt;line-height:1.7;margin:30px">'
            . '<h1 style="color:#4b263c">' . e($t['title']) . '</h1><p>' . $body . '</p>'
            . '<p style="background:#fdf1e3;padding:12px">' . e($t['visa']) . '</p>'
            . '<p style="margin-top:50px">' . e(str_replace(':date', now()->format('d/m/Y'), $t['date']))
            . '<br><b>' . e($event->organizer?->name) . '</b></p></body>');
        $pdf->setPaper('A4');
        $pdf->render();

        return $pdf->output();
    }
}
