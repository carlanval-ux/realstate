<?php

declare(strict_types=1);

namespace App\Filament\Intelligence\StudyResource\Pages;

use App\Filament\Intelligence\StudyResource;
use App\Intelligence\Ai\StudyAssistant;
use App\Intelligence\Data\Models\Study;
use DomainException;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * «Pregunta al analista» on the study's create and edit pages: the proposal fills the form's market, which the user
 * reviews and corrects; creating or saving the study is what accepts it (and records it in the history).
 */
trait AsksAnalyst
{
    /** @var array{origen: string, consulta: string, preguntas: list<string>, notas: list<string>, aviso: ?string, run_id: ?int}|null */
    public ?array $analystProposal = null;

    public function askAnalyst(): void
    {
        $study = $this->analystStudy();
        $t = fn (string $key, array $r = []): string => __('inteligencia_pantallas.ia.'.$key, $r);
        if ($study !== null && ! StudyResource::editable($study)) {
            Notification::make()->danger()->title($t('no_editable'))->send();

            return;
        }
        try {
            $out = StudyAssistant::propose((string) ($this->data['analista_pregunta'] ?? ''), auth()->user(), $study->team_id ?? Filament::getTenant()?->getKey(), (array) ($this->data['definicion'] ?? []));
        } catch (AuthorizationException|DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            return;
        }
        if ($out['origen'] === 'ia') {
            $this->data['definicion'] = $out['definicion'];
            if (blank($this->data['titulo'] ?? null)) {
                $this->data['titulo'] = mb_strimwidth($out['consulta'], 0, 200, '…');
            }
            if ($study === null && ($this->data['tipo'] ?? null) === 'inversion') {
                $this->data['tipo'] = 'mercado';
            }
            Notification::make()->success()->title($t('propuesta_lista'))->body($out['aviso'])->send();
        } else {
            Notification::make()->warning()->title($t('sin_ia'))->body($out['aviso'])->persistent()->send();
        }
        unset($out['definicion']);
        $this->analystProposal = $out;
    }

    /** Records an accepted proposal in the study's history, once. */
    protected function logAnalyst(Study $study): void
    {
        if (($this->analystProposal['origen'] ?? null) === 'ia') {
            StudyAssistant::logProposal($study, $this->analystProposal, auth()->user());
        }
        $this->analystProposal = null;
        $this->data['analista_pregunta'] = null;
    }

    private function analystStudy(): ?Study
    {
        $record = $this->record ?? null;

        return $record instanceof Study && $record->exists ? $record : null;
    }
}
