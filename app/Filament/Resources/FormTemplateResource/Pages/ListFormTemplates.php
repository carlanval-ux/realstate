<?php

declare(strict_types=1);

namespace App\Filament\Resources\FormTemplateResource\Pages;

use App\Filament\Resources\FormTemplateResource;
use App\Signing\AutoSign;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Storage;

final class ListFormTemplates extends ListRecords
{
    protected static string $resource = FormTemplateResource::class;

    public function getSubheading(): ?string
    {
        return FormTemplateResource::staff() ? null : __('plantillas.equipo');
    }

    protected function getHeaderActions(): array
    {
        $disk = fn () => Storage::disk(config('firma.disk'));

        return [
            // Carlos's signature for CLARTO's automatic signature (App\Signing\AutoSign); without it, his typed name.
            Action::make('autoSign')->label(__('CLARTO\'s automatic signature'))->icon('heroicon-m-pencil-square')->color('gray')
                ->visible(fn (): bool => FormTemplateResource::staff() && AutoSign::enabled())
                ->modalDescription(fn (): string => $disk()->exists(AutoSign::IMAGE)
                    ? __('CLARTO signs by itself when everyone else has signed, with the signature image saved here. Upload another one to replace it.')
                    : __('CLARTO signs by itself when everyone else has signed. There is no signature image yet: the representative\'s name is used as a typed signature. Upload a PNG of the signature (transparent background) to use it instead.'))
                ->schema([
                    FileUpload::make('image')->label(__('Signature (PNG)'))->disk(fn () => config('firma.disk'))->directory('firma/clarto/subidas')
                        ->visibility('private')->acceptedFileTypes(['image/png'])->maxSize(1024)->image(),
                ])
                ->extraModalFooterActions(fn (): array => $disk()->exists(AutoSign::IMAGE) ? [
                    Action::make('removeImage')->label(__('Use the typed name'))->color('danger')->requiresConfirmation()
                        ->action(function () use ($disk): void {
                            $disk()->delete(AutoSign::IMAGE);
                            Notification::make()->title(__('Signature image removed: the typed name is used.'))->success()->send();
                        }),
                ] : [])
                ->action(function (array $data) use ($disk): void {
                    $upload = is_array($data['image'] ?? null) ? (array_values($data['image'])[0] ?? null) : ($data['image'] ?? null);
                    if (blank($upload)) {
                        return;
                    }
                    $disk()->put(AutoSign::IMAGE, (string) $disk()->get($upload));
                    $disk()->delete($upload);
                    Notification::make()->title(__('Signature saved for CLARTO\'s automatic signature.'))->success()->send();
                }),
            CreateAction::make(),
        ];
    }
}
