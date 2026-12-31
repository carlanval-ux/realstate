<?php

declare(strict_types=1);

namespace App\Filament\Casafari;

use App\Casafari\Casafari;
use App\Casafari\DailyReport;
use App\Casafari\Models\Area;
use App\Casafari\Models\Lead;
use App\Casafari\Models\Zone;
use App\Casafari\Territory;
use App\Valuations\Municipalities;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/** «CASAFARI › Captación automática › Zonas comerciales»: how CLARTO shares out its territory. Nothing here costs money. */
final class AreasTable extends TableWidget
{
    public static function canView(): bool
    {
        return Casafari::mayRun(auth()->user(), Filament::getTenant()?->getKey());
    }

    /** On every request, not only the first: whoever stops being an administrator stops here too. */
    public function boot(): void
    {
        abort_unless(self::canView(), 403);
    }

    /**
     * @param  list<string>  $towns
     * @return array{0: int, 1: int} how many are in a programmed search, of how many
     */
    public static function coverage(array $towns): array
    {
        $on = Zone::query()->where('team_id', Filament::getTenant()?->getKey())->where('diaria', true)->get();

        return [count(array_filter($towns, fn (string $ine): bool => $on->contains(fn (Zone $zone): bool => Territory::covers($zone, $ine) === true))), count($towns)];
    }

    public function table(Table $table): Table
    {
        $t = fn (string $key, array $r = []): string => __('casafari_captacion.zonas.'.$key, $r);
        $team = Filament::getTenant()?->getKey();
        $names = fn (Area $area): string => collect($area->municipios)->map(fn (string $ine): string => Municipalities::name($ine) ?? $ine)->sort()->implode(', ');
        $form = [
            TextInput::make('nombre')->label($t('nombre'))->required()->maxLength(120),
            Select::make('municipios')->label($t('municipios'))->helperText($t('municipios_ayuda'))->multiple()->searchable()->required()
                ->options(function (?Area $record) use ($team): array {
                    $taken = Area::query()->where('team_id', $team)->when($record, fn (Builder $q) => $q->whereKeyNot($record->getKey()))->get()
                        ->flatMap(fn (Area $area): array => array_fill_keys(array_map(fn (string $ine): string => 'i'.$ine, $area->municipios), $area->nombre));

                    return collect(Municipalities::ine())->filter(fn (string $name, int|string $ine): bool => in_array(substr((string) $ine, 0, 2), ['03', '12', '46'], true))
                        ->map(fn (string $name, int|string $ine): string => $taken->has('i'.$ine) ? $name.' · '.$taken['i'.$ine] : $name)->all();
                }),
            Select::make('responsable_id')->label($t('responsable'))->helperText($t('responsable_ayuda'))->options(fn (): array => DailyReport::candidates($team)),
            Toggle::make('activa')->label($t('activa'))->helperText($t('activa_ayuda'))->default(true),
        ];
        $clean = fn (array $data): array => [...$data, 'municipios' => array_values(array_map(strval(...), $data['municipios']))];

        return $table->stackedOnMobile()
            ->heading($t('titulo'))->description($t('ayuda'))
            ->query(fn (): Builder => Area::query()->where('team_id', $team)->with('responsable')->orderByDesc('activa')->orderBy('id'))
            ->columns([
                TextColumn::make('nombre')->label($t('nombre'))->weight('medium')->description(fn (Area $record): string => str($names($record))->limit(110)->toString())->tooltip($names)->wrap(),
                TextColumn::make('activa')->label($t('estado'))->badge()->formatStateUsing(fn (bool $state): string => $t($state ? 'en_uso' : 'preparada'))->color(fn (bool $state): string => $state ? 'success' : 'gray'),
                TextColumn::make('cobertura')->label($t('cobertura'))->state(fn (Area $record): string => $t('cobertura_de', array_combine(['n', 'total'], self::coverage($record->municipios))))
                    ->color(fn (Area $record): string => ($c = self::coverage($record->municipios))[0] === $c[1] ? 'success' : ($c[0] === 0 ? 'gray' : 'warning')),
                TextColumn::make('anuncios')->label($t('anuncios'))->state(fn (Area $record): int => Lead::query()->where('team_id', $team)->whereNull('duplicado_de')->whereIn('ine', $record->municipios)->count())
                    ->url(fn (Area $record): string => PrivateSellersPage::getUrl(['filters' => ['zona_comercial' => ['values' => [$record->getKey()]]]])),
                TextColumn::make('responsable.name')->label($t('responsable'))->placeholder('—'),
            ])
            ->headerActions([
                Action::make('nueva')->label($t('nueva'))->icon('heroicon-m-plus')->schema($form)
                    ->action(function (array $data) use ($team, $clean, $t): void {
                        Area::keep(new Area(['team_id' => $team]), $clean($data));
                        Notification::make()->success()->title($t('guardada'))->send();
                    }),
            ])
            ->recordActions([
                Action::make('editar')->label($t('editar'))->icon('heroicon-m-pencil-square')->fillForm(fn (Area $record): array => $record->only(['nombre', 'municipios', 'responsable_id', 'activa']))->schema($form)
                    ->action(function (Area $record, array $data) use ($clean, $t): void {
                        Area::keep($record, $clean($data));
                        Notification::make()->success()->title($t('guardada'))->send();
                    }),
                Action::make('quitar')->label($t('quitar'))->icon('heroicon-m-trash')->color('danger')->requiresConfirmation()->modalDescription($t('quitar_ayuda'))
                    ->action(fn (Area $record) => $record->delete()),
            ])
            ->paginated(false);
    }
}
