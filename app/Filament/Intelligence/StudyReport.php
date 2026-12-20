<?php

declare(strict_types=1);

namespace App\Filament\Intelligence;

use App\Intelligence\Ai\StudyAssistant;
use App\Intelligence\Data\Models\Study;
use App\Intelligence\Studies\InvestmentInputs;
use App\Intelligence\Studies\StudyChange;
use App\Models\User;
use App\Support\PropertyDetails;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use Liberu\RealEstate\PropertiesFilament\Resources\PropertyResource;

/**
 * What the study's screen shows read-only: its state and next step, the result (counts, indicators or the investment
 * engine's tables, each figure with its provenance), the property it studies and its history. Never a figure the
 * engines did not give: where an engine is missing the screen says so.
 */
final class StudyReport
{
    public static function status(?Study $study): HtmlString
    {
        if ($study === null) {
            return new HtmlString('');
        }
        $t = fn (string $key, array $r = []): string => e(__('inteligencia_pantallas.estado.'.$key, $r));
        $who = fn (?int $id): string => e((string) ($id ? User::query()->whereKey($id)->value('name') : '—'));
        $lines = [self::stateBadge((string) $study->estado)
            .' <span class="text-sm text-gray-500">'.e(__('inteligencia.tipos.'.$study->tipo)).' · v'.$study->version.' · '.$t('creado', ['quien' => $who($study->created_by)]).'</span>'];
        $lines[] = '<p class="text-sm mt-2">'.$t('siguiente.'.$study->estado).'</p>';
        if ($study->validado_en !== null) {
            $lines[] = '<p class="text-sm">'.$t('validado', ['quien' => $who($study->validado_por), 'fecha' => $study->validado_en->timezone('Europe/Madrid')->format('d/m/Y H:i')]).'</p>';
        }
        if ($study->simulado) {
            $lines[] = '<p class="text-sm font-semibold" style="color:#b45309">'.$t('simulado').'</p>';
        }
        $missing = collect((array) $study->faltas)->map(fn (array $m): string => '<li>'.e((string) $m['reason']).'</li>')->implode('');
        if ($missing !== '') {
            $lines[] = '<p class="text-sm mt-2 font-semibold">'.$t('faltas').'</p><ul class="text-sm" style="list-style:disc;padding-inline-start:1.25rem">'.$missing.'</ul>';
        }
        if ($study->tipo === 'valoracion') {
            $lines[] = '<p class="text-xs text-gray-500 dark:text-gray-400 mt-2">'.$t('no_tasacion').'</p>';
        }

        return new HtmlString('<div'.($study->estado === 'calculando' ? ' wire:poll.5s="refreshStudy"' : '').'>'.implode('', $lines).'</div>');
    }

    public static function result(?Study $study): HtmlString
    {
        $t = fn (string $key, array $r = []): string => e(__('inteligencia_pantallas.resultado.'.$key, $r));
        $result = (array) $study?->resultado;
        if ($result === []) {
            return new HtmlString('<p class="text-sm">'.$t('sin_calcular').'</p>');
        }
        $when = isset($result['calculado_en']) ? '<p class="text-xs text-gray-500 dark:text-gray-400">'.$t('calculado', ['fecha' => Carbon::parse($result['calculado_en'])->timezone('Europe/Madrid')->format('d/m/Y H:i')]).'</p>' : '';
        if ($study->tipo === 'inversion') {
            return new HtmlString($when.self::investment((array) ($result['inversion'] ?? [])));
        }
        $count = (array) ($result['comparables'] ?? []);
        $html = '<p class="text-sm">'.$t('comparables', ['ofertas' => (int) ($count['ofertas'] ?? 0), 'cierres' => (int) ($count['cierres'] ?? 0), 'incluidos' => (int) ($count['incluidos'] ?? 0)]).'</p>';
        if ($study->tipo === 'valoracion') {
            $html .= is_array($result['valoracion'] ?? null) ? self::valuation($result['valoracion'])
                : '<p class="text-sm mt-2 text-gray-500 dark:text-gray-400">'.$t('sin_valoracion').'</p>';
            $html .= is_numeric($result['valor'] ?? null) ? '<p class="text-sm font-semibold mt-2" style="color:#16a34a">'.$t('valor_validado', ['valor' => self::euros($result['valor'])]).'</p>' : '';
        }
        $html .= self::indicators((array) ($result['indicadores'] ?? []));

        return new HtmlString($when.$html.'<p class="text-xs text-gray-500 dark:text-gray-400 mt-3">'.$t('procedencia_ayuda').'</p>');
    }

