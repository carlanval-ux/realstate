<?php

declare(strict_types=1);

namespace App\Valuations;

use App\Ai\AiClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Runs a valuation request: Catastro detail of the confirmed reference, the normalised dwelling (subject()), the
 * providers in order (enabled AVMs, then CLARTO's estimator; a failing provider is recorded and the next one is
 * used), the summary (template now, AI afterwards: improveSummary()) and the PDF. Every run is a new ValuationRun:
 * recalculating keeps the history.
 */
final class ValuationEngine
{
    /** Built area with common elements ≈ useful area × this (≈15 % walls and partitions, ≈10 % common elements). */
    public const USEFUL_TO_BUILT = 1.25;

    public const DISK = 'local';

    public function __construct(private readonly Catastro $catastro = new Catastro) {}

    public function run(ValuationRequest $request, string $trigger = 'api', ?int $userId = null): ValuationRun
    {
        return Cache::lock('clarto:valoracion:'.$request->request_id, 120)->block(30, function () use ($request, $trigger, $userId): ValuationRun {
            $request->refresh();
            $run = new ValuationRun([
                'valuation_request_id' => $request->getKey(),
                'number' => (int) $request->runs()->max('number') + 1,
                'version' => InHouseEstimator::VERSION,
                'trigger' => $trigger,
                'user_id' => $userId,
            ]);

            try {
                $this->refreshCatastro($request, $trigger !== 'api');
                // The run's texts in Spanish (what the team reads); the client's language is added by clientTexts().
                [$subject, [$result, $provider, $errors]] = ClientLanguage::use('es', fn (): array => [$s = $this->subject($request), $this->estimate($s)]);
                $result = $this->clientTexts($request, $result, $provider, $errors);
                $run->fill([
                    'status' => $result['estado'],
                    'provider' => $provider?->key(),
                    'simulated' => (bool) $provider?->simulated(),
                    'provider_errors' => $errors ?: null,
                    'version' => $result['version_calculo'] ?? InHouseEstimator::VERSION,
                ]);
                if ($result['estado'] === 'estimada') {
                    // The summary is what the client reads in the report: in their language.
                    $language = ClientLanguage::of($request);
                    $result['resumen'] = ClientLanguage::use($language, fn (): string => $this->templateSummary($request, ReportData::clientResult($result, $language), $subject));
                    $run->fill(['result' => $result, 'summary' => $result['resumen'], 'summary_source' => 'plantilla']);
                } else {
                    $run->fill(['result' => ['subject' => $subject] + $result, 'message' => $result['motivo']]);
                }
                DB::transaction(function () use ($run, $request): void {
                    $run->save();
                    if ($run->status === 'estimada') {
                        $this->storePdf($request, $run);
                    }
                    $request->forceFill(['current_run_id' => $run->getKey(), 'status' => $run->status, 'last_error' => null])->save();
                });
            } catch (Throwable $e) {
                report($e);
                $message = mb_strimwidth($e->getMessage(), 0, 500, '…');
                $run->fill(['status' => 'error', 'message' => $message, 'result' => null, 'pdf_path' => null])->save();
                $request->forceFill(['current_run_id' => $run->getKey(), 'status' => 'error', 'last_error' => $message])->save();
            }

            return $run->refresh();
        });
    }

