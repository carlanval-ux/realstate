<?php

declare(strict_types=1);

namespace App\Valuations;

use App\Ai\AiClient;
use App\Ai\AiUnavailable;
use App\Models\AiSetting;
use Throwable;

/**
 * The AI that proposes a «valoración ajustada a mercado» from the whole survey. It receives the property as surveyed
 * (no owners, DNI, exact address, cadastral reference, finances, mortgage or the owner's price expectation), Catastro's
 * surfaces, the automatic estimate and the comparables (testigos): the zone's reference series (T*) and those the auditor
 * typed (A*). It returns a structured proposal; PHP has the last word: it recomputes every amount and the value, clips
 * the adjustments and drops comparables it did not send. Uses the panel's AI provider (AiClient: OpenRouter or OpenAI,
 * then OpenCode and the authorised paid model, as set in «Proveedores externos»); the model can be pinned with
 * VALORACIONES_IA_MODELO. Keys are never printed.
 */
final class MarketValuationAgent
{
    /** Per characteristic and in total (fractions). */
    public const ADJUSTMENT_LIMIT = 0.15;

    public const TOTAL_LIMIT = 0.30;

    public const CHARACTERISTICS = ['planta_ascensor', 'estado_reforma', 'exterior_interior', 'terraza', 'garaje', 'trastero', 'piscina',
        'eficiencia_energetica', 'antiguedad', 'calidades', 'distribucion', 'amueblado', 'superficie_tamano', 'vpo', 'cargas', 'otros'];

    public const SYSTEM = <<<'TXT'
        Eres el asistente de valoración inmobiliaria de CLARTO (agencia en Valencia y Sagunto). Preparas una PROPUESTA de valoración ajustada a mercado que un auditor del equipo revisará y corregirá. No es una tasación oficial ni hipotecaria: nunca la llames «tasación» ni «valor de tasación»; es una «valoración ajustada a mercado».

        DATOS
        Recibes un JSON con: operacion (venta o alquiler), inmueble (peritaje del auditor), catastro, valoracion_automatica (puede ser null o estar «en revision») y testigos (referencias de precio, cada una con su «referencia»). Son tus ÚNICOS datos. No inventes comparables, precios de zona, fuentes ni características. Un campo ausente significa «desconocido», no «no tiene».

        MÉTODO (comparación con homogeneización)
        1. Superficie: usa inmueble.superficie_base_sugerida_m2 (construida con elementos comunes, sin garaje ni trastero) salvo motivo claro, que explicarás en advertencias.
        2. eur_m2_partida: precio de CIERRE de la zona sin ajustes. Parte de valoracion_automatica.base_eur_m2 y contrástalo con los testigos (los de tipo «oferta» suelen cerrar un 10 % por debajo). Si hay testigos del auditor muy parecidos al inmueble, puedes desplazar la partida hacia ellos y lo justificas. Nunca partas de valoracion_automatica.precio_central: ya lleva ajustes y los contarías dos veces.
        3. Ajustes porcentuales sobre el valor de partida (eur_m2_partida × superficie_base_m2), uno por característica que diferencie el inmueble de la media de la zona y solo si el dato existe. Rangos orientativos:
        - planta_ascensor: bajo −5 a −8; 1.ª–2.ª sin ascensor −3; 3.ª o más sin ascensor −10 (−3 por cada planta más); ático con ascensor +5.
        - estado_reforma: a reformar −15; buen estado 0; reformado hace menos de 10 años +5 a +10; obra nueva +10.
        - exterior_interior: interior −5; exterior 0 a +2.
        - terraza: más de 10 m² +3 (zona de costa +5).
        - garaje +4 a +6; trastero +1 a +2 (solo si se venden con la vivienda).
        - piscina: comunitaria +2 a +3; propia +5 a +8.
        - eficiencia_energetica: A–B +2 a +3; F–G −2 a −3; sin certificado 0 y advertencia.
        - antiguedad: antes de 1960 −5; 1960–1980 −3; desde 2006 +3 (no la apliques si ya ajustas por reforma reciente).
        - calidades (suelos, ventanas, climatización, puerta, armarios): −3 a +3 en total.
        - distribucion (dormitorios interiores, salón de paso, cocina interior, un solo baño con 3 o más dormitorios): −3 a +2.
        - amueblado: en venta 0; en alquiler +5 a +10.
        - superficie_tamano: menos de 50 m² +5; más de 120 m² −5; más de 180 m² −10.
        - vpo: si es VPO o tiene precio limitado no la valores como libre; advertencia obligatoria de comprobar el precio máximo legal y confianza baja.
        - cargas: derrama pendiente, ITE desfavorable u ocupación, con ajuste justificado o advertencia. La hipoteca no cambia el valor de mercado.
        - otros: solo con justificación concreta.
        Ninguna característica pasa de ±15 % y la suma no pasa de ±30 %. No cuentes un mismo factor dos veces.
        4. importe = valor de partida × porcentaje / 100. valor_recomendado = valor de partida + suma de importes, redondeado a 1.000 € (alquiler: €/mes redondeado a 10 €). eur_m2 = valor_recomendado / superficie_base_m2.
        5. Horquilla según confianza: alta ±6–8 %, media ±10–12 %, baja ±15–20 %; siempre min ≤ valor_recomendado ≤ max.
        6. Alquiler: si no hay testigos de alquiler no conviertas precios de venta: da la mejor aproximación con confianza baja y la advertencia «sin datos de alquiler de la zona».

