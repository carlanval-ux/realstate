<?php

declare(strict_types=1);

namespace App\Valuations;

use App\Communications\Communications;
use Carbon\CarbonInterface;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * E-mail 1 to the person who asked for the valuation (GHL strategy annex B.1 / B.1-R, L-9): the report attached, the
 * interval in the body, the short link to consult and download it (ReportLinks) and ONE button: «Solicitar valoración
 * personalizada». Same tone («tú») and the same invitation as WhatsApp 1 (owner, 21/11/2026); the PDF and the website
 * keep «usted» for now. A «revision» or «error» result sends the notice variant (no figure, no PDF).
 * Replies to this mailbox do not reach GHL, so the text invites to answer the WhatsApp or call.
 * Everything (subject, body, attachment name) goes out in the client's language (ClientLanguage), «tú» or its
 * equivalent; texts in lang/{es,va,en,tr}/valoracion_cliente.php («correo»).
 */
final class ValuationReportMail extends Mailable
{
    public function __construct(
        public readonly ValuationRequest $valuation,
        public readonly ValuationRun $run,
        private readonly ?string $pdf,
        public readonly ?string $link,
        public readonly ?CarbonInterface $linkExpires = null,
    ) {}

    public function language(): string
    {
        return ClientLanguage::of($this->valuation);
    }

    /** Scarce data (InHouseEstimator::limitedNotice()) in the «tú» of the e-mail and the WhatsApp, in the language in use. */
    public static function limited(): string
    {
        return ClientLanguage::t('correo.primera_orientacion');
    }

    /** Automated message: signed by the team, never by an advisor (owner, 21/11/2026). Sender name «CLARTO». */
    public static function signature(): string
    {
        return ClientLanguage::t('correo.firma').' · '.ReportData::PHONE.' · '.ReportData::EMAIL;
    }

    public function subjectLine(): string
    {
        return ClientLanguage::use($this->language(), fn (): string => ClientLanguage::t($this->pdf !== null ? 'correo.asunto' : 'correo.asunto_recibida', ['direccion' => $this->valuation->shortAddress()]));
    }

    /** Plain-text version, also what the communications log keeps (with the link's code shortened). */
    public function plainText(): string
    {
        return ClientLanguage::use($this->language(), function (): string {
            $t = ClientLanguage::t(...);
            $v = $this->vars();
            $ref = (string) $this->valuation->reference;
            $booking = $v['booking'] !== null ? "\n\n".$t('correo.boton').": {$v['booking']}" : '';
            $call = $t('correo.llamada', ['telefono' => ReportData::PHONE]);
            $footer = "\n\n".$t('correo.saludo')."\n".self::signature()."\n\n".self::footer($ref);
            if ($this->pdf === null) {
                return $t('correo.hola', ['nombre' => $v['name']])."\n\n".$t('correo.recibida', ['direccion' => $v['address'], 'ref' => $ref])."\n\n"
                    .($v['no_data'] ? ValuationDelivery::noDataNotice()."\n\n"
                        : ($v['reason'] !== '' ? $v['reason']."\n\n" : '').$t('correo.revisaremos')."\n\n")
                    .$t('correo.elegir_dia').$booking."\n\n".$call.$footer;
            }

            return $t('correo.hola', ['nombre' => $v['name']])."\n\n".$t('correo.lista', ['direccion' => $v['address'], 'ref' => $ref])."\n\n"
                .$t('correo.intervalo_texto', ['min' => $v['min'], 'max' => $v['max']])."\n\n"
                .($this->link !== null
                    ? $t('correo.adjunto_enlace', ['fecha' => $v['until']]).":\n{$this->link}\n\n"
                    : $t('correo.adjunto')."\n\n")
                .($v['limited'] ? self::limited()."\n\n" : ($v['low'] ? $t('correo.pocos_datos')."\n\n" : ''))
                .$t('correo.informativa')."\n\n"
                .$t('correo.vender').$booking."\n\n"
                .$call.$footer;
        });
    }

