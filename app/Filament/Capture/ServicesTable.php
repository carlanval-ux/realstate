<?php

declare(strict_types=1);

namespace App\Filament\Capture;

use App\Capture\CaptureAccess;
use App\Capture\Models\Event;
use App\Capture\Models\Service;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/** «Configuración › Servicios»: what is offered to the seller, its fee and what it includes. One not in use is never offered. */
final class ServicesTable extends TableWidget
{
    public static function canView(): bool
    {
        return CaptureAccess::allows(auth()->user(), Filament::getTenant()?->getKey(), CaptureAccess::CONFIGURE);
    }

    /** On every request, not only the first: whoever stops being an administrator stops here too. */
    public function boot(): void
    {
        abort_unless(self::canView(), 403);
    }

    public function table(Table $table): Table
    {
        $t = fn (string $key): string => __('captacion.servicios.'.$key);
        $team = Filament::getTenant()?->getKey();
        $form = [
            TextInput::make('nombre')->label(__('captacion.campos.nombre'))->required()->maxLength(120),
            TextInput::make('comision')->label($t('comision'))->numeric()->minValue(0)->maxValue(100)->step(0.01)->suffix('%'),
            TextInput::make('impuestos')->label($t('impuestos'))->helperText($t('impuestos_ayuda'))->maxLength(160),
            Textarea::make('alcance')->label($t('alcance'))->rows(3)->maxLength(4000),
            Textarea::make('condiciones')->label($t('condiciones'))->rows(3)->maxLength(4000),
            Textarea::make('argumentario')->label($t('argumentario'))->helperText($t('argumentario_ayuda'))->rows(4)->maxLength(4000),
            Toggle::make('activo')->label($t('activo'))->helperText($t('activo_ayuda')),
        ];
        $save = function (Service $service, array $data) use ($team): void {
            $service->fill($data)->save();
            Event::log((int) $team, 'config', __('captacion.servicios.evento', ['nombre' => $service->nombre]));
            Notification::make()->success()->title(__('captacion.guardado'))->send();
        };

        return $table->stackedOnMobile()
            ->heading($t('titulo'))->description($t('ayuda'))
            ->query(fn (): Builder => Service::query()->where('team_id', $team)->orderByDesc('activo')->orderBy('nombre'))
            ->columns([
                TextColumn::make('nombre')->label(__('captacion.campos.nombre'))->weight(FontWeight::Medium)->wrap()->description(fn (Service $record): ?string => $record->alcance === null ? null : str($record->alcance)->squish()->limit(110)->toString()),
                TextColumn::make('comision')->label($t('comision'))->formatStateUsing(fn (float $state): string => rtrim(rtrim(number_format($state, 2, ',', ''), '0'), ',').' %')->placeholder('—')->description(fn (Service $record): ?string => $record->impuestos),
                TextColumn::make('activo')->label(__('captacion.campos.estado'))->badge()->formatStateUsing(fn (bool $state): string => $t($state ? 'en_uso' : 'sin_uso'))->color(fn (bool $state): string => $state ? 'success' : 'gray'),
            ])
            ->headerActions([Action::make('nuevo')->label($t('nuevo'))->modalSubmitActionLabel(__('captacion.guardar'))->icon('heroicon-m-plus')->schema($form)->action(fn (array $data) => $save(new Service(['team_id' => $team]), $data))])
            ->recordActions([
                Action::make('editar')->label(__('captacion.editar'))->modalSubmitActionLabel(__('captacion.guardar'))->icon('heroicon-m-pencil-square')->schema($form)
                    ->fillForm(fn (Service $record): array => $record->only(['nombre', 'comision', 'impuestos', 'alcance', 'condiciones', 'argumentario', 'activo']))->action(fn (Service $record, array $data) => $save($record, $data)),
            ])
            ->emptyStateHeading($t('vacio'))->paginated(false);
    }
}