    /**
     * The dwelling as the providers see it. Surface: built area including the share of common elements, WITHOUT
     * annexes (garage, storage), which are adjustments; Catastro wins when it is close to what the visitor wrote.
     *
     * @return array<string, mixed>
     */
    public function subject(ValuationRequest $request): array
    {
        $p = (array) $request->property;
        $cat = is_array($request->catastro) && isset($request->catastro['rc']) ? $request->catastro : null;
        $num = fn (mixed $v): ?float => is_numeric($v) && (float) $v > 0 ? (float) $v : null;

        $useful = $num($p['superficie_util_m2'] ?? null);
        $built = $num($p['superficie_construida_m2'] ?? null);
        $catBuilt = $num($cat['superficie_construida_m2'] ?? null);
        $catCommon = (float) ($cat['superficie_elementos_comunes_m2'] ?? 0);
        $catTotal = $num($cat['superficie_total_catastro_m2'] ?? null);
        $annexes = array_sum(array_column((array) ($cat['anexos'] ?? []), 'superficie_m2'));
        // A single-family house is sold (and recorded by notaries) with its whole built area: garage and storage rooms
        // inside the building are part of it, so the total counts and they get no separate adjustment.
        $singleFamily = ($p['tipo'] ?? null) === 'casa' || str_contains(mb_strtolower((string) ($cat['tipologia'] ?? '')), 'unifamiliar');
        if ($singleFamily && $catTotal !== null) {
            $catBuilt = $catTotal;
            $annexes = 0;
        }

        $declared = match (true) {
            $built !== null => ($p['incluye_elementos_comunes'] ?? false) ? $built : $built + $catCommon,
            $useful !== null => round($useful * self::USEFUL_TO_BUILT, 1),
            default => null,
        };
        $origin = $built !== null ? 'construida_declarada' : ($useful !== null ? 'util_convertida' : null);
        $m2 = $declared;
        $note = $origin === 'util_convertida' ? ClientLanguage::t('superficie_nota.util', ['util' => self::n($useful), 'factor' => self::n(self::USEFUL_TO_BUILT)]) : null;
        $discrepancy = null;

        if ($catBuilt !== null) {
            $diff = $declared === null ? 0 : abs($declared - $catBuilt) / $catBuilt;
            [$m2, $origin, $note] = [$catBuilt, 'catastro', $singleFamily && $cat['anexos'] !== [] ? ClientLanguage::t('superficie_nota.unifamiliar', ['m2' => self::n($catBuilt)]) : null];
            if ($declared !== null && $diff > 0.15) {
                if ($annexes > 0 && $catTotal !== null && abs($declared - $catTotal) / $catTotal <= 0.08) {
                    $note = ClientLanguage::t('superficie_nota.anexos', ['declarada' => self::n($declared), 'anexos' => self::n($annexes), 'catastro' => self::n($catBuilt)]);
                    $discrepancy = 'anexos';
                } elseif ($diff > 0.30) {
                    $discrepancy = 'excesiva';
                } else {
                    $note = ClientLanguage::t('superficie_nota.difiere', ['declarada' => self::n($declared), 'pct' => ClientLanguage::pct($diff, false, 0), 'catastro' => self::n($catBuilt)]);
                    $discrepancy = 'superficie';
                }
            } elseif ($declared === null) {
                $note = ($annexes > 0 ? ClientLanguage::t('superficie_nota.catastro_sin_anexos', ['m2' => self::n($catBuilt), 'anexos' => self::n($annexes)]) : ClientLanguage::t('superficie_nota.catastro', ['m2' => self::n($catBuilt)]));
            }
        }
        // A house whose Catastro «VIVIENDA» is less than half of its built total (e.g. Bellreguard CL MAJOR 10: 36 of
        // 113 m²): which garage/storage rooms are really living space is for the team to check, not to guess.
        $living = $num($cat['superficie_vivienda_m2'] ?? null);
        if ($singleFamily && $catTotal !== null && $living !== null && $living / $catTotal < 0.5) {
            [$discrepancy, $declared] = ['excesiva', $declared ?? $catTotal];
            $catBuilt = $living;
        }

        $floor = $p['planta'] ?? $cat['planta'] ?? null;
        $floor = match (true) {
            $floor === null || $floor === '' => null,
            is_numeric($floor) => (int) $floor,
            (bool) preg_match('/^(B|BJ|BAJO|BAJA|PB|00|B0)$/i', trim((string) $floor)) => 0,
            (bool) preg_match('/^-?\d+/', trim((string) $floor), $m) => (int) $m[0],
            default => null,
        };
        $garage = $p['garaje'] ?? null;
        if ($garage === null && collect((array) ($cat['anexos'] ?? []))->contains('tipo', 'garaje')) {
            $garage = 'incluido';
        }

        return [
            'tipo' => (string) ($p['tipo'] ?? 'piso'),
            'rc' => $cat['rc'] ?? ($p['rc'] ?? null),
            'direccion' => (string) ($p['direccion_confirmada'] ?? $cat['direccion'] ?? ''),
            'municipio' => (string) ($cat['municipio'] ?? $p['municipio'] ?? ''),
            // INE municipality: Catastro's, else the official one chosen in the form or resolved on arrival (Municipalities).
            'ine' => $cat['municipio_ine'] ?? $p['municipio_ine'] ?? null,
            // INE province code: from those, else the province the visitor chose, else the postcode.
            'provincia' => Provinces::code(substr((string) ($cat['municipio_ine'] ?? $p['municipio_ine'] ?? ''), 0, 2)) ?? Provinces::code($p['provincia'] ?? null)
                ?? Provinces::code($p['codigo_postal'] ?? $cat['codigo_postal'] ?? null),
            'codigo_postal' => $p['codigo_postal'] ?? $cat['codigo_postal'] ?? null,
            'coordenadas' => $cat['coordenadas'] ?? null,
            'catastro' => $cat !== null,
            'catastro_fuente' => $cat['fuente'] ?? null,
            'uso_catastro' => $cat['uso'] ?? null,
            'superficie_m2' => $m2,
            'superficie_origen' => $origin,
            'superficie_declarada_m2' => $declared,
            'superficie_catastro_m2' => $catBuilt,
            'superficie_nota' => $note,
            'anexos_en_superficie' => $singleFamily && $catTotal !== null,
            'discrepancia' => $discrepancy,
            'planta' => $floor,
            'ascensor' => isset($p['ascensor']) ? (bool) $p['ascensor'] : null,
            'exterior' => isset($p['exterior']) ? (bool) $p['exterior'] : null,
            'terraza_m2' => $num($p['terraza_m2'] ?? null),
            'garaje' => $garage,
            'trastero' => isset($p['trastero']) ? (bool) $p['trastero'] : collect((array) ($cat['anexos'] ?? []))->contains('tipo', 'trastero'),
            'conservacion' => $p['conservacion'] ?? null,
            'ano' => $cat['ano_construccion'] ?? ($p['ano_construccion'] ?? null),
            'dormitorios' => $p['dormitorios'] ?? null,
            'banos' => $p['banos'] ?? null,
        ];
    }

