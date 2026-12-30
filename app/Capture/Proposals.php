<?php

declare(strict_types=1);

namespace App\Capture;

use App\Capture\Models\Opportunity;
use App\Intelligence\Documents\Canvas;
use App\Valuations\BrandPdf;
use App\Valuations\ReportChrome;
use App\Valuations\ReportData;
use Illuminate\Support\Facades\URL;

/**
 * The proposals sent as a PDF of their own. None is sent any more: what an owner gets to read is the draft of the contract
 * (Drafts). This is here for those who already have the link of one, until it runs out.
 */
final class Proposals
{
    private const LINK_DAYS = 60;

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
