<?php

declare(strict_types=1);

namespace App\Intelligence\Ai;

/**
 * A text written by AiRunner::draft(): the AI's when every figure in it exists in the facts, else the caller's
 * deterministic text (origen «plantilla»), with the reason. runId points at the audit row when a call was made.
 */
final readonly class AiDraft
{
    /** @param  'ia'|'plantilla'  $origen */
    public function __construct(
        public string $texto,
        public string $origen,
        public ?string $motivo = null,
        public ?int $runId = null,
        public ?string $aviso = null,
    ) {}

    public function fromAi(): bool
    {
        return $this->origen === 'ia';
    }

    /** @return array{texto: string, origen: string, motivo: ?string, run_id: ?int, aviso: ?string} */
    public function toArray(): array
    {
        return ['texto' => $this->texto, 'origen' => $this->origen, 'motivo' => $this->motivo, 'run_id' => $this->runId, 'aviso' => $this->aviso];
    }
}