    /** @return list<ValuationProvider> enabled AVMs first, CLARTO's estimator last */
    public function providers(): array
    {
        $settings = ValuationSetting::current();
        $external = [];
        foreach (ValuationSetting::PROVIDERS as $key) {
            $config = $settings->provider($key);
            if ($config['driver'] !== 'off') {
                $external[] = new ExternalAvm($key, $config);
            }
        }

        return [...$external, new InHouseEstimator];
    }

    /**
     * @param  array<string, mixed>  $subject
     * @return array{0: array<string, mixed>, 1: ?ValuationProvider, 2: list<array<string, string>>}
     */
    public function estimate(array $subject): array
    {
        $errors = [];
        $revision = null;
        foreach ($this->providers() as $provider) {
            try {
                $answer = $provider->estimate($subject);
            } catch (Throwable $e) {
                Log::warning('Valoraciones: proveedor fallido', ['proveedor' => $provider->key(), 'error' => $e->getMessage()]);
                $errors[] = ['proveedor' => $provider->key(), 'nombre' => $provider->name(), 'error' => mb_strimwidth($e->getMessage(), 0, 300, '…'), 'fecha' => now()->toIso8601String()];

                continue;
            }
            if (($answer['estado'] ?? null) === 'estimada') {
                foreach ($errors as $error) {
                    $answer['limitaciones'][] = __('clarto.valoraciones.proveedor.respaldo', ['p' => $error['nombre'], 'usado' => $provider->name()], ClientLanguage::current());
                }
                $answer['proveedor'] = $provider->key();

                return [$answer, $provider, $errors];
            }
            $revision ??= $answer;
        }

        return [$revision ?? ['estado' => 'revision', 'motivo' => __('clarto.valoraciones.revision.insuficiente', [], ClientLanguage::current()), 'codigo' => 'insuficiente'], null, $errors];
    }