    /** The latest «Explicar con IA» of the current result, marked as AI text (it never replaces a figure above). */
    public static function aiExplanation(?Study $study): HtmlString
    {
        $change = StudyAssistant::latestExplanation($study);
        if ($change === null) {
            return new HtmlString('');
        }
        $t = fn (string $key, array $r = []): string => e(__('inteligencia_pantallas.ia.'.$key, $r));

        return new HtmlString('<div class="mt-4" style="border:1px dashed #7c3aed88;border-radius:.75rem;padding:.75rem 1rem">'
            .'<p class="text-sm font-semibold" style="color:#7c3aed">'.$t('texto_ia').'</p>'
            .'<p class="text-sm mt-1" style="white-space:pre-line">'.e((string) ($change->despues['texto'] ?? '')).'</p>'
            .'<p class="text-xs text-gray-500 dark:text-gray-400 mt-2">'.$t('texto_ia_pie', ['quien' => (string) ($change->user->name ?? '—'),
                'fecha' => (string) $change->created_at?->timezone('Europe/Madrid')->format('d/m/Y H:i')]).'</p></div>');
    }

    /**
     * What the analyst proposed (AsksAnalyst): whether it came from the AI or the form is needed, its questions and
     * what the study cannot filter yet.
     *
     * @param  array{origen: string, preguntas: list<string>, notas: list<string>, aviso: ?string}|null  $proposal
     */
    public static function analystProposal(?array $proposal): HtmlString
    {
        if ($proposal === null) {
            return new HtmlString('');
        }
        $t = fn (string $key): string => e(__('inteligencia_pantallas.ia.'.$key));
        $list = fn (array $items): string => '<ul class="text-sm" style="list-style:disc;padding-inline-start:1.25rem">'.implode('', array_map(fn (string $i): string => '<li>'.e($i).'</li>', $items)).'</ul>';
        if ($proposal['origen'] !== 'ia') {
            return new HtmlString('<p class="text-sm font-semibold" style="color:#b45309">'.e((string) $proposal['aviso']).'</p>');
        }
        $html = '<p class="text-sm font-semibold" style="color:#7c3aed">'.$t('propuesta_ia').'</p>';
        if ($proposal['preguntas'] !== []) {
            $html .= '<p class="text-sm mt-2">'.$t('preguntas').'</p>'.$list($proposal['preguntas']);
        }
        if ($proposal['notas'] !== []) {
            $html .= '<p class="text-sm mt-2">'.$t('notas').'</p>'.$list($proposal['notas']);
        }

        return new HtmlString($html.($proposal['aviso'] ? '<p class="text-xs mt-2" style="color:#b45309">'.e($proposal['aviso']).'</p>' : ''));
    }

    /** The subject as the file gave it, with the origin of each surface. */
    public static function subject(?Study $study): HtmlString
    {
        $t = fn (string $key): string => e(__('inteligencia_pantallas.inmueble.'.$key));
        $subject = (array) data_get($study?->definicion, 'sujeto', []);
        if ($subject === []) {
            return new HtmlString('<p class="text-sm">'.$t('sin_ficha').'</p>');
        }
        $show = function (string $key, mixed $value): string {
            $detail = ['planta' => 'planta', 'estado' => 'estado', 'vistas' => 'vistas', 'ocupacion' => 'ocupacion', 'ascensor' => 'ascensor', 'terraza' => 'terraza', 'trastero' => 'trastero'][$key] ?? null;

            return match (true) {
                $detail !== null && isset(PropertyDetails::all()[$detail]) => PropertyDetails::display($detail, $value, app()->getLocale()),
                str_starts_with($key, 'superficie_') && ! str_ends_with($key, '_origen') => self::number((float) $value).' m²',
                str_ends_with($key, '_origen') => __('inteligencia_pantallas.origenes.'.$value),
                in_array($key, ['precio', 'precio_salida', 'ibi_anual', 'comunidad_mensual', 'alquiler_mensual'], true) => self::euros($value),
                is_array($value) => implode(', ', $value),
                default => (string) $value,
            };
        };
        $rows = collect($subject)->except(['property_id'])->map(fn ($v, string $k): string => '<tr style="border-bottom:1px solid rgba(128,128,128,.18)"><td style="padding:.3rem 1rem .3rem 0;opacity:.7">'
            .e(__('inteligencia_pantallas.inmueble.campos.'.$k)).'</td><td style="padding:.3rem 0">'.e($show($k, $v)).'</td></tr>')->implode('');
        $link = isset($subject['property_id']) ? rescue(fn (): string => '<p class="mt-3"><a class="text-primary-600 underline" href="'.e(PropertyResource::getUrl('edit', ['record' => $subject['property_id']])).'">'.$t('abrir_ficha').'</a></p>', '', false) : '';

        return new HtmlString('<p class="text-sm" style="margin-bottom:.5rem">'.$t('ayuda').'</p><table class="text-sm w-full max-w-2xl"><tbody>'.$rows.'</tbody></table>'.$link);
    }