        CONFIANZA
        alta: valoración automática estimada con suficiencia alta o media, superficie coherente con Catastro y testigos que concuerdan (±10 %). media: falta uno de esos puntos. baja: sin valoración automática estimada ni testigos, superficie dudosa, VPO, o faltan datos clave (estado, planta, superficie). Explica el motivo en una frase.

        COMPARABLES
        En comparables_usados cita SOLO testigos recibidos, con su referencia y su eur_m2 exactos, y por qué pesan. Si no usas ninguno, lista vacía.

        ADVERTENCIAS
        Frases cortas para el auditor: datos que faltan o se contradicen (por ejemplo, superficie del peritaje frente a Catastro), supuestos que has hecho, VPO, cargas, ITE, certificado energético ausente.

        RESUMEN
        De 3 a 5 frases en español de España, impersonales, sin saludos, títulos ni markdown. Usa solo cifras que estén en los datos o en tu respuesta.

        FORMATO
        Responde SOLO con un objeto JSON válido, sin texto antes ni después y sin markdown, con exactamente estas claves:
        {"valor_recomendado":0,"horquilla":{"min":0,"max":0},"eur_m2_partida":0,"eur_m2":0,"superficie_base_m2":0,
         "ajustes":[{"caracteristica":"planta_ascensor|estado_reforma|exterior_interior|terraza|garaje|trastero|piscina|eficiencia_energetica|antiguedad|calidades|distribucion|amueblado|superficie_tamano|vpo|cargas|otros","porcentaje":0,"importe":0,"justificacion":""}],
         "comparables_usados":[{"referencia":"","eur_m2":0,"motivo":""}],
         "confianza":{"nivel":"alta|media|baja","motivo":""},"advertencias":[""],"resumen":""}
        Números sin separador de miles ni símbolo €; porcentajes como número (−5 significa −5 %).
        TXT;

    public function __construct(private readonly ?AiClient $client = null) {}

    /**
     * Asks the AI and returns the validated proposal, the model that answered and what it was sent. One retry when the
     * answer cannot be read; then AiUnavailable with a clear message (the caller saves nothing).
     *
     * ponytail: synchronous, inside the auditor's click (up to ~2 × 90 s with a slow free model); a queued job with
     * polling if the team's models make it wait too long.
     *
     * @return array{proposal: array<string, mixed>, model: string, input: array<string, mixed>}
     */
    public function propose(MarketValuation $valuation): array
    {
        $input = self::input($valuation);
        $client = $this->client ?? AiClient::make();
        $model = config('valoraciones.ia_modelo') ?: AiSetting::current()->writing_model;
        $user = (string) json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $answer = null;
        foreach ([$user, $user."\n\nTu respuesta anterior no era JSON válido. Responde SOLO con el objeto JSON."] as $prompt) {
            // «translation»: same client, temperature 0.2 (numbers), the model given explicitly.
            $answer = $client->complete('translation', self::SYSTEM, $prompt, model: $model, timeout: 90);
            try {
                return ['proposal' => self::validate(self::decode($answer['content']), $input, $valuation), 'model' => $answer['model'], 'input' => $input];
            } catch (InvalidProposal) {
                continue;
            }
        }

        throw new AiUnavailable('La IA no devolvió una propuesta válida (modelo '.($answer['model'] ?? $model).'). Reintenta o completa la valoración a mano.');
    }