    /**
     * The result's texts in the client's language (ClientLanguage::of()), kept in the run under «textos_cliente» so the
     * report, the e-mail and the WhatsApp can use them (ReportData::clientResult()); the run's own texts stay Spanish
     * for the team. Only CLARTO's estimator is asked again, in that language (it is local and deterministic): an
     * external AVM is never called twice, so its texts stay as it gave them.
     *
     * @param  array<string, mixed>  $result
     * @param  list<array<string, string>>  $errors
     * @return array<string, mixed>
     */
    public function clientTexts(ValuationRequest $request, array $result, ?ValuationProvider $provider, array $errors = []): array
    {
        $language = ClientLanguage::of($request);
        if ($language === 'es' || ($provider !== null && ! $provider instanceof InHouseEstimator)) {
            return $result;
        }
        $again = ClientLanguage::use($language, function () use ($request, $errors): array {
            $answer = (new InHouseEstimator)->estimate($this->subject($request));
            foreach ($errors as $error) {
                $answer['limitaciones'][] = __('clarto.valoraciones.proveedor.respaldo', ['p' => $error['nombre'], 'usado' => (new InHouseEstimator)->name()], ClientLanguage::current());
            }

            return $answer;
        });
        if (($again['estado'] ?? null) !== $result['estado'] || ($again['codigo'] ?? null) !== ($result['codigo'] ?? null)) {
            return $result;
        }
        $result['textos_cliente'][$language] = $result['estado'] === 'estimada'
            ? ['limitaciones' => $again['limitaciones'], 'fuentes' => $again['fuentes'],
                'calculo' => array_intersect_key((array) $again['calculo'], array_flip(['metodo', 'ajustes', 'anexos', 'suficiencia_detalle']))]
            : ['motivo' => $again['motivo']];

        return $result;
    }

    /**
     * «Valorar a mano»: the team's own valuation when the tool could not estimate (or to correct it). A new run (history
     * kept) with provider «manual», the same report PDF the client would get, and the text written by the team (never
     * rewritten by the AI). Sending it to the client is a separate, explicit step.
     *
     * @param  array{precio: int|float, minimo: int|float, maximo: int|float, suficiencia: string, resumen: string, metodo?: ?string}  $data
     */
    public function manual(ValuationRequest $request, array $data, int $userId): ValuationRun
    {
        return Cache::lock('clarto:valoracion:'.$request->request_id, 120)->block(30, function () use ($request, $data, $userId): ValuationRun {
            $request->refresh();
            $price = (int) round((float) $data['precio'], -3);
            $min = (int) round((float) $data['minimo'], -3);
            $max = (int) round((float) $data['maximo'], -3);
            throw_unless($price > 0 && $min > 0 && $min <= $price && $price <= $max, new \InvalidArgumentException('El precio debe estar dentro del intervalo (mínimo ≤ precio ≤ máximo).'));
            $surface = (float) ($request->catastro['superficie_total_catastro_m2'] ?? $request->property['superficie_construida_m2'] ?? 0);
            // Standing texts in Spanish for the team and in the client's language for the report; «resumen» and «metodo»
            // are the team's own words, printed as written (the form asks for them in the client's language).
            $written = trim((string) ($data['metodo'] ?? ''));
            $texts = fn (): array => [
                'metodo' => $written ?: ClientLanguage::t('manual.metodo'),
                'fuentes' => [['nombre' => ClientLanguage::t('manual.fuente'), 'tipo' => 'equipo', 'fecha_datos' => ClientLanguage::date(now()), 'licencia' => ClientLanguage::t('manual.licencia')]],
                'limitaciones' => [ClientLanguage::t('manual.limitacion')],
            ];
            $spanish = ClientLanguage::use('es', $texts);
            $result = [
                'estado' => 'estimada', 'precio_central' => $price, 'intervalo' => ['min' => $min, 'max' => $max],
                'eur_m2' => $surface > 0 ? (int) round($price / $surface) : null, 'suficiencia' => $data['suficiencia'],
                'tipo_precio' => 'cierre', 'calculo' => ['metodo' => $spanish['metodo'], 'superficie_m2' => $surface ?: null],
                'fuentes' => $spanish['fuentes'], 'limitaciones' => $spanish['limitaciones'],
                'resumen' => trim($data['resumen']), 'version_calculo' => 'manual',
            ];
            if (($language = ClientLanguage::of($request)) !== 'es') {
                $own = ClientLanguage::use($language, $texts);
                $result['textos_cliente'][$language] = ['fuentes' => $own['fuentes'], 'limitaciones' => $own['limitaciones'], 'calculo' => ['metodo' => $own['metodo']]];
            }
            $run = new ValuationRun([
                'valuation_request_id' => $request->getKey(), 'number' => (int) $request->runs()->max('number') + 1, 'version' => 'manual',
                'trigger' => 'manual', 'user_id' => $userId, 'status' => 'estimada', 'provider' => 'manual', 'simulated' => false,
                'result' => $result, 'summary' => $result['resumen'], 'summary_source' => 'equipo',
            ]);
            DB::transaction(function () use ($run, $request): void {
                $run->save();
                $this->storePdf($request, $run);
                $request->forceFill(['current_run_id' => $run->getKey(), 'status' => 'estimada', 'last_error' => null])->save();
                \App\Acquisition\NurturePlan::valuedByHand($request);   // no more «sigue pendiente» WhatsApp
            });

            return $run->refresh();
        });
    }

