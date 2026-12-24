<?php

declare(strict_types=1);

namespace App\Filament\Casafari;

use App\Casafari\Casafari;
use App\Casafari\Models\Zone;
use App\Intelligence\IntelligenceAccess;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** «CASAFARI › Zonas»: where private sellers are looked for, now or every day. Administrators only: it spends. */
final class ZonesPage extends Page implements HasTable
{
    use InCasafariMenu;
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-map-pin';

    protected static ?int $navigationSort = 30;

    protected static ?string $slug = 'inteligencia/casafari/zonas';

    public static function getNavigationLabel(): string
    {
        return __('casafari.zonas.menu');
    }

    public function getTitle(): string
    {
        return __('casafari.zonas.titulo');
    }

    public static function canAccess(): bool
    {
        return self::may(IntelligenceAccess::RADAR) && Casafari::mayRun(auth()->user(), Filament::getTenant()?->getKey());
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([$this->missingKey(), EmbeddedTable::make()]);
    }

    protected function getHeaderActions(): array
    {
        $t = fn (string $key): string => __('casafari.zonas.'.$key);

        return [
            Action::make('nueva_zona')->label($t('nueva'))->icon('heroicon-m-plus')->visible(fn (): bool => self::mayRun())
                ->modalDescription($t('nueva_ayuda'))
                ->schema([
                    $this->placeField(),
                    Select::make('operacion')->label(__('casafari.particulares.operacion'))->default('sale')->placeholder($t('venta_y_alquiler'))
                        ->options(['sale' => __('casafari.operaciones.sale'), 'rent' => __('casafari.operaciones.rent')]),
                    TextInput::make('dias_atras')->label($t('dias_atras'))->integer()->minValue(1)->maxValue(89)->default(7)->required(),
                ])
                ->action(function (array $data, Action $action) use ($t): void {
                    $key = ['team_id' => Filament::getTenant()?->getKey(), 'location_id' => (int) $data['location_id'], 'operacion' => $data['operacion'] ?? null];
                    if (Zone::query()->where($key)->exists()) {
                        Notification::make()->warning()->title($t('repetida'))->send();
                        $action->halt();
                    }
                    Zone::query()->create($key + ['nombre' => mb_substr(Casafari::placeName($data['location_id']) ?? '#'.$data['location_id'], 0, 190), 'dias_atras' => $data['dias_atras']]);
                    Notification::make()->success()->title($t('creada'))->send();
                }),
        ];
    }

    public function table(Table $table): Table
    {
        $t = fn (string $key): string => __('casafari.zonas.'.$key);
        $zone = fn (Zone $record): array => ['zona_id' => $record->getKey()];

        return $table
            ->description($t('ayuda'))
            ->query(fn (): Builder => Zone::query()->where('team_id', Filament::getTenant()?->getKey()))
            ->columns([
                TextColumn::make('nombre')->label($t('lugar'))->wrap(),
                TextColumn::make('operacion')->label(__('casafari.particulares.operacion'))->state(fn (Zone $record): string => $record->operacion ? __('casafari.operaciones.'.$record->operacion) : $t('venta_y_alquiler')),
                TextColumn::make('diaria')->label($t('diaria'))->badge()->formatStateUsing(fn (bool $state): string => $t($state ? 'encendida' : 'apagada'))->color(fn (bool $state): string => $state ? 'success' : 'gray'),
                TextColumn::make('buscado_en')->label($t('ultima'))->dateTime('d/m/Y H:i', 'Europe/Madrid')->placeholder('—')
                    ->description(fn (Zone $record): ?string => $record->ultimo_resultado)->wrap(),
            ])
            ->recordActions([
                $this->paidAction('buscar', 'particulares', [], $zone)->label($t('buscar'))->icon('heroicon-m-magnifying-glass'),
                $this->paidAction('encender', 'diaria', [], $zone)->label($t('encender'))->icon('heroicon-m-play')->visible(fn (Zone $record): bool => self::mayRun() && ! $record->diaria),
                Action::make('apagar')->label($t('apagar'))->icon('heroicon-m-pause')->color('gray')->visible(fn (Zone $record): bool => $record->diaria)
                    ->action(fn (Zone $record) => $record->forceFill(['diaria' => false])->save()),
                Action::make('quitar')->label($t('quitar'))->icon('heroicon-m-trash')->color('danger')->requiresConfirmation()->modalDescription($t('quitar_ayuda'))
                    ->action(fn (Zone $record) => $record->delete()),
            ])
            ->paginated(false)
            ->emptyStateHeading($t('vacio'))->emptyStateDescription($t('nueva_ayuda'));
    }
}
