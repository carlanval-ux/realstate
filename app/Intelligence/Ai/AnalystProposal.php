<?php

declare(strict_types=1);

namespace App\Intelligence\Ai;

use App\Intelligence\Data\Contracts\MarketQuery;

/**
 * What the AI analyst proposes for a natural-language query (issue #198): a validated study definition the user sees,
 * corrects and confirms before anything runs, plus the questions about what is missing. origen «formulario» = no AI
 * was used (no key, limit reached, provider down, answer not valid) and $aviso says why: the user fills the form.
 */
final readonly class AnalystProposal
{
    /**
     * @param  array<string, mixed>  $definicion  StudyDefinition's shape (MarketQuery names + municipio)
     * @param  list<string>  $preguntas
     * @param  'ia'|'formulario'  $origen
     */
    public function __construct(
        public array $definicion,
        public array $preguntas,
        public string $origen,
        public ?string $aviso = null,
        public ?int $runId = null,
    ) {}

    public static function form(string $why, ?int $runId = null): self
    {
        return new self(self::empty(), [], 'formulario', $why, $runId);
    }

    /** @return array<string, mixed> */
    public static function empty(): array
    {
        return ['operacion' => null, 'tipologia' => null, 'municipio' => null, 'municipioIne' => null, 'codigoPostal' => null,
            'distrito' => null, 'barrio' => null, 'direccion' => null, 'radioMetros' => null, 'filtros' => []];
    }

    /** For the data engine (ProviderRegistry::query) once the user has confirmed the definition. */
    public function toMarketQuery(): MarketQuery
    {
        $d = $this->definicion;

        return new MarketQuery(
            operacion: $d['operacion'] ?? 'venta',
            tipologia: $d['tipologia'] ?? null,
            municipioIne: $d['municipioIne'] ?? null,
            codigoPostal: $d['codigoPostal'] ?? null,
            distrito: $d['distrito'] ?? null,
            barrio: $d['barrio'] ?? null,
            direccion: $d['direccion'] ?? null,
            radioMetros: isset($d['radioMetros']) ? (float) $d['radioMetros'] : null,
            filtros: (array) ($d['filtros'] ?? []),
        );
    }

    /** @return array{definicion: array<string, mixed>, preguntas: list<string>, origen: string, aviso: ?string, run_id: ?int} */
    public function toArray(): array
    {
        return ['definicion' => $this->definicion, 'preguntas' => $this->preguntas, 'origen' => $this->origen, 'aviso' => $this->aviso, 'run_id' => $this->runId];
    }
}
