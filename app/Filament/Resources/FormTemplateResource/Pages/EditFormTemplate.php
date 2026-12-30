<?php

declare(strict_types=1);

namespace App\Filament\Resources\FormTemplateResource\Pages;

use App\Filament\Resources\FormTemplateResource;
use App\Signing\FormTemplate;
use App\Signing\Signing;
use App\Signing\SigningFailed;
use App\Signing\TemplateEditor;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Text;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class EditFormTemplate extends EditRecord
{
    protected static string $resource = FormTemplateResource::class;

    protected function getHeaderActions(): array
    {
        $staff = fn (): bool => FormTemplateResource::staff();

        return [
            ActionGroup::make(array_map($this->text(...), ['es', 'en', 'tr']))->label(__('plantillas.texto'))->icon('heroicon-m-pencil-square')->button(),
            Action::make('preview')->label(__('plantillas.vista'))->icon('heroicon-m-eye')->color('gray')->visible($staff)
                ->action(fn (FormTemplate $record): ?StreamedResponse => self::attempt(fn (): StreamedResponse => self::download('vista-previa-'.$record->key.'-v'.$record->version.'.pdf', Signing::documentPdf($record, [], $record->name)))),
            Action::make('activate')->label(__('plantillas.activar'))->icon('heroicon-m-check-badge')->color('success')->requiresConfirmation()->modalDescription(__('plantillas.activar_ayuda'))
                ->visible(fn (FormTemplate $record): bool => $staff() && $record->status !== 'activo')
                ->action(function (FormTemplate $record): void {
                    $record->activate();
                    $this->refreshFormData(['status']);
                    Notification::make()->success()->title(__('plantillas.activada'))->send();
                }),
            ActionGroup::make([
                Action::make('word')->label(__('plantillas.word'))->icon('heroicon-m-arrow-down-tray')->visible(fn (FormTemplate $record): bool => $staff() && TemplateEditor::path($record, 'es') !== null)
                    ->action(fn (FormTemplate $record): StreamedResponse => self::download($record->key.'-v'.$record->version.'.docx', (string) Storage::disk(config('firma.disk'))->get((string) $record->pdf_path))),
                Action::make('newVersion')->label(__('plantillas.version'))->icon('heroicon-m-document-duplicate')->requiresConfirmation()->visible($staff)
                    ->action(fn (FormTemplate $record) => $this->redirect(FormTemplateResource::getUrl('edit', ['record' => $record->newVersion()]))),
                DeleteAction::make(),
            ]),
        ];
    }

    /** The words of the document in that language, paragraph by paragraph. */
    private function text(string $locale): Action
    {
        return Action::make('text_'.$locale)->label(__('plantillas.idiomas.'.$locale))->slideOver()->modalWidth('4xl')->closeModalByClickingAway(false)
            ->visible(fn (FormTemplate $record): bool => FormTemplateResource::staff() && TemplateEditor::path($record, $locale) !== null)
            ->modalHeading(__('plantillas.texto').' · '.__('plantillas.idiomas.'.$locale))->modalDescription(__('plantillas.ayuda'))->modalSubmitActionLabel(__('plantillas.guardar'))
            ->fillForm(function (FormTemplate $record) use ($locale): array {
                $read = TemplateEditor::read($record, $locale);

                return ['sha' => $read['sha'], 'cabecera' => $read['header'], 'parrafo' => array_column(array_map(fn (int $i, array $one): array => [$i, $one['text']], array_keys($read['paragraphs']), $read['paragraphs']), 1, 0)];
            })
            ->schema(function (FormTemplate $record) use ($locale): array {
                $read = TemplateEditor::read($record, $locale);
                $n = 0;

                return [
                    Text::make(__('plantillas.aviso'))->color('warning'),
                    Text::make(__('plantillas.a_version'))->visible($record->status !== 'borrador' || $record->isLocked()),
                    Hidden::make('sha'),
                    ...array_map(fn (int $i): TextInput => TextInput::make('cabecera.'.$i)->label(__('plantillas.cabecera'))->maxLength(300), array_keys($read['header'])),
                    ...array_map(function (int $i, array $one) use (&$n): Textarea {
                        return Textarea::make('parrafo.'.$i)->label($one['heading'] ? __('plantillas.titulo') : __('plantillas.parrafo', ['n' => ++$n]))->rows($one['heading'] ? 1 : 2)->autosize()->maxLength(6000);
                    }, array_keys($read['paragraphs']), $read['paragraphs']),
                ];
            })
            ->action(function (FormTemplate $record, array $data, Action $action) use ($locale): void {
                $saved = self::attempt(fn (): FormTemplate => TemplateEditor::save($record, $locale, (string) $data['sha'], (array) ($data['parrafo'] ?? []), (array) ($data['cabecera'] ?? [])));
                if ($saved === null) {
                    $action->halt();
                }
                $new = ! $saved->is($record);
                Notification::make()->success()->title($new ? __('plantillas.guardado_version', ['v' => $saved->version]) : __('plantillas.guardado'))->send();
                $this->redirect(FormTemplateResource::getUrl('edit', ['record' => $saved]));
            });
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T|null null when it could not be done, once said why
     */
    private static function attempt(Closure $work): mixed
    {
        try {
            return $work();
        } catch (SigningFailed $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            return null;
        }
    }

    private static function download(string $name, string $bytes): StreamedResponse
    {
        return response()->streamDownload(function () use ($bytes): void {
            echo $bytes;
        }, $name);
    }
}