    /** Footer of Liberu's (transactional) e-mails, annex B.0, in the language in use. */
    public static function footer(?string $reference): string
    {
        $t = ClientLanguage::t(...);

        return 'CLARTO · '.$t('pdf.pie.lema')."\n"
            .$t('pdf.pie.telefono').' '.ReportData::PHONE.' · WhatsApp '.ReportData::WHATSAPP.' · '.$t('pdf.pie.email').' '.ReportData::EMAIL."\n"
            .$t('correo.pie_motivo', ['ref' => (string) $reference])."\n"
            .$t('correo.pie_responsable');
    }

    /** @return array{name: string, address: string, office: string, booking: ?string, until: string, min: string, max: string, low: bool, limited: bool, reason: string, no_data: bool} */
    public function vars(): array
    {
        return ClientLanguage::use($this->language(), function (): array {
            $r = (array) $this->run->result;
            $language = ClientLanguage::current();

            return [
                'name' => strtok(trim((string) ($this->valuation->contact['nombre'] ?? '')), ' ') ?: '',
                'address' => $this->valuation->shortAddress(),
                'office' => $this->valuation->office(),
                'booking' => $this->valuation->visitUrl('correo1'),
                'until' => ClientLanguage::date($this->linkExpires ?? now()->addDays(ReportLinks::days())),
                'min' => isset($r['intervalo']['min']) ? ReportData::eur($r['intervalo']['min']) : '',
                'max' => isset($r['intervalo']['max']) ? ReportData::eur($r['intervalo']['max']) : '',
                'low' => ($r['suficiencia'] ?? null) === 'baja',
                'limited' => ! empty($r['fiabilidad_limitada']),
                // The reason of a review in the client's language (ValuationEngine::clientTexts()); the team's Spanish
                // message only to a Spanish-speaking client.
                'reason' => trim((string) ($language === 'es' ? $this->run->message : ($r['textos_cliente'][$language]['motivo'] ?? ''))),
                'no_data' => ValuationDelivery::noOfficialData($this->run),
            ];
        });
    }

    public function envelope(): Envelope
    {
        $from = (string) config('mail.from.address');   // the panel's outgoing mailbox (info@clarto.es); only the name changes

        return new Envelope(from: $from !== '' ? new \Illuminate\Mail\Mailables\Address($from, 'CLARTO') : null, subject: $this->subjectLine());
    }

    public function headers(): Headers
    {
        return new Headers(text: [Communications::MAIL_HEADER => 'valoracion-'.$this->valuation->reference]);   // logged by ValuationDelivery
    }

    public function content(): Content
    {
        return ClientLanguage::use($this->language(), fn (): Content => new Content(view: 'mail.clarto-valoracion', text: 'mail.clarto-valoracion-texto', with: [
            'r' => (array) $this->run->result,
            'data' => new ReportData($this->valuation, $this->run),
            'hasReport' => $this->pdf !== null,
            'v' => $this->vars(),
            'plain' => $this->plainText(),
            'language' => $this->language(),
            // Composite texts resolved now (the view is rendered after this returns, outside ClientLanguage::use());
            // the view looks up the others with __(…, $language).
            'tx' => [
                'primera_orientacion' => self::limited(),
                'sin_datos' => ValuationDelivery::noDataNotice(),
                'firma' => self::signature(),
                'pie' => self::footer($this->valuation->reference),
                'llamada' => ClientLanguage::t('correo.llamada', ['telefono' => ReportData::PHONE]),
                'hola' => ClientLanguage::t('correo.hola', ['nombre' => $this->vars()['name']]),
                'venta' => ReportData::sales('tu'),
            ],
        ]));
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        $name = ClientLanguage::use($this->language(), fn (): string => ClientLanguage::t('correo.archivo', ['ref' => (string) $this->valuation->reference]));

        return $this->pdf === null ? [] : [
            Attachment::fromData(fn (): string => (string) $this->pdf, $name.'.pdf')->withMime('application/pdf'),
        ];
    }
}