    /** AI summary from the computed result only; replaces the template and the PDF. Silent when it cannot. */
    public function improveSummary(ValuationRun $run): void
    {
        if (! config('valoraciones.resumen_ia', true) || $run->status !== 'estimada' || in_array($run->summary_source, ['ia', 'equipo'], true)) {
            return;
        }
        $result = (array) $run->result;
        // The summary goes in the report: the client's language, from the result's texts in that language.
        $language = ClientLanguage::of($run->request);
        $own = ReportData::clientResult($result, $language);
        $facts = array_filter([
            'precio_central_eur' => $result['precio_central'] ?? null, 'intervalo_eur' => $result['intervalo'] ?? null, 'eur_m2' => $result['eur_m2'] ?? null,
            'tipo_precio' => $result['tipo_precio'] ?? null, 'suficiencia' => $result['suficiencia'] ?? null, 'municipio' => $run->request->catastro['municipio'] ?? $run->request->property['municipio'] ?? null,
            'calculo' => $own['calculo'] ?? null, 'fuentes' => array_map(fn (array $f): array => array_intersect_key($f, array_flip(['nombre', 'tipo', 'fecha_datos'])), (array) ($own['fuentes'] ?? [])),
            'limitaciones' => $own['limitaciones'] ?? null,
        ]);
        $json = json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        try {
            $text = trim(AiClient::make()->complete('writing', self::summaryPrompt($language), (string) $json)['content']);
        } catch (Throwable $e) {
            Log::info('Valoraciones: resumen IA no disponible, se mantiene la plantilla', ['run' => $run->getKey(), 'error' => $e->getMessage()]);

            return;
        }

        if (! self::onlyKnownNumbers($text, (string) $json, $language) || mb_strlen($text) < 120 || mb_strlen($text) > 1000 || str_contains($text, '#')) {
            Log::info('Valoraciones: resumen IA descartado (cifras no presentes en el cálculo o formato)', ['run' => $run->getKey()]);

            return;
        }
        $result['resumen'] = $text;
        $run->forceFill(['result' => $result, 'summary' => $text, 'summary_source' => 'ia'])->save();
        $this->storePdf($run->request, $run);
    }

    /**
     * Instructions for the AI summary in the client's language. Spanish: the owner's original prompt, unchanged. Others:
     * the same rules plus the language, the report's formal register and the number format.
     */
    public static function summaryPrompt(string $language): string
    {
        $rules = 'Usa SOLO los datos del JSON: no inventes cifras, fuentes ni características. Di que es una estimación orientativa, explica en una frase de qué se ha partido y menciona el intervalo. Sin saludos, sin títulos, sin listas, sin markdown.';
        if ($language === 'es') {
            return 'Eres redactor de CLARTO, agencia inmobiliaria. Escribe en español de España un resumen de 3 o 4 frases (máximo 110 palabras) de una estimación automática de precio de venta para su propietario. '.$rules;
        }
        [$tongue, $register, $format] = match ($language) {
            'va' => ['en valenciano (normativa de l\'Acadèmia Valenciana de la Llengua, formas valencianas como «este», «eixir», «vivenda»)', 'Trata al lector de vostè.', '152.000 € y 85,5 m²'],
            'en' => ['en inglés británico', 'Tono formal y cercano, sin tutear ni coloquialismos.', '€152,000 y 85.5 m²'],
            default => ['en turco', 'Dirígete al lector con «siz» (registro formal).', '152.000 € y 85,5 m²'],
        };

        return "Eres redactor de CLARTO, agencia inmobiliaria en España. Escribe {$tongue} un resumen de 3 o 4 frases (máximo 110 palabras) de una estimación automática de precio de venta para su propietario. {$register} "
            ."Redacción nativa y profesional, no una traducción literal, con los términos inmobiliarios propios del idioma. Escribe las cifras así: {$format}. ".$rules;
    }

