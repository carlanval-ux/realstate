<?php

declare(strict_types=1);

namespace App\Filament\Casafari;

use App\Acquisition\NurturePlan;
use App\Casafari\Models\Lead;
use App\Filament\Intelligence\StudyReport;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Tables\Filters\BaseFilter;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/** «Apuntar llamada» and the filters, the same in the list of private sellers and in the dashboard's task. */
trait LogsCalls
{
    /** @return array<int, string> */
    private static function staff(): array
    {
        return collect(Filament::getTenant()?->allUsers() ?? [])->sortBy('name')->mapWithKeys(fn ($u): array => [$u->getKey() => (string) $u->name])->all();
    }

    /** @return array<string, string> */
    private static function states(): array
    {
        return array_combine(Lead::STATES, array_map(fn (string $s): string => __('casafari.estados.'.$s), Lead::STATES));
    }

    /** @return array<string, string> */
    private static function reasons(): array
    {
        return array_combine(Lead::REASONS, array_map(fn (string $r): string => __('casafari.motivos.'.$r), Lead::REASONS));
    }

    /** @return list<BaseFilter> sale or rent, town, price and day it was advertised */
    private static function leadFilters(): array
    {
        $t = fn (string $key): string => __('casafari.particulares.'.$key);
        $range = fn (string $column): Closure => fn (Builder $query, array $data): Builder => $query
            ->when(filled($data['desde'] ?? null), fn (Builder $q) => $q->where($column, '>=', $data['desde']))
            ->when(filled($data['hasta'] ?? null), fn (Builder $q) => $q->where($column, '<=', $data['hasta'].($column === 'visto_en' ? ' 23:59:59' : '')));
        $shown = fn (string $label, Closure $format): Closure => fn (array $data): array => array_values(array_map(
            fn (string $end): string => $label.' '.mb_strtolower($t($end)).' '.$format($data[$end]), array_filter(['desde', 'hasta'], fn (string $end): bool => filled($data[$end] ?? null))));

        return [
            SelectFilter::make('operacion')->label($t('operacion'))->options(['sale' => __('casafari.operaciones.sale'), 'rent' => __('casafari.operaciones.rent')]),
            SelectFilter::make('ciudad')->label($t('ciudad'))->multiple()->searchable()
                ->options(fn (): array => Lead::query()->where('team_id', Filament::getTenant()?->getKey())->whereNotNull('ciudad')->distinct()->orderBy('ciudad')->pluck('ciudad', 'ciudad')->all()),
            Filter::make('precio')->columns(2)->columnSpan(['default' => 2])->query($range('precio'))->indicateUsing($shown($t('precio'), fn (mixed $n): string => StudyReport::euros((float) $n)))
                ->schema([
                    TextInput::make('desde')->label($t('precio').' '.mb_strtolower($t('desde')))->numeric()->minValue(0)->suffix('€')->live(debounce: 700),
                    TextInput::make('hasta')->label($t('precio').' '.mb_strtolower($t('hasta')))->numeric()->minValue(0)->suffix('€')->live(debounce: 700),
                ]),
            Filter::make('publicado')->columns(2)->columnSpan(['default' => 2])->query($range('visto_en'))->indicateUsing($shown($t('visto'), fn (string $day): string => Carbon::parse($day)->format('d/m/Y')))
                ->schema([DatePicker::make('desde')->label($t('visto').' '.mb_strtolower($t('desde'))), DatePicker::make('hasta')->label($t('visto').' '.mb_strtolower($t('hasta')))]),
        ];
    }

