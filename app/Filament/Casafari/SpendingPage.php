<?php

declare(strict_types=1);

namespace App\Filament\Casafari;

use App\Casafari\Casafari;
use App\Casafari\Models\Call;
use App\Casafari\Spending;
use App\Casafari\Tools;
use App\Filament\Pages\ServiceProviders;
use App\Intelligence\IntelligenceAccess;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

/** «CASAFARI › Consumo»: what is left, what is spent by day, week and month, what each thing costs and every charge. */
final class SpendingPage extends Page implements HasTable
{
    use InCasafariMenu;
    use InteractsWithTable;

    private const MCP = 'https://platform.casafari.com/mcp';

    private const OPERATIONS = ['particulares', 'comparables', 'resolver', 'inmueble', 'evolucion', 'precios', 'tiempos', 'alerta_crear', 'alerta', 'fuera_del_panel'];

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';

    protected static ?int $navigationSort = 40;

    protected static ?string $slug = 'inteligencia/casafari/consumo';

    public static function getNavigationLabel(): string
    {
        return __('casafari.consumo.menu');
    }

    public function getTitle(): string
    {
        return __('casafari.consumo.titulo');
    }

    public static function canAccess(): bool
    {
        return self::may(IntelligenceAccess::VIEW) && IntelligenceAccess::canViewUsage(auth()->user(), Filament::getTenant()?->getKey());
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('avisos')->label(__('casafari.consumo.configurar'))->icon('heroicon-m-bell-alert')->color('gray')
                ->visible(fn (): bool => ServiceProviders::canAccess())->url(fn (): string => ServiceProviders::tabUrl('casafari')),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->missingKey(),
            Html::make(fn (): View => view('casafari::consumo', ['balance' => Spending::balance(), 'configured' => Casafari::configured(), 'until' => Spending::runsOutOn(),
                'prices' => collect(['anuncio' => [], 'anuncio_valoracion' => ['valoracion' => true], 'cartera' => [], 'zona' => [], 'particulares' => []])
                    ->map(fn (array $data, string $kind): string => self::priceOf(str_replace('_valoracion', '', $kind), $data))->all()])),
            EmbeddedTable::make(),
            Section::make(__('casafari.claude.titulo'))->description(__('casafari.claude.ayuda'))->collapsible()->collapsed()->schema([
                Html::make(new HtmlString('<ol class="text-sm" style="list-style:decimal;padding-inline-start:1.25rem;display:grid;gap:.35rem">'
                    .collect(__('casafari.claude.pasos'))->map(fn (string $step): string => '<li>'.str_replace(':direccion', '<code style="user-select:all">'.self::MCP.'</code>', e($step)).'</li>')->implode('').'</ol>')),
            ]),
        ]);
    }

    public function table(Table $table): Table
    {
        $t = fn (string $key): string => __('casafari.consumo.'.$key);

        return $table
            ->heading($t('movimientos'))
            // The account is one for the whole installation, so its spending is too.
            ->query(fn (): Builder => Call::query()->with('user'))
            ->columns([
                TextColumn::make('created_at')->label($t('fecha'))->dateTime('d/m/Y H:i', 'Europe/Madrid')->sortable(),
                TextColumn::make('operacion')->label($t('operacion'))->formatStateUsing(fn (string $state): string => isset(Tools::all()[$state]) ? Tools::name($state) : $t('operaciones.'.$state)),
                TextColumn::make('user.name')->label($t('quien'))->placeholder(fn (Call $record): string => $t($record->operacion === 'fuera_del_panel' ? 'fuera' : 'automatica')),
                TextColumn::make('tokens')->label($t('coste'))->formatStateUsing(fn (int $state): string => Spending::price($state, $state))->sortable(),
                TextColumn::make('resultado')->label($t('resultado'))->badge()->formatStateUsing(fn (string $state): string => $state === 'ok' ? $t('correcta') : $state)->color(fn (string $state): string => $state === 'ok' ? 'success' : 'danger'),
            ])
            ->filters([
                SelectFilter::make('periodo')->label($t('periodo'))->options(collect(Spending::PERIODS)->mapWithKeys(fn (string $p): array => [$p => $t('periodos.'.$p)])->all())
                    ->query(fn (Builder $query, array $data): Builder => in_array($data['value'] ?? null, Spending::PERIODS, true) ? $query->where('created_at', '>=', Spending::start($data['value'])->utc()) : $query),
                SelectFilter::make('operacion')->label($t('operacion'))->options(collect(self::OPERATIONS)->mapWithKeys(fn (string $o): array => [$o => $t('operaciones.'.$o)])
                    ->union(collect(Tools::all())->where('tokens', '>', 0)->map(fn (array $tool, string $key): string => Tools::name($key)))->all())->searchable(),
            ])
            ->emptyStateHeading($t('vacio'))
            ->defaultSort('id', 'desc');
    }
}
