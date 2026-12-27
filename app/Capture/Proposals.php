<?php

declare(strict_types=1);

namespace App\Capture;

use App\Capture\Models\Appointment;
use App\Capture\Models\Event;
use App\Capture\Models\Message;
use App\Capture\Models\Opportunity;
use App\Capture\Models\Service;
use App\Capture\Models\Settings;
use App\Capture\Models\Text;
use App\Intelligence\Documents\Canvas;
use App\Valuations\BrandPdf;
use App\Valuations\ReportChrome;
use App\Valuations\ReportData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

/**
 * The proposal: whoever had the call says the terms agreed and nothing else. It is written as a PDF, sent by WhatsApp and
 * e-mail, and followed up from the moment it has really gone out, and not before. The words of the message are the
 * company's own text; the document only says what its service says.
 */
final class Proposals
{
    /** The stage of the message it goes out with. */
    public const STAGE = 'propuesta_envio';

    private const LINK_DAYS = 60;

    /** Whether it can be sent from here. */
    public static function ready(Opportunity $on): bool
    {
        return self::missing($on) === null && Service::agreeable($on->team_id)->exists();
    }

    /** The screen a notice about it opens. */
    public static function action(Opportunity $on): string
    {
        return self::ready($on) ? 'propuesta' : 'propuestaEnviada';
    }

    private static function missing(Opportunity $on): ?string
    {
        return match (true) {
            $on->estado === 'encargo' || ! in_array($on->estado, Mandates::FROM, true) => 'cambio_imposible',
            ($refusal = $on->refusal()) !== null => $refusal,
            Text::approved($on->team_id, self::STAGE, $on->campaign->idioma ?? 'es', $on->perfil, $on->campaign_id) === null => 'falta_texto_propuesta',
            default => null,
        };
    }

    /**
     * Everything or nothing: the terms, the result of that appointment and the message in the queue. The same order twice is
     * one; a new one replaces what had not gone out yet.
     *
     * @param  array<string, mixed>  $data  clave (whoever asks for it, once), servicio_id, comision, meses, precio and email
     * @param  ?Appointment  $about  the one it was agreed in, and no other
     *
     * @throws CaptureException
     */
    public static function send(Opportunity $on, array $data, ?int $userId, ?Appointment $about = null): void
    {
        DB::transaction(function () use ($on, $data, $userId, $about): void {
            $on->setRawAttributes(Opportunity::query()->lockForUpdate()->findOrFail($on->getKey())->getAttributes(), true);
            if (($on->propuesta['clave'] ?? null) === $data['clave']) {
                return;
            }
            if (($missing = self::missing($on)) !== null) {
                throw new CaptureException($missing);
            }
            [$service, $terms] = Service::agreed($on->team_id, $data);
            if ($about !== null && ($about->opportunity_id !== $on->getKey() || ! $about->refresh()->unanswered())) {
                throw new CaptureException('cita_ya_respondida');
            }
            $on->messages()->where('estado', 'pendiente')->where('etapa', self::STAGE)->update(['estado' => 'cancelado', 'motivo' => 'otra_propuesta', 'updated_at' => now()]);
            $on->forceFill(['servicio_id' => $service->getKey(), 'email' => filled($data['email'] ?? null) ? mb_strtolower(trim((string) $data['email'])) : $on->email,
                'propuesta' => [...$terms, 'clave' => (string) $data['clave'], 'estado' => 'preparada', 'por' => $userId, 'en' => now()->toIso8601String()]])->save();
            $on->unsetRelation('servicio');
            if ($about !== null) {
                Agenda::result($about, 'propuesta');
                $on->refresh();
            }
            if ($on->propuesta['estado'] === 'preparada') {   // with another appointment ahead that one goes on, and the proposal goes out all the same
                $on->hasAppointmentAhead() ? self::queue($on) : Agenda::after($on, 'propuesta');
            }
        });
    }

    /** @return bool false when there is none with its terms agreed waiting to go out */
    public static function queue(Opportunity $on): bool
    {
        if (($on->propuesta['estado'] ?? null) !== 'preparada') {
            return false;
        }
        $on->forceFill(['propuesta' => [...$on->propuesta, 'estado' => 'en_cola']])->remember(['propuesta_pendiente' => true, 'propuesta_cola' => $on->propuesta['clave']]);
        Sequences::one($on, self::STAGE, 'prop:'.$on->getKey().':'.$on->propuesta['clave'], now());

        return true;
    }

    /** What has become of those in the queue. Asked on every round, so that a failure halfway neither loses the follow-up nor repeats it. */
    public static function settle(Settings $settings): void
    {
        foreach (Opportunity::query()->where('team_id', $settings->team_id)->whereNotNull('analisis->propuesta_cola')->limit(100)->get() as $on) {
            $ways = $on->messages()->where('etapa', self::STAGE)->where('clave', 'like', '%prop:'.$on->getKey().':'.$on->analisis['propuesta_cola'].'%')->pluck('estado');
            $sent = $ways->intersect(Message::SENT)->isNotEmpty();
            if ($sent || $ways->intersect(['pendiente', 'enviando'])->isEmpty()) {
                DB::transaction(fn () => self::done($on, $sent ? 'enviada' : ($ways->contains('simulado') ? 'simulada' : 'sin_enviar')));
            }
        }
    }

