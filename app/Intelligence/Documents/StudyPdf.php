<?php

declare(strict_types=1);

namespace App\Intelligence\Documents;

use App\Intelligence\Data\Contracts\Provenance;
use App\Intelligence\Data\Models\Source;
use App\Support\Brand;
use App\Valuations\BrandPdf;
use App\Valuations\ReportChrome;
use App\Valuations\ReportData;
use Carbon\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * The PDF of a validated study, with the professional standard of docs/clarto/inteligencia-inmobiliaria.md §5.1:
 * cover, executive summary, property, market, comparables, value conclusion, methodology and sources, warnings.
 * «estudio_mercado» and «informe_valoracion» are the full documents (#195); «dosier_propietario» (#199) reuses the
 * summary, market, comparables and value in a short form and keeps every warning. Static texts come from
 * lang/{es,va,en,tr}/inteligencia_informes.php; figures and free texts only from the StudyReport.
 *
 * Drawn twice: the first pass counts the pages for «página n de N».
 */
final class StudyPdf
{
    private Canvas $c;

    private int $total = 0;

    private function __construct(private readonly StudyReport $r) {}

    public static function render(StudyReport $report): string
    {
        $pdf = new self($report);
        $pdf->draw();
        $pdf->total = $pdf->c->pdf->pageCount();

        return $pdf->draw();
    }

    public static function filename(StudyReport $report): string
    {
        return 'CLARTO-'.str_replace('_', '-', $report->document).'-'.$report->study->getKey().'-v'.$report->study->version.'-'.$report->locale.'.pdf';
    }

    private function draw(): string
    {
        $this->c = new Canvas(new BrandPdf(), fn (BrandPdf $pdf, int $n) => $this->decorate($pdf, $n));
        $short = $this->r->document === 'dosier_propietario';
        $this->cover();
        $this->c->newPage();
        $this->summary($short);
        if ($this->r->isValuation() || isset($this->r->r['inmueble'])) {
            $this->property($short);
        }
        $this->market($short);
        $this->comparables($short);
        if ($this->r->isValuation()) {
            $this->conclusion($short);
        }
        if ($short) {
            $this->c->heading($this->t('dosier.siguiente'));
            $this->c->paragraph($this->t('dosier.siguiente_texto'), 'text', 10);
        } else {
            $this->methodology();
        }
        $this->warnings();

        $study = $this->r->study;

        return $this->c->pdf->output($this->t('documentos.'.$this->r->document).' · '.$this->place(),
            'CLARTO inteligencia · estudio '.$study->getKey().' v'.$study->version.' · '.($study->metodologia_version ?? '—').' · '.$this->r->locale.' · '.substr($this->r->fingerprint(), 0, 16));
    }

    // ── Sections ─────────────────────────────────────────────────────────────────────────────────────────────

    /** 1. Cover: document type, property or zone, date, version and the professional who validated it. */
    private function cover(): void
    {
        $pdf = $this->c->pdf;
        $pdf->addPage();
        $pdf->rect(0, 0, BrandPdf::W, BrandPdf::H, ReportChrome::CREAM);
        $pdf->vector(Brand::LOGO_REPORT, Canvas::LEFT, 54, 34);
        $pdf->rect(Canvas::LEFT, 112, 60, 5, ReportChrome::ORANGE);
        $pdf->text(Canvas::LEFT, 150, $this->t('portada.eyebrow'), 'heading', 9, ReportChrome::ORANGE_TEXT, 1.4);
        $y = 158.0;
        foreach ($pdf->wrap($this->t('documentos.'.$this->r->document), 'display', 34, Canvas::RIGHT - Canvas::LEFT) as $line) {
            $y += 40;
            $pdf->text(Canvas::LEFT, $y, $line, 'display', 34, ReportChrome::GREEN);
        }
        $y += 14;
        foreach ($pdf->wrap($this->place(), 'text', 13, Canvas::RIGHT - Canvas::LEFT) as $line) {
            $y += 19;
            $pdf->text(Canvas::LEFT, $y, $line, 'text', 13, ReportChrome::NAVY);
        }
        $y += 26;
        $photo = $this->photo();
        if ($photo !== null) {
            $pdf->jpegCover($photo, Canvas::LEFT, $y, Canvas::RIGHT - Canvas::LEFT, 230, 0.5, 0.5, 14);
            $pdf->text(Canvas::LEFT, $y + 244, $this->t('inmueble.foto'), 'text', 7.5, Canvas::MUTED);
            $y += 262;
        }
        $study = $this->r->study;
        $rows = [
            [$this->t('portada.fecha'), $this->date($study->validado_en)],
            [$this->t('portada.estudio'), '#'.$study->getKey().' · '.$this->t('portada.version').' '.$study->version],
            [$this->t('portada.valida'), trim(($this->r->validator ?? '—').' '.$this->t('portada.valida_el', ['fecha' => $this->date($study->validado_en)]))],
        ];
        $top = max($y, 560.0);
        $pdf->roundRect(Canvas::LEFT, $top, Canvas::RIGHT - Canvas::LEFT, 22 + 20 * count($rows), 12, 'FFFFFF');
        foreach ($rows as $i => [$label, $value]) {
            $pdf->text(Canvas::LEFT + 18, $top + 26 + 20 * $i, $label, 'heading', 9, ReportChrome::DARK);
            $pdf->text(Canvas::LEFT + 150, $top + 26 + 20 * $i, $value, 'text', 9.5, ReportChrome::NAVY);
        }
        $pdf->paragraph(Canvas::LEFT, 770, Canvas::RIGHT - Canvas::LEFT, $this->t('portada.confidencial'), 'text', 8, Canvas::MUTED);
        $this->band($pdf, 18);
        $pdf->textRight(Canvas::RIGHT, 826, $this->t('pie.lema'), 'heading', 9, ReportChrome::ORANGE_TEXT);
    }

    /** 2. Executive summary: conclusion, main figure or range, confidence and the key points. */
    private function summary(bool $short): void
    {
        $c = $this->c;
        $res = $this->r->r;
        $c->heading($this->t('secciones.resumen'));
        if ($short) {
            $c->paragraph($this->t('dosier.intro'), 'text', 10, Canvas::MUTED);
        }
        $c->room(96);
        $top = $c->y;
        $c->pdf->roundRect(Canvas::LEFT, $top, Canvas::RIGHT - Canvas::LEFT, 84, 14, ReportChrome::DARK);
        if ($this->r->isValuation()) {
            $c->pdf->text(Canvas::LEFT + 18, $top + 22, $this->upper($this->t('resumen.cifra_valor')), 'heading', 8, ReportChrome::ORANGE_LIGHT, 1.2);
            $c->pdf->text(Canvas::LEFT + 18, $top + 52, $this->eur($res['cifras']['central']), 'display', 26, 'FFFFFF');
            $c->pdf->text(Canvas::LEFT + 18, $top + 72, $this->t('resumen.intervalo').': '.$this->eur($res['cifras']['min']).' – '.$this->eur($res['cifras']['max'])
                .' · '.$this->num($res['cifras']['eur_m2']).' €/m² · '.$this->t('marcas.estimado'), 'text', 9, 'FFFFFF');
        } else {
            $main = $res['mercado']['indicadores'][0];
            $c->pdf->text(Canvas::LEFT + 18, $top + 22, $this->upper($this->r->text($main['nombre'])), 'heading', 8, ReportChrome::ORANGE_LIGHT, 1.2);
            $c->pdf->text(Canvas::LEFT + 18, $top + 52, $this->value($main['valor'], $main['unidad'] ?? ''), 'display', 26, 'FFFFFF');
            $c->pdf->text(Canvas::LEFT + 18, $top + 72, $this->mark($main['procedencia']).' · '.$this->sourceName($main['fuente']).' · '.$main['periodo'], 'text', 9, 'FFFFFF');
        }
        $c->pdf->textRight(Canvas::RIGHT - 18, $top + 22, $this->upper($this->t('resumen.confianza')), 'heading', 8, ReportChrome::ORANGE_LIGHT, 1.2);
        $c->pdf->textRight(Canvas::RIGHT - 18, $top + 46, $this->t('confianza.'.$res['confianza']), 'display', 16, 'FFFFFF');
        $c->y = $top + 98;
        $c->subheading($this->t('resumen.conclusion'));
        $c->paragraph($this->r->text($res['conclusion']), 'text', 10);
        $c->subheading($this->t('resumen.claves'));
        $c->bullets(array_slice($this->r->texts($res['claves']), 0, 5), 9.6);
    }

    /** 3. Property: data with the origin of each, the three surfaces apart, and discrepancies. */
    private function property(bool $short): void
    {
        $c = $this->c;
        $p = (array) ($this->r->r['inmueble'] ?? []);
        $c->heading($this->t('secciones.inmueble'));
        $rows = [
            [$this->t('inmueble.direccion'), $this->r->text($p['direccion'] ?? ''), ''],
            [$this->t('inmueble.municipio'), $this->r->text($p['municipio'] ?? ''), ''],
        ];
        foreach ((array) ($p['datos'] ?? []) as $field) {
            $rows[] = [$this->fieldLabel((string) ($field['campo'] ?? '')), $this->scalar($field['valor'] ?? null), $this->origin($field['origen'] ?? null)];
        }
        $c->table([[$this->t('inmueble.dato'), 3], [$this->t('inmueble.valor'), 4], [$this->t('inmueble.origen'), 3]], $rows);
        $c->subheading($this->t('inmueble.superficies'));
        $surfaces = [];
        foreach (['construida', 'util', 'catastral'] as $kind) {
            $s = $p['superficies'][$kind] ?? null;
            $surfaces[] = [$this->t('inmueble.'.$kind), $s !== null && ($s['valor'] ?? null) !== null ? $this->num($s['valor'], 2).' m²' : $this->t('inmueble.sin_dato'), $this->origin($s['origen'] ?? null)];
        }
        $c->table([[$this->t('inmueble.superficie'), 3], [$this->t('inmueble.valor'), 4, 'r'], [$this->t('inmueble.origen'), 3]], $surfaces);
        $c->paragraph($this->t('inmueble.nota_superficies'), 'text', 8, Canvas::MUTED);
        if (! $short) {
            $c->subheading($this->t('inmueble.discrepancias'));
            $found = $this->r->texts($p['discrepancias'] ?? []);
            $found === [] ? $c->paragraph($this->t('inmueble.sin_discrepancias'), 'text', 9) : $c->bullets($found);
        }
    }

    /** 4. Market: area (schematic map), indicators with their sheet, official trend, micro-markets, distribution. */
    private function market(bool $short): void
    {
        $c = $this->c;
        $m = (array) $this->r->r['mercado'];
        $c->heading($this->t('secciones.mercado'));
        $c->subheading($this->t('mercado.ambito'));
        $radius = isset($m['ambito']['radio_m']) ? (float) $m['ambito']['radio_m'] : null;
        $c->paragraph($this->r->text($m['ambito']['descripcion']).($radius !== null ? ' · '.$this->t('mercado.radio', ['metros' => $this->num($radius)]) : ''), 'text', 9.5);
        $points = [];
        foreach ([...$this->r->included, ...($short ? [] : $this->r->excluded)] as $i => $row) {
            if ($row['lat'] !== null && $row['lng'] !== null) {
                $points[] = [$row['lat'], $row['lng'], (string) ($row['incluido'] ? array_search($row, $this->r->included, true) + 1 : '×'), $row['incluido']];
            }
        }
        $inmueble = (array) ($this->r->r['inmueble'] ?? []);
        $subject = isset($inmueble['lat'], $inmueble['lng']) ? [(float) $inmueble['lat'], (float) $inmueble['lng']] : null;
        if (count($points) + ($subject !== null ? 1 : 0) >= 2) {
            $c->room(280);
            $c->subheading($this->t('mercado.mapa'));
            $c->sketchMap($subject, $points, $radius, $this->r->locale === 'tr' ? 'K' : 'N');
            $c->paragraph($this->t('mercado.mapa_nota'), 'text', 7.8, Canvas::MUTED);
        }

        $c->subheading($this->t('mercado.indicadores'));
        $rows = [];
        foreach ($m['indicadores'] as $ind) {
            $italic = ($ind['procedencia'] ?? '') === Provenance::Proyectado->value;
            $rows[] = [$this->r->text($ind['nombre']), [$this->value($ind['valor'], $ind['unidad'] ?? ''), $italic ? 'serif-italic' : 'text-bold'], $this->mark($ind['procedencia']),
                $this->sourceName($ind['fuente']), (string) $ind['periodo'], isset($ind['muestra']) ? $this->num($ind['muestra']) : '—', $this->t('fiabilidad.'.$ind['fiabilidad'])];
        }
        $c->table([[$this->t('mercado.indicador'), 3.2], [$this->t('mercado.valor'), 2, 'r'], [$this->t('mercado.marca'), 1.6], [$this->t('mercado.fuente'), 2.2],
            [$this->t('mercado.periodo'), 1.3], [$this->t('mercado.muestra'), 1.2, 'r'], [$this->t('mercado.fiabilidad'), 1.3]], $rows);
        if (! $short) {
            $c->subheading($this->t('mercado.fichas'));
            $c->bullets(array_map(fn (array $ind): string => $this->t('mercado.ficha', [
                'nombre' => $this->r->text($ind['nombre']), 'definicion' => rtrim($this->r->text($ind['definicion']), '.').'.', 'fuente' => $this->sourceName($ind['fuente']),
                'periodo' => $ind['periodo'], 'muestra' => isset($ind['muestra']) ? $this->num($ind['muestra']) : '—', 'fiabilidad' => $this->t('fiabilidad.'.$ind['fiabilidad']),
            ]), $m['indicadores']), 8.4);
        }

        $trend = $m['evolucion'] ?? null;
        if (! $short && is_array($trend) && count((array) ($trend['serie'] ?? [])) >= 2) {
            $unit = (string) ($trend['unidad'] ?? '');
            $c->room(200);
            $c->subheading($this->t('mercado.evolucion').': '.$this->r->text($trend['nombre'] ?? ''));
            $c->lineChart(array_map(fn (array $p): array => [(string) $p['periodo'], (float) $p['valor']], array_values($trend['serie'])), fn (float $v): string => $this->value($v, $unit));
            $c->paragraph($this->mark($trend['procedencia'] ?? 'oficial').' · '.$this->sourceName((string) ($trend['fuente'] ?? '')), 'text', 7.8, Canvas::MUTED);
        }

        $micro = (array) ($m['micromercados'] ?? []);
        if (! $short) {
            $c->room(40 + 24 * max(1, count($micro)));
            $c->subheading($this->t('mercado.micromercados'));
            if ($micro === []) {
                $c->paragraph($this->t('mercado.sin_micromercados'), 'text', 9);
            } else {
                $c->bars(array_map(fn (array $x): array => [$this->r->text($x['nombre']).(isset($x['muestra']) ? ' (n='.$x['muestra'].')' : ''), (float) $x['valor'], $this->value($x['valor'], $x['unidad'] ?? '')], $micro));
                $c->paragraph(implode(' · ', array_unique(array_map(fn (array $x): string => $this->sourceName((string) ($x['fuente'] ?? '')), $micro))), 'text', 7.8, Canvas::MUTED);
            }
        }

        $values = array_values(array_filter(array_column($this->r->included, 'eur_m2'), fn ($v): bool => $v !== null));
        if (! $short && count($values) >= 3) {
            $c->room(180);
            $c->subheading($this->t('mercado.distribucion'));
            $c->histogram($values, min(6, max(3, (int) ceil(sqrt(count($values))))), fn (float $v): string => $this->num($v));
        }
    }

    /** 5. Comparables: similarity, adjustments, included and excluded with the reason; a withdrawn listing is never a sale. */
    private function comparables(bool $short): void
    {
        $c = $this->c;
        if ($this->r->included === [] && $this->r->excluded === []) {
            return;
        }
        $c->heading($this->t('secciones.comparables'));
        $included = $short ? array_slice($this->r->included, 0, 8) : $this->r->included;
        $rows = [];
        foreach ($included as $i => $row) {
            $rows[] = [(string) ($i + 1), $this->t('comparables.'.$row['tipo']).($row['dormitorios'] !== null ? ' · '.$row['dormitorios'].'d' : ''), $row['zona'] ?: '—',
                $row['precio'] !== null ? $this->eur($row['precio']) : '—', $row['superficie'] !== null ? $this->num($row['superficie']) : '—',
                $row['eur_m2'] !== null ? $this->num($row['eur_m2']) : '—', $this->date($row['fecha']),
                $row['puntuacion'] !== null ? $this->num($row['puntuacion']).' %' : '—', $this->adjustments($row['ajustes']),
                $this->citation($row['cita']).($row['procedencia'] instanceof Provenance ? ' · '.$this->mark($row['procedencia']->value) : '')];
        }
        $c->subheading($this->t('comparables.tabla'));
        $c->table([[$this->t('comparables.n'), 0.6, 'c'], [$this->t('comparables.tipo'), 1.8], [$this->t('comparables.zona'), 1.7], [$this->t('comparables.precio'), 1.7, 'r'],
            [$this->t('comparables.superficie'), 0.9, 'r'], [$this->t('comparables.eur_m2'), 1.1, 'r'], [$this->t('comparables.fecha'), 1.4], [$this->t('comparables.similitud'), 1.2, 'r'],
            [$this->t('comparables.ajustes'), 2.2], [$this->t('comparables.fuente'), 2]], $rows, 7.6);
        $c->paragraph($this->t('comparables.nota'), 'text', 7.8, Canvas::MUTED);
        if ($this->r->audience === StudyReport::TEAM && $this->r->withheld > 0) {
            $c->paragraph($this->t('comparables.retirados_cliente', ['n' => $this->r->withheld]), 'text-bold', 8, ReportChrome::ORANGE_TEXT);
        }
        if ($short) {
            return;
        }
        $c->subheading($this->t('comparables.excluidos'));
        if ($this->r->excluded === []) {
            $c->paragraph($this->t('comparables.sin_excluidos'), 'text', 9);

            return;
        }
        $c->table([[$this->t('comparables.tipo'), 1.6], [$this->t('comparables.zona'), 1.6], [$this->t('comparables.precio'), 1.5, 'r'], [$this->t('comparables.eur_m2'), 1, 'r'],
            [$this->t('comparables.fuente'), 1.6], [$this->t('comparables.motivo'), 4]], array_map(fn (array $row): array => [
                $this->t('comparables.'.$row['tipo']), $row['zona'] ?: '—', $row['precio'] !== null ? $this->eur($row['precio']) : '—',
                $row['eur_m2'] !== null ? $this->num($row['eur_m2']) : '—', $this->citation($row['cita']), $row['motivo'] !== '' ? $row['motivo'] : '—',
            ], $this->r->excluded), 7.6);
    }

    /** 6. Value conclusion: the three scenarios, the range and the asking-price simulator (projections in italics). */
    private function conclusion(bool $short): void
    {
        $c = $this->c;
        $v = $this->r->r['cifras'];
        $c->heading($this->t('secciones.valor'));
        $c->room(130);
        $c->subheading($this->t('valor.escenarios'));
        $scenarios = ['venta_rapida', 'mercado', 'aspiracional'];
        $c->bars(array_map(fn (string $k): array => [$this->t('valor.'.$k), (float) $v['escenarios'][$k], $this->eur($v['escenarios'][$k])], $scenarios), 1, 20);
        $c->paragraph($this->t('valor.intervalo', ['min' => $this->eur($v['min']), 'max' => $this->eur($v['max']), 'eur_m2' => $this->num($v['eur_m2'])]).' · '.$this->t('marcas.estimado'), 'text-bold', 9.5, ReportChrome::DARK);
        $simulator = (array) ($this->r->r['simulador'] ?? []);
        if ($simulator !== []) {
            $c->subheading($this->t('valor.simulador'));
            $c->table([[$this->t('valor.precio_salida'), 2, 'r'], [$this->t('valor.plazo'), 2, 'r'], [$this->t('valor.probabilidad'), 2, 'r']],
                array_map(fn (array $s): array => [$this->eur($s['precio']), [$this->t('valor.meses', ['n' => $this->num($s['plazo_meses'] ?? 0)]), 'serif-italic'],
                    [isset($s['probabilidad']) ? $this->num((float) $s['probabilidad'] * 100).' %' : '—', 'serif-italic']], $simulator));
            $c->paragraph($this->t('valor.proyeccion'), 'serif-italic', 8, Canvas::MUTED);
        }
        $c->paragraph($this->t('valor.nota'), 'text', 8, Canvas::MUTED);
    }

    /** 7. Methodology and sources: method version, description, sources with licence and attribution, limitations. */
    private function methodology(): void
    {
        $c = $this->c;
        $m = (array) $this->r->r['metodologia'];
        $study = $this->r->study;
        $c->heading($this->t('secciones.metodologia'));
        if ($study->metodologia_version !== null) {
            $c->paragraph($this->t('metodologia.version', ['version' => $study->metodologia_version]), 'text-bold', 9.5);
        }
        $c->paragraph($this->r->text($m['descripcion']), 'text', 9.5);
        $c->paragraph($this->t('metodologia.marcas'), 'text', 8.6, Canvas::MUTED);
        $c->subheading($this->t('metodologia.fuentes'));
        $c->bullets(array_values(array_map(fn (Source $s): string => $this->t('metodologia.fuente_linea', [
            'nombre' => $s->nombre, 'tipo' => (string) ($s->tipo_dato ?? '—'), 'licencia' => (string) ($s->licencia ?? $this->t('metodologia.sin_licencia')),
        ]).($s->atribucion ? ' '.$this->t('metodologia.atribucion', ['atribucion' => $s->atribucion]) : ''), $this->r->sources)), 8.6);
        $limits = $this->r->texts($m['limitaciones'] ?? []);
        if ($limits !== []) {
            $c->subheading($this->t('metodologia.limitaciones'));
            $c->bullets($limits, 8.6);
        }
        $c->paragraph($this->t('metodologia.trazabilidad', ['id' => $study->getKey(), 'version' => $study->version, 'huella' => substr($this->r->fingerprint(), 0, 16)]), 'text', 7.6, Canvas::MUTED);
    }

    /** 8. Warnings: not an official appraisal (Orden ECO/805/2003), estimates and projections, no simulated data. */
    private function warnings(): void
    {
        $c = $this->c;
        $c->heading($this->t('secciones.advertencias'));
        $c->bullets(array_map(fn (string $k): string => $this->t('advertencias.'.$k), ['no_tasacion', 'estimados', 'datos', 'simulados', 'vigencia']), 8.8);
        if ($this->r->simulated) {
            $c->paragraph($this->t('simulado.aviso'), 'text-bold', 9, ReportChrome::ORANGE_TEXT);
        }
    }

    // ── Page furniture ───────────────────────────────────────────────────────────────────────────────────────

    private function decorate(BrandPdf $pdf, int $n): void
    {
        ReportChrome::header($pdf, $this->upper($this->t('documentos.'.$this->r->document)), $this->place().' · '.$this->date($this->r->study->validado_en));
        $this->band($pdf, 66);
        $pdf->rect(0, ReportChrome::FOOTER_TOP, BrandPdf::W, BrandPdf::H - ReportChrome::FOOTER_TOP, ReportChrome::SAND);
        $pdf->rect(0, ReportChrome::FOOTER_TOP, BrandPdf::W, 2, ReportChrome::ORANGE);
        $x = Canvas::LEFT;
        foreach ([
            [$this->t('pie.telefono'), ReportData::PHONE, 'tel:+34'.preg_replace('/\D/', '', ReportData::PHONE)],
            [$this->t('pie.whatsapp'), ReportData::WHATSAPP, 'https://wa.me/34'.preg_replace('/\D/', '', ReportData::WHATSAPP)],
            [$this->t('pie.email'), ReportData::EMAIL, 'mailto:'.ReportData::EMAIL],
        ] as [$label, $value, $url]) {
            $labelWidth = $pdf->width($label.' ', 'heading', 9);
            $width = $labelWidth + $pdf->width($value, 'text-bold', 9);
            $pdf->text($x, 808, $label, 'heading', 9, ReportChrome::DARK);
            $pdf->text($x + $labelWidth, 808, $value, 'text-bold', 9, ReportChrome::NAVY);
            $pdf->link($x, 798, $width, 14, $url);
            $x += $width + 22;
        }
        $pdf->textRight(Canvas::RIGHT, 808, ReportData::WEB, 'heading', 9, ReportChrome::DARK);
        $page = $this->total > 0 ? ' · '.$this->t('pie.pagina', ['n' => $n, 'total' => $this->total]) : '';
        $pdf->text(Canvas::LEFT, 826, $this->t('pie.aviso').$page, 'text', 7.8, ReportChrome::SECONDARY);
        $pdf->textRight(Canvas::RIGHT, 826, $this->t('pie.lema'), 'heading', 8.5, ReportChrome::ORANGE_TEXT);
    }

    /** Simulated data or an internal document: a band on every page that cannot be missed. */
    private function band(BrandPdf $pdf, float $y): void
    {
        if (! $this->r->simulated && $this->r->audience === StudyReport::THIRD_PARTY) {
            return;
        }
        $pdf->rect(0, $y, BrandPdf::W, 16, ReportChrome::ORANGE);
        $pdf->textCenter(BrandPdf::W / 2, $y + 11.5, $this->t($this->r->simulated ? 'simulado.banda' : 'revision.banda'), 'heading', 8, 'FFFFFF', 1);
    }

    // ── Formatting ───────────────────────────────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $replace */
    private function t(string $key, array $replace = []): string
    {
        return __('inteligencia_informes.'.$key, $replace, $this->r->locale);
    }

    /** Upper case that keeps Turkish dotted i (i → İ, ı → I). */
    private function upper(string $text): string
    {
        return mb_strtoupper($this->r->locale === 'tr' ? strtr($text, ['i' => 'İ']) : $text);
    }

    private function place(): string
    {
        $p = (array) ($this->r->r['inmueble'] ?? []);
        if (! empty($p['direccion'])) {
            return trim($this->r->text($p['direccion']).', '.$this->r->text($p['municipio'] ?? ''), ', ');
        }

        return $this->r->text($this->r->r['mercado']['ambito']['descripcion'] ?? ($this->r->study->titulo ?? ''));
    }

    private function num(mixed $value, int $decimals = 0): string
    {
        [$dec, $thousands] = $this->r->locale === 'en' ? ['.', ','] : [',', '.'];

        return number_format((float) $value, $decimals, $dec, $thousands);
    }

    private function eur(mixed $value): string
    {
        return $this->r->locale === 'en' ? '€'.$this->num($value) : $this->num($value).' €';
    }

    /** A figure with its unit: € and €/m² without decimals, % with one, anything else with up to two. */
    private function value(mixed $value, string $unit): string
    {
        return match (true) {
            $unit === '€' => $this->eur($value),
            $unit === '%' => $this->num($value, 1).' %',
            str_starts_with($unit, '€') => $this->num($value).' '.$unit,
            default => rtrim(rtrim($this->num($value, 2), '0'), ',.').($unit !== '' ? ' '.$unit : ''),
        };
    }

    private function date(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return ($value instanceof \DateTimeInterface ? Carbon::instance($value) : Carbon::parse((string) $value))->timezone('Europe/Madrid')->format('d/m/Y');
    }

    private function mark(string $provenance): string
    {
        return Provenance::tryFrom($provenance) !== null ? $this->t('marcas.'.$provenance) : $provenance;
    }

    private function origin(mixed $origin): string
    {
        $origin = (string) $origin;

        return $origin === '' ? '—' : (trans()->has('inteligencia_informes.origenes.'.$origin, $this->r->locale) ? $this->t('origenes.'.$origin) : $origin);
    }

    private function fieldLabel(string $field): string
    {
        return trans()->has('inteligencia_informes.campos.'.$field, $this->r->locale) ? $this->t('campos.'.$field) : $field;
    }

    private function scalar(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $this->t($value ? 'inmueble.si' : 'inmueble.no'),
            is_int($value) => (string) $value,
            is_float($value) => $this->num($value, floor($value) !== $value ? 2 : 0),
            is_array($value) => $this->r->text($value),
            default => (string) ($value ?? '—'),
        };
    }

    /** @param string|list<string> $key a source key, or several */
    private function sourceName(string|array $key): string
    {
        return implode(', ', array_map(fn (string $k): string => ($this->r->sources[$k] ?? null)->nombre ?? $k, (array) $key));
    }

    /** @param array{nombre: string, manual: bool} $citation */
    private function citation(array $citation): string
    {
        return $citation['nombre'].($citation['manual'] ? ', '.$this->t('comparables.consulta_manual') : '');
    }

    /** @param list<array{0: string, 1: float}> $adjustments a factor of block 3 comes as «factor:<key>» */
    private function adjustments(array $adjustments): string
    {
        if ($adjustments === []) {
            return $this->t('comparables.sin_ajustes');
        }

        return implode('; ', array_map(fn (array $a): string => (str_starts_with($a[0], 'factor:') ? $this->t('comparables.factores.'.substr($a[0], 7)) : $a[0]).' '.($a[1] >= 0 ? '+' : '–').$this->num(abs($a[1]), abs($a[1]) < 10 && floor(abs($a[1])) !== abs($a[1]) ? 1 : 0).' %', $adjustments));
    }

    /** The property's photo only when the study says it is authorised and it is a JPEG on the private disk. */
    private function photo(): ?string
    {
        $photo = $this->r->r['inmueble']['foto'] ?? null;
        if (! is_array($photo) || ($photo['autorizada'] ?? false) !== true || ! is_string($photo['ruta'] ?? null) || str_contains($photo['ruta'], '..')) {
            return null;
        }
        $disk = Storage::disk('local');
        if (! $disk->exists($photo['ruta'])) {
            return null;
        }
        $path = $disk->path($photo['ruta']);

        return (getimagesize($path)[2] ?? null) === IMAGETYPE_JPEG ? $path : null;
    }
}