    public static function history(?Study $study): HtmlString
    {
        if ($study === null) {
            return new HtmlString('');
        }
        $t = fn (string $key): string => e(__('inteligencia_pantallas.historial.'.$key));
        $chain = [];
        for ($s = $study; $s !== null && count($chain) < 50; $s = $s->previousVersion) {
            $chain[] = $s->getKey();
        }
        $rows = StudyChange::query()->with('user:id,name')->whereIn('study_id', $chain)->orderByDesc('id')->limit(300)->get()
            ->map(fn (StudyChange $c): string => '<tr style="border-bottom:1px solid rgba(128,128,128,.18)"><td style="padding:.3rem 1rem .3rem 0;white-space:nowrap">'.e($c->created_at?->timezone('Europe/Madrid')->format('d/m/Y H:i'))
                .'</td><td style="padding:.3rem 1rem .3rem 0">'.e((string) ($c->user?->name ?? __('inteligencia_pantallas.historial.sistema'))).'</td><td style="padding:.3rem 1rem .3rem 0">v'
                .e((string) Study::query()->whereKey($c->study_id)->value('version')).'</td><td style="padding:.3rem 1rem .3rem 0">'.e(__('inteligencia_pantallas.historial.acciones.'.$c->accion))
                .'</td><td style="padding:.3rem 1rem .3rem 0">'.e(in_array($c->accion, ['estado', 'creado'], true) ? '' : (string) $c->campo).'</td><td style="padding:.3rem 1rem .3rem 0">'.e(mb_strimwidth(self::change($c, $c->antes), 0, 80, '…'))
                .'</td><td style="padding:.3rem 0">'.e(mb_strimwidth(self::change($c, $c->despues), 0, 80, '…')).'</td></tr>')->implode('');

        return new HtmlString($rows === '' ? '<p class="text-sm">'.$t('vacio').'</p>'
            : '<table class="w-full text-sm"><thead><tr style="border-bottom:1px solid rgba(128,128,128,.35)"><th style="padding:.3rem 1rem .3rem 0;text-align:start;font-weight:500">'.$t('fecha').'</th><th style="padding:.3rem 1rem .3rem 0;text-align:start;font-weight:500">'.$t('quien').'</th><th style="padding:.3rem 1rem .3rem 0;text-align:start;font-weight:500">'.$t('version').'</th><th style="padding:.3rem 1rem .3rem 0;text-align:start;font-weight:500">'.$t('accion')
                .'</th><th style="padding:.3rem 1rem .3rem 0;text-align:start;font-weight:500">'.$t('campo').'</th><th style="padding:.3rem 1rem .3rem 0;text-align:start;font-weight:500">'.$t('antes').'</th><th style="padding:.3rem 1rem .3rem 0;text-align:start;font-weight:500">'.$t('despues').'</th></tr></thead><tbody>'.$rows.'</tbody></table>');
    }

    /**
     * One side of a history row in words: a state by its name, the creation by the study's type.
     *
     * @param  array<string, mixed>|null  $value
     */
    private static function change(StudyChange $change, ?array $value): string
    {
        return match (true) {
            $value === null => '—',
            $change->accion === 'estado' => __('inteligencia.estados.'.($value['v'] ?? $value['estado'] ?? '')).(isset($value['nota']) ? ' · '.$value['nota'] : ''),
            $change->accion === 'creado' => __('inteligencia.tipos.'.($value['tipo'] ?? '')),
            $change->accion === 'ia' => (string) ($value['texto'] ?? $value['consulta'] ?? ''),
            default => StudyChange::show($value),
        };
    }