    private static function done(Opportunity $on, string $state): void
    {
        $on->remember(['propuesta_cola' => null, ...($state === 'enviada' ? ['propuesta_pendiente' => null] : [])]);
        if (blank($on->propuesta)) {
            return;   // their data is gone
        }
        $on->forceFill(['propuesta' => [...$on->propuesta, 'estado' => $state, ...($state === 'enviada' ? ['enviada_en' => now()->toIso8601String()] : [])]])->save();
        if ($state === 'enviada' && $on->estado === 'negociacion') {
            Agenda::proposalSent($on);

            return;
        }
        Event::log($on->team_id, $state === 'sin_enviar' ? 'error' : 'encargo', 'propuesta_'.$state, $on);
        if ($state === 'sin_enviar' && self::missing($on) !== 'cambio_imposible') {
            Notices::closer($on, 'propuesta_fallida:'.$on->getKey().':'.$on->propuesta['clave'], __('captacion.avisos.propuesta_fallida'), action: self::action($on));
        }
    }

    /** «Enviada · 14/01/2027 12:30» */
    public static function status(Opportunity $on, ?string $locale = null): ?string
    {
        $state = $on->propuesta['estado'] ?? null;
        $at = $on->propuesta['enviada_en'] ?? null;

        return $state === null ? null : implode(' · ', array_filter([__('captacion.propuesta.estados.'.$state, locale: $locale), $at === null ? null : now()->parse($at)->timezone(Clock::TZ)->format('d/m/Y H:i')]));
    }

    /** The PDF without a session, for the owner: signed, for some days, and only the last one they were sent. */
    public static function link(Opportunity $on): ?string
    {
        return blank($on->propuesta['clave'] ?? null) ? null : URL::temporarySignedRoute('captacion.propuesta', now()->addDays(self::LINK_DAYS), ['opportunity' => $on->getKey(), 'clave' => $on->propuesta['clave']]);
    }

    public static function pdf(Opportunity $on): string
    {
        $t = fn (string $key, array $with = []): string => __('captacion.propuesta.'.$key, $with, 'es');
        $terms = (array) $on->propuesta;
        $euros = fn (float $amount): string => number_format($amount, fmod($amount, 1.0) === 0.0 ? 0 : 2, ',', '.').' €';
        $percent = fn (float $n): string => rtrim(rtrim(number_format($n, 2, ',', ''), '0'), ',').' %';
        $date = now()->parse($terms['en'])->timezone(Clock::TZ)->format('d/m/Y');
        $c = new Canvas(new BrandPdf(), function (BrandPdf $pdf) use ($t, $date): void {
            ReportChrome::header($pdf, mb_strtoupper($t('titulo')), $date);
            $pdf->rect(0, ReportChrome::FOOTER_TOP, BrandPdf::W, BrandPdf::H - ReportChrome::FOOTER_TOP, ReportChrome::SAND);
            $pdf->rect(0, ReportChrome::FOOTER_TOP, BrandPdf::W, 2, ReportChrome::ORANGE);
            $pdf->text(Canvas::LEFT, 812, 'CLARTO SOLUTIONS, S.L. · '.ReportData::PHONE.' · '.ReportData::EMAIL, 'text', 8.4, ReportChrome::SECONDARY);
        });
        $c->newPage();
        $c->heading($t('para', ['inmueble' => __('captacion.inmuebles.'.($on->lead?->tipo ?? 'otro'), locale: 'es'), 'municipio' => $on->town() ?? '']));
        $c->paragraph(implode(' · ', array_filter([$on->person() ? (string) str((string) $on->person())->trim()->before(' ') : null, $on->reference(), $on->responsable ? $t('asesor', ['nombre' => $on->responsable->name]) : null])), 'text', 10, Canvas::MUTED);
        $c->y += 10;
        $c->table([[$t('concepto'), 1.1], [$t('lo_acordado'), 2]], array_map(fn (array $row): array => [[$row[0], 'text-bold'], $row[1]], array_values(array_filter([
            [$t('servicio'), $terms['servicio']],
            filled($terms['alcance']) ? [$t('incluye'), $terms['alcance']] : null,
            [$t('honorarios'), $t('honorarios_de', ['pct' => $percent($terms['comision'])])],
            [$t('precio'), $euros($terms['precio'])],
            [$t('importe'), $t('importe_de', ['importe' => $euros(round($terms['precio'] * $terms['comision'] / 100, 2))])],
            [$t('duracion'), trans_choice('captacion.propuesta.meses', $terms['meses'], ['n' => $terms['meses']], 'es').($terms['exclusiva'] ? ', '.$t('en_exclusiva') : '')],
            $terms['exclusiva'] && $terms['penalizacion'] ? [$t('salida'), $t('salida_de', ['pct' => $percent($terms['penalizacion'])])] : null,
        ]))), 10.5);
        $c->y += 14;
        $c->paragraph($t('nota'), 'text', 9.5, Canvas::MUTED);

        return $c->pdf->output($t('titulo').' · '.$on->reference());
    }
}