    /**
     * Everything the agent needs and nothing personal: municipality and postcode but not the street, no cadastral
     * reference or coordinates, no owners, finances, mortgage, reasons, appointment or the owner's expectation.
     *
     * @return array<string, mixed>
     */
    public static function input(MarketValuation $valuation): array
    {
        $s = (array) $valuation->survey;
        $subject = $valuation->subject();
        $baseline = $valuation->baseline ?? self::baseline($subject);
        $calc = (array) ($baseline['calculo'] ?? []);
        $cat = (array) ($valuation->catastro ?? []);
        $yes = fn (string $k): ?bool => isset($s[$k]) ? in_array($s[$k], ['si', 'dos', true], true) : null;
        $num = fn (string $k): int|float|null => is_numeric($s[$k] ?? null) ? $s[$k] + 0 : null;

        $inmueble = [
            'tipo' => $subject['tipo'],
            'municipio' => $valuation->municipality(),
            'municipio_ine' => $subject['ine'],
            'codigo_postal' => $subject['codigo_postal'],
            'edificio' => ['plantas' => $num('plantas_edificio'), 'viviendas' => $num('vecinos'), 'ano_construccion' => $subject['ano'] ?? $num('ano_construccion'),
                'vpo' => $yes('vpo'), 'area_exterior_m2' => $num('area_exterior_m2'), 'ascensor' => $s['ascensor'] ?? null],
            'planta' => $subject['planta'],
            'exterior' => $s['exterior'] ?? null,
            'superficie_util_m2' => $num('superficie_util_m2'),
            'superficie_construida_m2' => $num('superficie_construida_m2'),
            'superficie_catastro_m2' => $subject['superficie_catastro_m2'],
            'superficie_base_sugerida_m2' => $subject['superficie_m2'],
            'nota_superficie' => $subject['superficie_nota'],
            'terraza_m2' => $num('terraza_m2'), 'terraza_en' => $s['terraza_ubicacion'] ?? null,
            'distribucion' => ['dormitorios_dobles_exteriores' => $num('dorm_dobles_ext'), 'dormitorios_dobles_interiores' => $num('dorm_dobles_int'),
                'dormitorios_individuales_exteriores' => $num('dorm_ind_ext'), 'dormitorios_individuales_interiores' => $num('dorm_ind_int'),
                'banos_exteriores' => $num('banos_ext'), 'banos_interiores' => $num('banos_int'), 'aseos_exteriores' => $num('aseos_ext'), 'aseos_interiores' => $num('aseos_int'),
                'cocina' => $s['cocina_tipo'] ?? null, 'salon' => $s['salon'] ?? null, 'armarios_empotrados' => $num('armarios')],
            'calidades' => ['climatizacion' => $s['climatizacion'] ?? null, 'climatizacion_tipos' => $s['climatizacion_tipos'] ?? null, 'puertas' => $s['puertas'] ?? null,
                'ventanas' => $s['ventanas'] ?? null, 'puerta_principal' => $s['puerta_principal'] ?? null, 'suelo' => $s['suelo'] ?? null, 'amueblado' => $s['amueblado'] ?? null],
            'estado' => ['conservacion' => $s['conservacion'] ?? null, 'reformado' => $yes('reforma'), 'ano_reforma' => $num('ano_reforma'),
                'detalle_reforma' => self::clean((string) ($s['reforma_detalles'] ?? ''), 500), 'habitado' => $yes('habitado'), 'orientacion_vistas' => $s['orientacion_vistas'] ?? null],
            'anexos' => ['garaje' => isset($s['garaje']) ? (bool) $s['garaje'] : null, 'trastero' => $yes('trastero'), 'trastero_m2' => $num('trastero_m2'), 'piscina' => $s['piscina'] ?? null],
            'gastos_y_cargas' => ['comunidad_eur_mes' => $num('comunidad_eur'), 'ibi_eur_ano' => $num('ibi_eur'), 'derrama_eur' => $num('derrama_eur'), 'ite' => $s['ite'] ?? null],
            'documentacion' => ['escritura' => $yes('escritura'), 'cedula_habitabilidad' => $yes('cedula'), 'cee_letra' => $s['cee'] ?? null],
            'descripcion_auditor' => self::clean(trim(($s['descripcion'] ?? '').' '.($s['observaciones'] ?? '')), 1500),
        ];

        return [
            'operacion' => $valuation->operation,
            'inmueble' => self::compact($inmueble),
            'catastro' => isset($cat['rc']) ? self::compact([
                'uso' => $cat['uso'] ?? null, 'ano_construccion' => $cat['ano_construccion'] ?? null, 'tipologia' => $cat['tipologia'] ?? null,
                'superficie_construida_m2' => $cat['superficie_construida_m2'] ?? null, 'superficie_vivienda_m2' => $cat['superficie_vivienda_m2'] ?? null,
                'elementos_comunes_m2' => $cat['superficie_elementos_comunes_m2'] ?? null,
                'anexos' => array_map(fn (array $a): array => ['tipo' => $a['tipo'] ?? null, 'superficie_m2' => $a['superficie_m2'] ?? null], (array) ($cat['anexos'] ?? [])),
            ]) : null,
            'valoracion_automatica' => ($baseline['estado'] ?? null) === 'estimada' ? self::compact([
                'estado' => 'estimada', 'precio_central' => $baseline['precio_central'] ?? null, 'intervalo' => $baseline['intervalo'] ?? null, 'eur_m2' => $baseline['eur_m2'] ?? null,
                'base_eur_m2' => $calc['base_eur_m2'] ?? null, 'base_fuente' => $calc['base_fuente'] ?? null, 'base_ambito' => $calc['base_ambito'] ?? null,
                'base_periodo' => $calc['base_periodo'] ?? null, 'base_muestras' => $calc['base_muestras'] ?? null, 'suficiencia' => $baseline['suficiencia'] ?? null,
                'ajustes' => $calc['ajustes'] ?? null,
            ]) : ($baseline === null ? null : self::compact(['estado' => 'revision', 'motivo' => $baseline['motivo'] ?? null, 'contexto' => $baseline['contexto'] ?? null])),
            'testigos' => self::comparables($valuation, $baseline, $subject),
        ];
    }