    public static function engineNotice(): HtmlString
    {
        return new HtmlString(InvestmentInputs::available()
            ? '<p class="text-sm text-gray-500 dark:text-gray-400">'.e(__('inteligencia_pantallas.inversion.ayuda')).'</p>'
            : '<p class="text-sm font-semibold" style="color:#b45309">'.e(__('inteligencia_pantallas.inversion.sin_motor')).'</p>');
    }

    /** @param array<string, mixed> $analysis */
    private static function investment(array $analysis): string
    {
        if ($analysis === []) {
            return '<p class="text-sm">'.e(__('inteligencia_pantallas.resultado.sin_calcular')).'</p>';
        }
        $t = fn (string $key, array $r = []): string => e(__('inteligencia_pantallas.inversion.'.$key, $r));
        $base = (array) ($analysis['base'] ?? []);
        $scenarios = (array) data_get($analysis, 'escenarios.resumen', []);
        $th = 'style="padding:.3rem 1rem .3rem 0;text-align:start;font-weight:500"';
        $td = 'style="padding:.3rem 1rem .3rem 0"';

        // Metrics: base with its provenance, and the three scenarios.
        $rows = '';
        foreach ((array) ($base['metricas'] ?? []) as $key => $metric) {
            $rows .= '<tr style="border-bottom:1px solid rgba(128,128,128,.18)"><td '.$td.'>'.$t('metricas.'.$key).'</td><td '.$td.'><strong>'.e(self::metric($key, $metric['valor'] ?? null)).'</strong></td>'
                .'<td '.$td.'>'.e(self::metric($key, $scenarios[$key]['pesimista'] ?? null)).'</td><td '.$td.'>'.e(self::metric($key, $scenarios[$key]['optimista'] ?? null)).'</td>'
                .'<td '.$td.'>'.self::provenanceBadge((string) ($metric['procedencia'] ?? '')).'</td></tr>';
        }
        $html = '<h3 class="font-semibold mt-2" style="font-size:1rem">'.$t('metricas_titulo').'</h3><table class="text-sm w-full"><thead><tr style="border-bottom:1px solid rgba(128,128,128,.35)"><th '.$th.'>'.$t('metrica').'</th><th '.$th.'>'.$t('base')
            .'</th><th '.$th.'>'.$t('pesimista').'</th><th '.$th.'>'.$t('optimista').'</th><th '.$th.'>'.$t('procedencia').'</th></tr></thead><tbody>'.$rows.'</tbody></table>'
            .'<p class="text-xs text-gray-500 dark:text-gray-400 mt-1">'.e((string) data_get($analysis, 'escenarios.variaciones.fuente', '')).'</p>';

        // Purchase and financing.
        $buy = (array) ($base['compra'] ?? []);
        $loan = (array) ($base['financiacion'] ?? []);
        $lines = [[$t('compra.precio'), $buy['precio'] ?? null]];
        foreach ((array) ($buy['impuestos'] ?? []) as $tax) {
            $lines[] = [(string) $tax['texto'], $tax['cuota'] ?? null];
        }
        array_push($lines, [$t('compra.gastos'), $buy['gastos_compra'] ?? null], [$t('compra.total_adquisicion'), $buy['total_adquisicion'] ?? null],
            [$t('compra.reforma'), $buy['reforma'] ?? null], [$t('compra.inversion_total'), $buy['inversion_total'] ?? null],
            [$t('compra.prestamo'), $loan['prestamo'] ?? null], [$t('compra.cuota'), $loan['cuota_mensual'] ?? null],
            [$t('compra.intereses'), $loan['intereses_totales'] ?? null], [$t('compra.capital'), $base['capital_aportado'] ?? null]);
        $html .= '<h3 class="font-semibold mt-4" style="font-size:1rem">'.$t('compra.titulo').'</h3><table class="text-sm w-full" style="max-width:36rem"><tbody>'
            .collect($lines)->map(fn (array $l): string => '<tr style="border-bottom:1px solid rgba(128,128,128,.18)"><td '.$td.'>'.e($l[0]).'</td><td style="padding:.3rem 0;text-align:end">'.e(self::euros($l[1])).'</td></tr>')->implode('')
            .'</tbody></table>';

        // Maximum price for the target.
        if (is_array($max = $analysis['precio_maximo'] ?? null)) {
            $html .= '<h3 class="font-semibold mt-4" style="font-size:1rem">'.$t('precio_maximo').'</h3><p class="text-sm">'
                .($max['estado'] === 'encontrado'
                    ? $t('precio_maximo_si', ['precio' => self::euros($max['precio_maximo']), 'metrica' => __('inteligencia_pantallas.inversion.metricas.'.$max['metrica']), 'objetivo' => self::metric((string) $max['metrica'], $max['objetivo'])])
                    : $t('precio_maximo_'.$max['estado'])).'</p>'
                .collect((array) ($max['avisos'] ?? []))->map(fn (string $w): string => '<p class="text-xs text-gray-500 dark:text-gray-400">'.e($w).'</p>')->implode('');
        }

        // Sensitivity: one table per variable.
        foreach ((array) ($analysis['sensibilidad'] ?? []) as $table) {
            $cols = array_keys((array) ($table['filas'][0]['valores'] ?? []));
            $html .= '<h3 class="font-semibold mt-4" style="font-size:1rem">'.$t('sensibilidad', ['variable' => __('inteligencia_pantallas.inversion.campos.'.$table['variable'])]).'</h3>'
                .'<table class="text-sm"><thead><tr style="border-bottom:1px solid rgba(128,128,128,.35)"><th '.$th.'>'.$t('variacion').'</th>'.collect($cols)->map(fn (string $c): string => '<th '.$th.'>'.$t('metricas.'.$c).'</th>')->implode('').'</tr></thead><tbody>'
                .collect((array) $table['filas'])->map(fn (array $row): string => '<tr style="border-bottom:1px solid rgba(128,128,128,.18)"><td '.$td.'>'
                    .e(($table['relativa'] ? self::percent($row['variacion'], true) : self::points($row['variacion']))).'</td>'
                    .collect($cols)->map(fn (string $c): string => '<td '.$td.'>'.e(self::metric($c, $row['valores'][$c] ?? null)).'</td>')->implode('').'</tr>')->implode('')
                .'</tbody></table>';
        }

        // Inputs with their provenance, and the engine's warnings.
        $inputs = collect((array) ($base['entradas'] ?? []))->map(fn (array $e, string $k): string => '<tr style="border-bottom:1px solid rgba(128,128,128,.18)"><td '.$td.'>'.$t('campos.'.$k).'</td><td '.$td.'>'
            .e((string) $e['valor']).'</td><td '.$td.'>'.self::provenanceBadge((string) $e['procedencia']).'</td><td '.$td.'>'.e((string) ($e['fuente'] ?? '')).'</td></tr>')->implode('');
        $html .= '<details class="mt-4"><summary class="cursor-pointer text-sm font-semibold">'.$t('entradas_usadas').'</summary><table class="text-sm w-full mt-2"><tbody>'.$inputs.'</tbody></table></details>';
        $warnings = collect((array) ($base['avisos'] ?? []))->map(fn (string $w): string => '<li>'.e($w).'</li>')->implode('');

        return $html.($warnings !== '' ? '<p class="text-sm font-semibold mt-4">'.$t('avisos').'</p><ul class="text-sm" style="list-style:disc;padding-inline-start:1.25rem" style="color:#b45309">'.$warnings.'</ul>' : '')
            .'<p class="text-xs text-gray-500 dark:text-gray-400 mt-3">'.$t('metodologia', ['version' => (string) ($base['metodologia'] ?? '')]).'</p>';
    }

