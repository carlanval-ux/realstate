<?php

declare(strict_types=1);

namespace App\Intelligence\Ai;

use App\Ai\AiUnavailable;
use App\Intelligence\IntelligenceAccess;
use App\Modules\ClartoModules;

/**
 * AI analyst v1 (issue #198, §2.3 and §5 area 6):
 *  - propose(): «Analiza viviendas de dos dormitorios, entre 60 y 90 m², con ascensor, en Russafa» → a study
 *    definition validated in PHP (StudyDefinition) that the user checks and launches. No figure comes from the AI:
 *    the market figures are the engines' (blocks 1 and 3), through their own interfaces.
 *  - explain(): a short comment on a result already computed; kept only if every figure exists in the result,
 *    else the caller's deterministic text.
 * Without AI it says so and the form is used.
 */
final class StudyAnalyst
{
    public const FLOW_QUERY = 'analista_consulta';

    public const FLOW_EXPLAIN = 'analista_interpretacion';

    public const QUERY_INSTRUCTIONS = <<<'TXT'
        Eres el analista de mercado de CLARTO, una inmobiliaria de Valencia y Sagunto. Conviertes la petición de un comercial en el filtro de un estudio de mercado. No calculas nada ni das cifras de mercado: solo interpretas la petición.

        Responde SOLO con un objeto JSON, sin texto antes ni después y sin bloques de código, con estas claves (null en las que la petición no diga):
        {"operacion": "venta" | "alquiler" | null,
         "tipologia": "vivienda" | "piso" | "casa" | "atico" | "duplex" | "estudio" | "local" | "oficina" | "garaje" | "trastero" | "terreno" | "edificio" | null,
         "municipio": texto | null, "distrito": texto | null, "barrio": texto | null, "codigo_postal": texto | null, "direccion": texto | null,
         "radio_metros": número | null,
         "dormitorios_min": número | null, "dormitorios_max": número | null, "banos_min": número | null,
         "superficie_min": número | null, "superficie_max": número | null,
         "precio_min": número | null, "precio_max": número | null,
         "ascensor": true | false | null, "terraza": true | false | null, "garaje": true | false | null,
         "trastero": true | false | null, "piscina": true | false | null, "exterior": true | false | null,
         "preguntas": [texto]}

        REGLAS
        - Rellena un campo solo si la petición lo dice. No deduzcas ni completes lo que falta: si no dice el municipio, "municipio" es null aunque sepas en qué municipio está el barrio.
        - Copia los nombres de lugar tal como están escritos en la petición, sin traducirlos ni corregirlos.
        - Números en cifras: «dos dormitorios» → 2; «300 mil euros» → 300000; «a 1 km» → radio_metros 1000.
        - «Dos dormitorios» a secas: dormitorios_min 2 y dormitorios_max 2. «Al menos dos» o «dos o más»: solo dormitorios_min 2.
        - «Entre 60 y 90 m²»: superficie_min 60 y superficie_max 90. «Hasta 250.000 €»: precio_max 250000. «Desde 200.000 €»: precio_min 200000.
        - «Con ascensor»: true. «Sin ascensor»: false. Si no lo menciona: null. Igual con terraza, garaje, trastero, piscina y exterior.
        - «Viviendas» en general: "vivienda". «Pisos» o «apartamentos»: "piso".
        - En "preguntas", lo que preguntarías al comercial si la petición es ambigua o le falta la zona: de tú, en castellano, máximo 3.
        TXT;

    public const EXPLAIN_INSTRUCTIONS = <<<'TXT'
        Eres el analista de mercado de CLARTO. En DATOS recibes el resultado de un estudio que ya han calculado nuestros motores. Escribe para el equipo un comentario breve (de 3 a 6 frases, en castellano y de tú, salvo que se pida otro idioma) con lo más relevante.

        REGLAS
        - Usa solo cifras que estén en DATOS y cópialas tal cual: no redondees, no sumes, no restes y no calcules porcentajes nuevos.
        - No inventes datos, tendencias ni probabilidades. Si la muestra es pequeña o la fiabilidad es baja, dilo.
        - Distingue lo observado, lo oficial, lo estimado y lo proyectado cuando DATOS lo indique.
        - Nunca lo llames tasación.
        - No nombres proveedores, portales ni bases de datos comerciales: habla de «las fuentes» o «los comparables».
        - Sin títulos, sin listas y sin formato: solo el texto.
        TXT;

    public function __construct(private readonly AiRunner $runner) {}

    public static function make(): self
    {
        return app(self::class);
    }

    public function propose(string $query, ?object $user, int|string|null $teamId): AnalystProposal
    {
        ClartoModules::ensureEnabled(IntelligenceAccess::MODULE);
        $query = trim($query);
        if (mb_strlen($query) < 5) {
            return AnalystProposal::form('Escribe qué quieres analizar (zona, tipo de inmueble, características) o rellena el formulario.');
        }
        $query = mb_substr(AiRunner::redact($query), 0, 1000);

        try {
            $call = $this->runner->run(self::FLOW_QUERY, $query, $user, $teamId);
        } catch (AiUnavailable|AiBudgetExceeded $e) {
            return AnalystProposal::form('La IA no está disponible ahora ('.$e->getMessage().'). Rellena el formulario: el estudio funciona igual.');
        }

        $raw = self::decode($call['contenido']);
        if ($raw === null) {
            $call['run']->setAside('rechazado', 'La respuesta no era un JSON válido.');

            return AnalystProposal::form('La IA no ha devuelto un filtro válido. Rellena el formulario o reformula la consulta.', $call['run']->id);
        }

        $checked = StudyDefinition::fromAi($raw, $query);
        if ($checked['descartados'] !== []) {
            $call['run']->forceFill(['detalle' => mb_strimwidth('Descartado por no estar en la consulta: '.implode(', ', $checked['descartados']), 0, 500, '…')])->save();
        }

        return new AnalystProposal($checked['definicion'], $checked['preguntas'], 'ia', $call['aviso'], $call['run']->id);
    }

    /**
     * Comment on a computed result. $template is the deterministic text used when the AI is off or cites a figure
     * that is not in the result.
     *
     * @param  array<string, mixed>  $result
     */
    public function explain(array $result, string $template, ?object $user, int|string|null $teamId, ?string $language = null): AiDraft
    {
        return $this->runner->draft(self::FLOW_EXPLAIN, $result, $template, $user, $teamId, $language);
    }

    /** @return array<string, mixed>|null the first JSON object in the answer (code fences and chatter tolerated) */
    public static function decode(string $answer): ?array
    {
        $start = strpos($answer, '{');
        $end = strrpos($answer, '}');
        if ($start === false || $end === false || $end < $start) {
            return null;
        }
        $data = json_decode(substr($answer, $start, $end - $start + 1), true);

        return is_array($data) && ! array_is_list($data) ? $data : null;
    }
}