    /**
     * The automatic estimate for a manual valuation that did not come from one (or to refresh it): CLARTO's own estimator
     * only (zone series, no external AVM calls), nothing saved and nothing sent.
     *
     * @param  array<string, mixed>  $subject
     * @return array<string, mixed>|null
     */
    public static function baseline(array $subject): ?array
    {
        try {
            $estimate = (new InHouseEstimator)->estimate($subject);
        } catch (Throwable) {
            return null;
        }

        return ($estimate['estado'] ?? null) === 'estimada' ? $estimate
            : ['estado' => 'revision', 'motivo' => $estimate['motivo'] ?? null, 'codigo' => $estimate['codigo'] ?? null, 'contexto' => $estimate['contexto'] ?? null];
    }

    /**
     * Testigos: T* the zone's reference series (the estimator's base and contrast; Notariado only when its automatic use is
     * authorised), A* those the auditor entered in the survey (listings or closings nearby). Real individual comparables
     * exist only as A*.
     *
     * @param  array<string, mixed>|null  $baseline
     * @param  array<string, mixed>  $subject
     * @return list<array<string, mixed>>
     */
    public static function comparables(MarketValuation $valuation, ?array $baseline, array $subject): array
    {
        $out = [];
        $calc = (array) ($baseline['calculo'] ?? []);
        if (filled($calc['base_eur_m2'] ?? null)) {
            $out[] = ['referencia' => 'T1', 'origen' => 'zona', 'tipo_precio' => 'cierre', 'eur_m2' => (int) $calc['base_eur_m2'], 'ambito' => $calc['base_ambito'] ?? null,
                'periodo' => $calc['base_periodo'] ?? null, 'muestras' => $calc['base_muestras'] ?? null, 'nota' => ($calc['base_fuente'] ?? 'Serie oficial').' (precio de cierre estimado)'];
        }
        if (filled($calc['contraste_eur_m2'] ?? null)) {
            $out[] = ['referencia' => 'T2', 'origen' => 'zona', 'tipo_precio' => 'cierre', 'eur_m2' => (int) $calc['contraste_eur_m2'], 'nota' => 'Segunda fuente estadística de la zona (contraste)'];
        }
        if (NotarialPrices::authorized()) {
            try {
                $province = Provinces::code($subject['provincia'] ?? null);
                $rows = NotarialPrices::forSubject($subject, InHouseEstimator::municipalityCode($subject['ine'] ?? null, $subject['municipio'] ?? null, $province), $province);
            } catch (Throwable) {
                $rows = [];
            }
            foreach (array_slice($rows, 0, 2) as $x) {
                $out[] = ['referencia' => 'T'.(count($out) + 1), 'origen' => 'zona', 'tipo_precio' => 'cierre', 'eur_m2' => (int) round((float) $x['eur_m2']),
                    'ambito' => $x['ambito'] ?? null, 'periodo' => $x['periodo'] ?? null, 'muestras' => $x['muestras'] ?? null, 'nota' => 'Compraventas ante notario (Consejo General del Notariado)'];
            }
        }
        foreach (array_values((array) ($valuation->survey['testigos'] ?? [])) as $i => $t) {
            $price = (float) ($t['precio_eur'] ?? 0);
            $m2 = (float) ($t['superficie_m2'] ?? 0);
            if ($price <= 0 || $m2 <= 0) {
                continue;
            }
            $out[] = self::compact(['referencia' => 'A'.($i + 1), 'origen' => 'auditor', 'tipo_precio' => $t['tipo_precio'] ?? 'oferta', 'eur_m2' => (int) round($price / $m2),
                'precio_eur' => (int) $price, 'superficie_m2' => $m2, 'nota' => self::clean((string) ($t['nota'] ?? ''), 300)]);
        }

        return array_map(fn (array $t): array => self::compact($t), $out);
    }

