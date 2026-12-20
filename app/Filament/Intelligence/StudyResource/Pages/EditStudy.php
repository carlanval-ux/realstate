<?php

declare(strict_types=1);

namespace App\Filament\Intelligence\StudyResource\Pages;

use App\Filament\Intelligence\StudyResource;
use App\Intelligence\Ai\StudyAssistant;
use App\Intelligence\Data\Models\Study;
use App\Intelligence\IntelligenceAccess;
use App\Intelligence\Studies\StudyFlow;
use Closure;
use DomainException;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Liberu\RealEstate\PropertiesFilament\Resources\PropertyResource;

/**
 * The study's screen (#193): its result, market or investment inputs, property, comparables and history, with the
 * actions its state allows. Saving goes through StudyFlow::update (history of every field); a closed study is
 * read-only and offers «Nueva versión».
 */
final class EditStudy extends EditRecord
{
    use AsksAnalyst;

    protected static string $resource = StudyResource::class;

    public function getTitle(): string
    {
        return (string) ($this->getRecord()->titulo ?? __('inteligencia_pantallas.estudios.singular'));
    }

    protected function getHeaderActions(): array
    {
        $t = fn (string $key): string => __('inteligencia_pantallas.acciones.'.$key);
        $can = fn (string $permission): bool => IntelligenceAccess::allows(auth()->user(), $this->study()->team_id, $permission);
        $state = fn (string ...$states): bool => in_array($this->study()->estado, $states, true);
        $child = fn (): ?Study => Study::query()->where('parent_id', $this->study()->getKey())->first();

        return [
            Action::make('calcular')->label($t('calcular'))->icon('heroicon-o-play')->color('primary')
                ->visible(fn (): bool => StudyResource::editable($this->study()))
                ->action(fn () => $this->attempt(function (): void {
                    $this->save(shouldRedirect: false, shouldSendSavedNotification: false);
                    StudyFlow::calculate($this->study()->refresh(), auth()->user());
                    Notification::make()->success()->title(__('inteligencia_pantallas.avisos.calculando'))->send();
                    $this->reopen();
                })),
            Action::make('validar')->label($t('validar'))->icon('heroicon-o-check-badge')->color('success')
                ->visible(fn (): bool => $state('para_revisar') && $can(IntelligenceAccess::VALIDATE))
                ->requiresConfirmation()->modalDescription($t('validar_ayuda'))
                ->action(fn () => $this->attempt(function (): void {
                    StudyFlow::validate($this->study(), auth()->user());
                    Notification::make()->success()->title(__('inteligencia_pantallas.avisos.validado'))->send();
                    $this->reopen();
                })),
            Action::make('compartir')->label($t('compartir'))->icon('heroicon-o-share')->color('primary')
                ->visible(fn (): bool => $state('validado') && $can(IntelligenceAccess::SHARE))
                ->requiresConfirmation()->modalDescription($t('compartir_ayuda'))
                ->action(fn () => $this->attempt(function (): void {
                    StudyFlow::share($this->study(), auth()->user());
                    Notification::make()->success()->title(__('inteligencia_pantallas.avisos.compartido'))->send();
                    $this->reopen();
                })),
            Action::make('explicar')->label(__('inteligencia_pantallas.ia.explicar'))->icon('heroicon-o-sparkles')->color('gray')
                ->visible(fn (): bool => StudyAssistant::canExplain($this->study(), auth()->user()))
                ->action(fn () => $this->attempt(function (): void {
                    $draft = StudyAssistant::explain($this->study(), auth()->user());
                    $draft->fromAi()
                        ? Notification::make()->success()->title(__('inteligencia_pantallas.ia.explicacion_lista'))->body($draft->aviso)->send()
                        : Notification::make()->warning()->title(__('inteligencia_pantallas.ia.explicacion_fallo'))->body($draft->motivo)->persistent()->send();
                })),
            Action::make('nueva_version')->label($t('nueva_version'))->icon('heroicon-o-document-duplicate')->color('gray')
                ->visible(fn (): bool => $state(...StudyFlow::LOCKED) && $can(IntelligenceAccess::CREATE) && $child() === null)
                ->requiresConfirmation()->modalDescription($t('nueva_version_ayuda'))
                ->action(fn () => $this->attempt(function (): void {
                    $copy = StudyFlow::newVersion($this->study(), auth()->user());
                    $this->redirect(StudyResource::getUrl('edit', ['record' => $copy]));
                })),
            Action::make('version_siguiente')->label(fn (): string => $t('ver_version').' v'.$child()?->version)->icon('heroicon-o-arrow-right')->color('gray')
                ->visible(fn (): bool => $child() !== null)->url(fn (): string => StudyResource::getUrl('edit', ['record' => $child()])),
            Action::make('version_anterior')->label(fn (): string => $t('ver_version').' v'.($this->study()->version - 1))->icon('heroicon-o-arrow-left')->color('gray')
                ->visible(fn (): bool => $this->study()->parent_id !== null)
                ->url(fn (): ?string => $this->study()->parent_id ? StudyResource::getUrl('edit', ['record' => $this->study()->parent_id]) : null),
            Action::make('ficha')->label($t('ficha'))->icon('heroicon-o-home')->color('gray')
                ->visible(fn (): bool => $this->study()->property_id !== null)
                ->url(fn (): ?string => rescue(fn (): string => PropertyResource::getUrl('edit', ['record' => $this->study()->property_id]), null, false)),
        ];
    }

    /** Polled while «calculando» (StudyReport::status): reopens the screen when the queue has finished. */
    public function refreshStudy(): void
    {
        if ($this->study()->refresh()->estado !== 'calculando') {
            $this->reopen();
        }
    }

    protected function getFormActions(): array
    {
        return StudyResource::editable($this->study()) ? parent::getFormActions() : [];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Study $record */
        $study = $this->attempt(fn (): Study => StudyFlow::update($record, auth()->user(),
            array_replace((array) $record->definicion, (array) ($data['definicion'] ?? [])), $data['titulo'] ?? $record->titulo), rethrow: true);
        $this->logAnalyst($study);

        return $study;
    }

    protected function getRedirectUrl(): ?string
    {
        return StudyResource::getUrl('edit', ['record' => $this->getRecord()]);
    }

    private function study(): Study
    {
        /** @var Study */
        return $this->getRecord();
    }

    private function reopen(): void
    {
        $this->redirect(StudyResource::getUrl('edit', ['record' => $this->getRecord()]));
    }

    /** Runs a step of the flow; a refusal (permission, state, invalid data) becomes a notification. */
    private function attempt(Closure $step, bool $rethrow = false): mixed
    {
        try {
            return $step();
        } catch (AuthorizationException|DomainException|InvalidArgumentException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
            if ($rethrow) {
                throw new Halt();
            }

            return null;
        }
    }
}