    /**
     * The comparables valuation (block 3, ValuationResult::toArray()): the figure with its range, €/m², confidence and
     * scenarios, or why there is none; then the engine's warnings (small sample, few data, comparables to review).
     *
     * @param  array<string, mixed>  $v
     */
    private static function valuation(array $v): string
    {
        $t = fn (string $key, array $r = []): string => e(__('inteligencia_pantallas.resultado.'.$key, $r));
        $td = 'style="padding:.3rem 1rem .3rem 0"';
        $html = '<h3 class="font-semibold mt-4" style="font-size:1rem">'.$t('valoracion').'</h3>';
        if (($v['estado'] ?? null) !== 'calculado') {
            $html .= '<p class="text-sm font-semibold" style="color:#b45309">'.e((string) ($v['motivo'] ?? __('inteligencia_pantallas.resultado.sin_valoracion'))).'</p>';
        } else {
            $r = (array) $v['resultado'];
            $html .= '<p style="font-size:1.5rem;font-weight:700">'.e(self::euros($r['valor_redondeado'])).'</p>'
                .'<p class="text-sm">'.$t('intervalo', ['min' => self::euros(data_get($r, 'intervalo.inferior')), 'max' => self::euros(data_get($r, 'intervalo.superior'))])
                .' · '.e(self::number((float) $r['eur_m2'])).' €/m² · '.self::provenanceBadge((string) ($v['procedencia'] ?? 'estimado')).'</p>'
                .'<p class="text-sm mt-1">'.$t('confianza', ['nivel' => __('inteligencia_pantallas.resultado.niveles.'.data_get($r, 'confianza.nivel'))])
                .' <span class="text-xs text-gray-500 dark:text-gray-400">'.e(implode(' · ', (array) data_get($r, 'confianza.motivos', []))).'</span></p>'
                .'<table class="text-sm mt-2" style="max-width:36rem;width:100%"><tbody>'
                .collect((array) ($v['escenarios'] ?? []))->map(fn (array $s, string $k): string => '<tr style="border-bottom:1px solid rgba(128,128,128,.18)"><td '.$td.'>'.$t('escenarios.'.$k)
                    .'</td><td '.$td.'><strong>'.e(self::euros($s['precio'] ?? null)).'</strong></td><td style="padding:.3rem 0">'.e(is_numeric($s['eur_m2'] ?? null) ? self::number((float) $s['eur_m2']).' €/m²' : '').'</td></tr>')->implode('')
                .'</tbody></table>';
        }
        $warnings = collect((array) ($v['avisos'] ?? []))->map(fn (string $w): string => '<li>'.e(self::comparableNames($w)).'</li>')->implode('');
        if ($warnings !== '') {
            $html .= '<p class="text-sm font-semibold mt-3" style="color:#b45309">'.$t('avisos').'</p><ul class="text-sm" style="list-style:disc;padding-inline-start:1.25rem">'.$warnings.'</ul>';
        }

        return $html.'<p class="text-xs text-gray-500 dark:text-gray-400 mt-2">'.$t('metodologia', ['version' => (string) ($v['version'] ?? '')]).'</p>';
    }