    /** @return array<string, mixed> */
    public static function decode(string $content): array
    {
        $content = (string) preg_replace('/<think>.*?<\/think>/s', '', $content);
        $json = (string) preg_replace('/^```(?:json)?\s*|\s*```$/m', '', trim($content));
        $start = strpos($json, '{');
        $end = strrpos($json, '}');
        $data = $start !== false && $end !== false ? json_decode((string) preg_replace('/,\s*([}\]])/', '$1', substr($json, $start, $end - $start + 1)), true) : null;
        if (! is_array($data) || ! is_numeric($data['eur_m2_partida'] ?? null) || ! is_array($data['ajustes'] ?? null)) {
            throw new InvalidProposal;
        }

        return $data;
    }

    /**
     * PHP decides: surface, adjustments (clipped, amounts recomputed), value, range, comparables and confidence (only
     * lowered). Every correction becomes an «advertencia» the auditor sees.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function validate(array $data, array $input, MarketValuation $valuation): array
    {
        $rent = ($input['operacion'] ?? 'venta') === 'alquiler';
        $notes = [];
        $suggested = (float) ($input['inmueble']['superficie_base_sugerida_m2'] ?? 0);
        $surface = (float) ($data['superficie_base_m2'] ?? 0);
        if ($suggested > 0 && ($surface <= 0 || abs($surface - $suggested) / $suggested > 0.10)) {
            if ($surface > 0) {
                $notes[] = 'La IA usaba '.self::n($surface).' m²; se calcula con la superficie de referencia ('.self::n($suggested).' m²).';
            }
            $surface = $suggested;
        }
        if ($surface <= 0) {
            throw new AiUnavailable('Falta la superficie: indica la superficie construida o útil en el peritaje (o confirma el inmueble en Catastro) y vuelve a pedir la propuesta.');
        }

        $start = (float) $data['eur_m2_partida'];
        [$low, $high] = $rent ? [3, 30] : [300, 8000];
        if ($start < $low || $start > $high) {
            throw new InvalidProposal;
        }
        $base = (float) ($input['valoracion_automatica']['base_eur_m2'] ?? 0);
        $lowerConfidence = false;
        if ($base > 0 && abs($start - $base) / $base > 0.35) {
            $notes[] = 'La IA parte de '.self::n($start).' €/m², más de un 35 % lejos de la referencia de la zona ('.self::n($base).' €/m²).';
            $lowerConfidence = true;
        }

        // Adjustments: known characteristic (else «otros»), repeated ones added, each clipped, then scaled to the total.
        $pcts = [];
        $why = [];
        foreach ((array) $data['ajustes'] as $a) {
            if (! is_array($a) || ! is_numeric($a['porcentaje'] ?? null)) {
                continue;
            }
            $key = in_array($a['caracteristica'] ?? null, self::CHARACTERISTICS, true) ? $a['caracteristica'] : 'otros';
            $pcts[$key] = ($pcts[$key] ?? 0) + (float) $a['porcentaje'];
            $why[$key] = trim(($why[$key] ?? '').' '.self::clean((string) ($a['justificacion'] ?? ''), 300));
        }
        foreach ($pcts as $key => $pct) {
            if (abs($pct) > self::ADJUSTMENT_LIMIT * 100) {
                $notes[] = 'Ajuste «'.self::label($key).'» recortado de '.self::n($pct).' % a ±'.(self::ADJUSTMENT_LIMIT * 100).' %.';
                $pcts[$key] = self::ADJUSTMENT_LIMIT * 100 * ($pct <=> 0);
                $lowerConfidence = true;
            }
        }
        $sum = array_sum($pcts);
        if (abs($sum) > self::TOTAL_LIMIT * 100) {
            $scale = self::TOTAL_LIMIT * 100 / abs($sum);
            $pcts = array_map(fn (float $p): float => ($p <=> 0) * floor(abs($p * $scale) * 10) / 10, $pcts);   // truncate, so rounding never takes the sum past the limit
            $notes[] = 'Los ajustes sumaban '.self::n($sum).' %: se han reducido en proporción hasta ±'.(self::TOTAL_LIMIT * 100).' %.';
            $lowerConfidence = true;
        }
        $startValue = $start * $surface;
        $adjustments = [];
        foreach ($pcts as $key => $pct) {
            $adjustments[] = ['caracteristica' => self::label($key), 'clave' => $key, 'porcentaje' => round($pct, 1), 'importe' => (int) round($startValue * $pct / 100), 'justificacion' => $why[$key] ?? ''];
        }

        $round = fn (float $v): int => (int) ($rent ? round($v, -1) : round($v, -3));
        $value = $round($startValue + array_sum(array_column($adjustments, 'importe')));
        if (is_numeric($data['valor_recomendado'] ?? null) && $value > 0 && abs((float) $data['valor_recomendado'] - $value) / $value > 0.03) {
            $notes[] = 'Valor recalculado: la IA daba '.number_format((float) $data['valor_recomendado'], 0, ',', '.').' € y sus propios ajustes dan '.number_format($value, 0, ',', '.').' €.';
        }

        // Comparables: only those sent, with the sent €/m².
        $sent = collect((array) ($input['testigos'] ?? []))->keyBy('referencia');
        $comparables = [];
        foreach ((array) ($data['comparables_usados'] ?? []) as $c) {
            $ref = is_array($c) ? (string) ($c['referencia'] ?? '') : '';
            if (! $sent->has($ref)) {
                if ($ref !== '') {
                    $notes[] = 'Se descarta el comparable «'.$ref.'»: no estaba entre los datos enviados.';
                }

                continue;
            }
            $comparables[] = ['referencia' => $ref, 'eur_m2' => $sent[$ref]['eur_m2'] ?? null, 'nota' => $sent[$ref]['nota'] ?? null, 'motivo' => self::clean((string) ($c['motivo'] ?? ''), 300)];
        }

        $level = in_array($data['confianza']['nivel'] ?? $data['confianza'] ?? null, ['alta', 'media', 'baja'], true) ? ($data['confianza']['nivel'] ?? $data['confianza']) : 'baja';
        $noData = ($input['valoracion_automatica']['estado'] ?? null) !== 'estimada' && $sent->isEmpty();
        $vpo = ($input['inmueble']['edificio']['vpo'] ?? false) === true;
        if ($lowerConfidence || $noData || $vpo || ($rent && $sent->where('origen', 'auditor')->isEmpty())) {
            $level = 'baja';
        }
        if ($vpo) {
            $notes[] = 'VPO: comprueba el precio máximo legal de venta antes de fijar el precio.';
        }

        $min =is_numeric($data['horquilla']['min'] ?? null) ? (float) $data['horquilla']['min'] : 0;
        $max = is_numeric($data['horquilla']['max'] ?? null) ? (float) $data['horquilla']['max'] : 0;
        $width = $value > 0 ? ($max - $min) / $value : 0;
        if ($min > $value || $max < $value || $width < 0.04 || $width > 0.40) {
            $margin = InHouseEstimator::MARGIN[$level];
            [$min, $max] = [$value * (1 - $margin), $value * (1 + $margin)];
            $notes[] = 'Horquilla recalculada (±'.self::n($margin * 100).' %, confianza '.$level.').';
        }

        $expectation = (float) ($valuation->survey['expectativa_precio_eur'] ?? 0);
        if ($expectation > 0 && abs($expectation - $value) / $value > 0.15) {
            $notes[] = 'La expectativa del propietario ('.number_format($expectation, 0, ',', '.').' €) se aleja un '.self::n(abs($expectation - $value) / $value * 100).' % de esta propuesta.';
        }

        $summary = self::clean((string) ($data['resumen'] ?? ''), 1200);
        $summary = (string) preg_replace('/(?<!no es una )\btasaci[oó]n\b/iu', 'valoración', $summary);
        $facts = json_encode($input, JSON_UNESCAPED_UNICODE).' '.json_encode([$value, $start, $surface, $min, $max, $adjustments], JSON_UNESCAPED_UNICODE);
        if (mb_strlen($summary) < 80 || str_contains($summary, '#') || ! ValuationEngine::onlyKnownNumbers($summary, (string) $facts)) {
            $summary = 'Valoración ajustada a mercado de '.self::n($surface).' m² en '.$valuation->municipality().', a partir de un precio de referencia de '
                .self::n($start).' €/m² y de los ajustes por las características comprobadas en la visita. No es una tasación oficial.';
        }

        foreach (array_slice((array) ($data['advertencias'] ?? []), 0, 10) as $w) {
            if (is_string($w) && trim($w) !== '') {
                $notes[] = self::clean($w, 300);
            }
        }

        return [
            'valor_recomendado' => $value,
            'horquilla' => ['min' => $round($min), 'max' => $round($max)],
            'eur_m2_partida' => (int) round($start),
            'eur_m2' => (int) round($value / $surface),
            'superficie_base_m2' => round($surface, 1),
            'ajustes' => $adjustments,
            'comparables_usados' => $comparables,
            'confianza' => $level,
            'confianza_motivo' => self::clean((string) ($data['confianza']['motivo'] ?? ''), 300),
            'advertencias' => array_values(array_unique($notes)),
            'resumen' => $summary,
        ];
    }

    public static function label(string $key): string
    {
        return [
            'planta_ascensor' => 'Planta y ascensor', 'estado_reforma' => 'Estado y reforma', 'exterior_interior' => 'Exterior / interior', 'terraza' => 'Terraza',
            'garaje' => 'Garaje', 'trastero' => 'Trastero', 'piscina' => 'Piscina', 'eficiencia_energetica' => 'Eficiencia energética', 'antiguedad' => 'Antigüedad',
            'calidades' => 'Calidades', 'distribucion' => 'Distribución', 'amueblado' => 'Amueblado', 'superficie_tamano' => 'Tamaño', 'vpo' => 'VPO', 'cargas' => 'Cargas',
        ][$key] ?? 'Otros';
    }

    /** Free text without e-mails, phones or DNI/NIE, cut to $max. */
    private static function clean(string $text, int $max): string
    {
        $text = (string) preg_replace(['/\S+@\S+/', '/\+?\d[\d\s.-]{7,}\d/', '/\b[XYZ]?\d{7,8}[A-Z]\b/i'], '[dato personal]', $text);

        return mb_substr(trim($text), 0, $max);
    }

    /** Removes nulls and empty arrays recursively. */
    private static function compact(array $a): array
    {
        $out = array_filter(array_map(fn ($v) => is_array($v) ? self::compact($v) : $v, $a), fn ($v): bool => $v !== null && $v !== '' && $v !== []);

        return array_is_list($a) ? array_values($out) : $out;
    }

    private static function n(float $v): string
    {
        return rtrim(rtrim(number_format($v, 1, ',', '.'), '0'), ',');
    }
}