    /**
     * For whoever is ticked, or everyone the filters show: hand them to someone, discard them without a call, and back.
     * Appointments and signed ones are never touched; «no quiere agencia» is only for whoever was spoken to.
     *
     * @return list<BulkAction>
     */
    private static function manyAtOnce(): array
    {
        $t = fn (string $key, array $r = []): string => __('casafari.particulares.'.$key, $r);
        $done = fn (string $key, int $n, int $of): Notification => Notification::make()->success()->title(trans_choice('casafari.particulares.'.$key, $n, ['n' => $n]))
            ->body($n < $of ? $t('masivo_resto') : null)->send();

        return [
            BulkAction::make('asignar_varios')->label($t('asignar'))->icon('heroicon-m-user-plus')
                ->schema([Select::make('asignado_id')->label($t('asignado'))->options(self::staff(...))->required()])
                ->action(fn (Collection $records, array $data) => $done('asignados', Lead::query()->whereKey($records->modelKeys())->update(['asignado_id' => $data['asignado_id']]), $records->count()))
                ->deselectRecordsAfterCompletion(),
            BulkAction::make('descartar')->label($t('descartar'))->icon('heroicon-m-archive-box-x-mark')->color('danger')->modalDescription($t('descartar_ayuda'))
                ->schema([Select::make('motivo')->label($t('motivo'))->options(array_diff_key(self::reasons(), ['no_quiere' => true]))->default('zona')->required()])
                ->action(fn (Collection $records, array $data) => $done('descartados', Lead::query()->whereKey($records->modelKeys())->whereIn('estado', ['nuevo', ...Lead::OPEN])
                    ->update(['estado' => 'descartado', 'motivo' => $data['motivo'], 'volver_en' => null]), $records->count()))
                ->deselectRecordsAfterCompletion(),
            BulkAction::make('recuperar')->label($t('recuperar'))->icon('heroicon-m-arrow-uturn-left')->color('gray')->requiresConfirmation()->modalDescription($t('recuperar_ayuda'))
                ->action(fn (Collection $records) => $done('recuperados', Lead::query()->whereKey($records->modelKeys())->where('estado', 'descartado')->whereNull('contactado_en')
                    ->update(['estado' => 'nuevo', 'motivo' => null]), $records->count()))
                ->deselectRecordsAfterCompletion(),
        ];
    }

    /** Nobody answered: the next working day, unless another is chosen. */
    private static function nextTry(?string $state): ?string
    {
        return $state === 'no_contesta' ? NurturePlan::workingDaysAfter(NurturePlan::today(), 1)->toDateString() : null;
    }

    private static function logCall(): Action
    {
        $t = fn (string $key): string => __('casafari.particulares.'.$key);

        return Action::make('llamada')->label($t('llamada'))->icon('heroicon-m-phone')
            ->fillForm(fn (Lead $record): array => ['estado' => $record->estado === 'nuevo' ? null : $record->estado, 'motivo' => $record->motivo,
                'volver_en' => $record->volver_en?->toDateString() > NurturePlan::today()->toDateString() ? $record->volver_en->toDateString() : self::nextTry($record->estado),
                'asignado_id' => $record->asignado_id ?? auth()->id(), 'nota' => $record->nota, 'informado' => $record->informado_en !== null])
            ->schema([
                Select::make('estado')->label($t('estado'))->options(array_diff_key(self::states(), ['nuevo' => true]))->required()->live()
                    ->afterStateUpdated(fn (Set $set, ?string $state) => $set('volver_en', self::nextTry($state))),
                Select::make('motivo')->label($t('motivo'))->options(self::reasons())->required()->live()
                    ->visible(fn (Get $get): bool => $get('estado') === 'descartado'),
                DatePicker::make('volver_en')->label($t('volver_en'))->helperText($t('volver_en_ayuda'))->minDate(fn () => NurturePlan::today()->toDateString())
                    ->visible(fn (Get $get): bool => in_array($get('estado'), Lead::OPEN, true)),
                Checkbox::make('informado')->label($t('informado'))->helperText($t('informado_ayuda'))
                    ->visible(fn (Get $get): bool => in_array($get('estado'), Lead::TALKED, true) || ($get('estado') === 'descartado' && $get('motivo') === 'no_quiere'))->accepted(),
                Select::make('asignado_id')->label($t('asignado'))->options(self::staff(...)),
                Textarea::make('nota')->label($t('nota'))->maxLength(2000)->rows(3),
            ])
            ->action(function (Lead $record, array $data): void {
                $record->forceFill([
                    'estado' => $data['estado'], 'motivo' => $data['motivo'] ?? null, 'volver_en' => $data['volver_en'] ?? null,
                    'asignado_id' => $data['asignado_id'] ?? null, 'nota' => $data['nota'] ?? null,
                    'contactado_en' => now(), 'contactado_por' => auth()->id(),
                    'informado_en' => $record->informado_en ?? (($data['informado'] ?? false) ? now() : null),
                ])->save();
                Notification::make()->success()->title(__('casafari.particulares.guardado'))->send();
            });
    }
}