    /**
     * The market indicators (block 3, IndicatorSheet::toArray()): each calculated one with its value, provenance,
     * sample, sources, period and reliability; below, those that could not be calculated and why.
     *
     * @param  array<int|string, mixed>  $sheets
     */
    private static function indicators(array $sheets): string
    {
        $t = fn (string $key): string => e(__('inteligencia_pantallas.resultado.'.$key));
        $rows = '';
        $missing = '';
        foreach ($sheets as $s) {
            if (! is_array($s)) {
                continue;
            }
            if (($s['estado'] ?? null) !== 'calculado') {
                $missing .= '<li>'.e((string) $s['nombre']).': '.e((string) ($s['motivo'] ?? $s['estado'])).'</li>';

                continue;
            }
            $rows .= '<tr style="border-bottom:1px solid rgba(128,128,128,.18)"><td style="padding:.3rem 1rem .3rem 0">'.e((string) $s['nombre'])
                .'</td><td style="padding:.3rem 1rem .3rem 0"><strong>'.e(self::indicatorValue($s['valor'] ?? null, (string) ($s['unidad'] ?? ''))).'</strong></td><td style="padding:.3rem 1rem .3rem 0">'
                .self::provenanceBadge((string) ($s['tipo'] ?? '')).'</td><td style="padding:.3rem 0;font-size:.75rem;opacity:.7">'
                .e(implode(' · ', array_filter([($s['muestra'] ?? 0) > 0 ? 'n = '.$s['muestra'] : null, implode(', ', (array) ($s['fuentes'] ?? [])), $s['periodo'] ?? null,
                    isset($s['fiabilidad']) ? __('inteligencia_pantallas.resultado.fiabilidad', ['nivel' => $s['fiabilidad']]) : null]))).'</td></tr>';
        }

        return '<h3 class="font-semibold mt-4" style="font-size:1rem">'.$t('indicadores').'</h3>'
            .($rows !== '' ? '<table class="text-sm w-full mt-2"><tbody>'.$rows.'</tbody></table>' : '<p class="text-sm text-gray-500 dark:text-gray-400">'.$t('sin_indicadores').'</p>')
            .($missing !== '' ? '<details class="mt-2"><summary class="cursor-pointer text-sm">'.$t('no_calculados').'</summary><ul class="text-xs text-gray-500 dark:text-gray-400 mt-1" style="list-style:disc;padding-inline-start:1.25rem">'.$missing.'</ul></details>' : '');
    }