    public function storePdf(ValuationRequest $request, ValuationRun $run): void
    {
        $pdf = ValuationReport::render($request, $run);   // in the client's language (ValuationReport::render)
        $path = 'valoraciones/'.($request->reference ?: $request->request_id).'/informe-'.$run->number.'.pdf';
        Storage::disk(self::DISK)->put($path, $pdf);
        $run->forceFill(['pdf_path' => $path, 'pdf_pages' => BrandPdf::countPages($pdf)])->save();
    }

    /**
     * Every number of 3+ digits in the text appears in the facts (thousand dots and decimals normalised). English
     * writes «152,000» and «85.5»: commas are thousands there.
     */
    public static function onlyKnownNumbers(string $text, string $facts, string $language = 'es'): bool
    {
        $normalize = $language === 'en' ? fn (string $n): string => ltrim(str_replace(',', '', $n), '0') : fn (string $n): string => ltrim(str_replace(['.', ','], ['', '.'], $n), '0');
        $numbers = fn (string $s): array => array_map($normalize, preg_match_all('/\d[\d.,]*\d|\d/', $s, $m) ? $m[0] : []);
        $known = array_flip(array_merge($numbers($facts), array_map(fn ($n) => (string) (int) $n, $numbers($facts))));
        foreach ($numbers($text) as $n) {
            if (strlen((string) (int) $n) >= 3 && ! isset($known[$n]) && ! isset($known[(string) (int) $n])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Deterministic summary (also the fallback when the AI is off or fails), in the language in use (ClientLanguage):
     * run() asks for it in the client's.
     *
     * @param  array<string, mixed>  $r
     * @param  array<string, mixed>  $s
     */
    public function templateSummary(ValuationRequest $request, array $r, array $s): string
    {
        $t = ClientLanguage::t(...);
        $eur = ClientLanguage::eur(...);
        $calc = (array) ($r['calculo'] ?? []);
        $street = implode(', ', array_filter(ReportData::readable((string) $s['direccion'])));
        $town = $s['municipio'] ? mb_convert_case((string) $s['municipio'], MB_CASE_TITLE) : '';
        $where = $t('resumen.donde'.($street !== '' ? '_calle' : '').($town !== '' ? '_municipio' : ''), ['calle' => $street, 'municipio' => $town]);
        $level = in_array($r['suficiencia'] ?? null, ['alta', 'media', 'baja'], true) ? $t('resumen.nivel.'.$r['suficiencia']) : (string) ($r['suficiencia'] ?? '');

        $text = $t('resumen.precio', ['donde' => $where, 'precio' => $eur($r['precio_central']), 'min' => $eur($r['intervalo']['min']), 'max' => $eur($r['intervalo']['max'])]).' ';
        if (isset($calc['base_eur_m2'])) {
            $adj = (float) ($calc['factor_ajustes'] ?? 1) - 1;
            $text .= $t('resumen.base', ['base' => ClientLanguage::eurPerM2($calc['base_eur_m2']), 'ambito' => $calc['base_ambito'] ?? $t('resumen.la_zona'),
                'fuente' => $calc['base_fuente'] ?? '', 'periodo' => ReportData::period((string) ($calc['base_periodo'] ?? '')), 'm2' => self::n((float) $calc['superficie_m2'])])
                .($adj != 0.0 ? $t('resumen.ajuste', ['pct' => ClientLanguage::pct($adj)]) : '').'. ';
        } else {
            $text .= $t('resumen.modelo', ['metodo' => $r['calculo']['metodo'] ?? '']).' ';
        }

        return $text.$t('resumen.cierre', ['nivel' => $level]);
    }

    private function refreshCatastro(ValuationRequest $request, bool $force): void
    {
        $rc = (string) ($request->property['rc'] ?? '');
        if (strlen($rc) !== 20 || (! $force && is_array($request->catastro) && isset($request->catastro['rc']))) {
            return;
        }
        try {
            $detail = $this->catastro->detail($rc);
            $request->catastro = $detail ?? ['error' => 'no_encontrada', 'rc' => null, 'consultado' => now()->toIso8601String()];
        } catch (CatastroUnavailable) {
            // Keep the previous detail on a recalculation; otherwise estimate without Catastro (lower sufficiency).
            if (! (is_array($request->catastro) && isset($request->catastro['rc']))) {
                $request->catastro = ['error' => 'catastro_no_disponible', 'consultado' => now()->toIso8601String()];
            }
        }
        $request->save();
    }

    private static function n(float $value): string
    {
        return ClientLanguage::decimal($value, 2);
    }
}
