<?php

declare(strict_types=1);

namespace App\Intelligence\Studies;

use App\Intelligence\Data\Models\Study;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * «Calcular» in the queue (Horizon), with limited retries (#193). A study that is no longer «calculando» (someone
 * edited it meanwhile) is left alone. After the last failure the study shows «Error» with the reason, never a figure.
 */
final class RunStudy implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public int $timeout = 300;

    /** @var list<int> seconds between attempts */
    public array $backoff = [10, 60];

    public function __construct(public int $studyId, public ?int $userId = null) {}

    public function handle(): void
    {
        $study = Study::query()->find($this->studyId);
        if ($study === null || $study->estado !== 'calculando') {
            return;
        }
        StudyCalculator::run($study, $this->userId ? User::query()->find($this->userId) : null);
    }

    public function failed(Throwable $e): void
    {
        Log::warning('Inteligencia: el cálculo del estudio falló', ['estudio' => $this->studyId, 'error' => mb_strimwidth($e->getMessage(), 0, 300, '…')]);
        $study = Study::query()->find($this->studyId);
        if ($study === null || $study->estado !== 'calculando') {
            return;
        }
        $study->forceFill(['faltas' => [['source' => 'calculo', 'reason' => __('inteligencia_pantallas.calculo.error', ['error' => mb_strimwidth($e->getMessage(), 0, 200, '…')])]]]);
        StudyFlow::moveTo($study, 'error', null);
        $study->save();
    }
}