    /** A sheet's value in words: a number with its unit, an official series' last value and change, or the percentiles; a distribution is left to the documents. */
    private static function indicatorValue(mixed $value, string $unit): string
    {
        $n = fn (mixed $x): string => is_numeric($x) ? self::number((float) $x, fmod((float) $x, 1.0) === 0.0 ? 0 : 2) : '—';

        return match (true) {
            is_numeric($value) => trim($n($value).' '.$unit),
            is_array($value) && array_key_exists('ultimo', $value) => trim($n($value['ultimo']).' '.$unit).' ('.$value['periodo'].')'
                .(is_numeric($value['variacion'] ?? null) ? ' · '.self::percent($value['variacion'], true) : ''),
            is_array($value) && isset($value['meses']) && is_array($value['meses']) && $value['meses'] !== [] => __('inteligencia_duplicados.historico', [
                'altas' => array_sum(array_column($value['meses'], 'altas')), 'retiradas' => array_sum(array_column($value['meses'], 'retiradas')),
                'activos' => (int) (end($value['meses'])['activos'] ?? 0), 'meses' => count($value['meses'])]),
            is_array($value) && isset($value['p50']) => implode(' · ', array_map(fn (string $k, mixed $x): string => strtoupper($k).' '.$n($x), array_keys($value), $value)).' '.$unit,
            default => '—',
        };
    }

    /** «listing:12» / «transaction:7» in the engine's texts => «oferta 12» / «cierre 7», as the comparables table names them. */
    public static function comparableNames(string $text): string
    {
        return (string) preg_replace_callback('/\b(listing|transaction):(\d+)/', fn (array $m): string => mb_strtolower(__('inteligencia_pantallas.comparables.'.($m[1] === 'listing' ? 'oferta' : 'cierre'))).' '.$m[2], $text);
    }

    public static function stateBadge(string $state): string
    {
        $color = ['gray' => '#6b7280', 'info' => '#2563eb', 'warning' => '#d97706', 'success' => '#16a34a', 'primary' => '#ea580c', 'danger' => '#dc2626'][StudyResource::stateColor($state)] ?? '#6b7280';

        return '<span style="background:'.$color.'1a;color:'.$color.';border-radius:9999px;padding:.15rem .7rem;font-weight:600;font-size:.8rem">'.e(__('inteligencia.estados.'.$state)).'</span>';
    }

    public static function provenanceBadge(string $provenance): string
    {
        if ($provenance === '') {
            return '';
        }
        $label = __('inteligencia_pantallas.procedencias.'.$provenance);
        $color = ['dato_verificado' => '#16a34a', 'oficial' => '#16a34a', 'observado' => '#2563eb', 'estimacion_sistema' => '#7c3aed', 'estimado' => '#7c3aed', 'hipotesis_usuario' => '#d97706', 'proyectado' => '#d97706'][$provenance] ?? '#6b7280';

        return '<span style="color:'.$color.';border:1px solid '.$color.'55;border-radius:9999px;padding:0 .5rem;font-size:.75rem;white-space:nowrap">'.e($label).'</span>';
    }

    private static function metric(string $key, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return match (true) {
            in_array($key, ['rentabilidad_bruta', 'rentabilidad_neta', 'rentabilidad_capital_aportado', 'tir'], true) => self::percent($value),
            str_starts_with($key, 'plazo_') => self::number((float) $value, 1).' '.__('inteligencia_pantallas.inversion.anos'),
            default => self::euros($value),
        };
    }

    public static function euros(mixed $value): string
    {
        return is_numeric($value) ? number_format((float) $value, 0, ',', '.').' €' : '—';
    }

    private static function percent(mixed $fraction, bool $signed = false): string
    {
        return is_numeric($fraction) ? ($signed && (float) $fraction > 0 ? '+' : '').self::number((float) $fraction * 100, 2).' %' : '—';
    }

    private static function points(mixed $fraction): string
    {
        return is_numeric($fraction) ? ((float) $fraction > 0 ? '+' : '').self::number((float) $fraction * 100, 2).' p.p.' : '—';
    }

    private static function number(float $value, int $decimals = 0): string
    {
        $text = number_format($value, $decimals, ',', '.');

        return $decimals > 0 ? rtrim(rtrim($text, '0'), ',') : $text;
    }
}
