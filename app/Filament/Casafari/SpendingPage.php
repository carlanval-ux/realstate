<?php

declare(strict_types=1);

namespace App\Filament\Casafari;

use App\Casafari\Casafari;
use App\Casafari\Models\Call;
use App\Casafari\Period;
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
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

/** «CASAFARI › Consumo»: what is left, what is spent by day, week and month, what each thing costs and every charge. */
final class SpendingPage extends Page implements HasTable
{
    use InCasafariMenu;
    use InteractsWithTable;
    use PicksPeriod;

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
        $t = fn (string $key): string => __('casafari.consumo.'.$key);

        return $schema->components([
            $this->missingKey(),
            Html::make(fn (): View => view('casafari::consumo', ['balance' => Spending::balance(), 'configured' => Casafari::configured(), 'until' => Spending::runsOutOn()])),
            Tabs::make('consumo')->persistTabInQueryString('vista')->tabs([
                Tab::make($t('evolucion'))->id('gasto')->icon('heroicon-m-chart-bar')->schema([Html::make(fn (): View => view('casafari::gasto', $this->spent()))]),
                Tab::make($t('movimientos'))->id('movimientos')->icon('heroicon-m-list-bullet')->schema([EmbeddedTable::make()]),
                Tab::make($t('precios_pestana'))->id('precios')->icon('heroicon-m-tag')->schema([Html::make(fn (): View => view('casafari::precios', ['balance' => Spending::balance(),
                    'prices' => collect(['anuncio' => [], 'anuncio_valoracion' => ['valoracion' => true], 'cartera' => [], 'zona' => [], 'particulares' => []])
                        ->map(fn (array $data, string $kind): string => self::priceOf(str_replace('_valoracion', '', $kind), $data))->all()]))]),
                Tab::make('Claude')->id('claude')->icon('heroicon-m-sparkles')->schema([
                    Text::make(__('casafari.claude.titulo'))->weight(FontWeight::SemiBold), Text::make(__('casafari.claude.ayuda')),
                    Html::make(new HtmlString('<ol class="text-sm" style="list-style:decimal;padding-inline-start:1.25rem;display:grid;gap:.35rem">'
                        .collect(__('casafari.claude.pasos'))->map(fn (string $step): string => '<li>'.str_replace(':direccion', '<code style="user-select:all">'.self::MCP.'</code>', e($step)).'</li>')->implode('').'</ol>')),
                ]),
            ]),
        ]);
    }

    /** In euros: how it goes, against the time before, and on what. @return array<string, mixed> */
    private function spent(): array
    {
        $period = $this->period();
        $calls = fn (Period $in) => Call::query()->whereBetween('created_at', [$in->from->utc(), $in->to->utc()])->where('tokens', '>', 0)->toBase()->get(['created_at', 'tokens', 'operacion']);
        $series = fn (Period $in, Collection $rows): array => array_map(fn (int|float $tokens): float => round($tokens * Spending::EUROS_PER_TOKEN, 2), $in->fill($rows->map(fn (object $call): array => [$call->created_at, (int) $call->tokens])));
        [$now, $old] = [$calls($period), $calls($period->previous())];

        return [
            'period' => $period, 'total' => Spending::euros($now->sum('tokens')), 'change' => Period::change($now->sum('tokens'), $old->sum('tokens'), Spending::euros(...)),
            'chart' => ['titulo' => __('casafari.consumo.gastado'), 'valores' => $series($period, $now), 'antes' => $series($period->previous(), $old)],
            'operations' => $now->groupBy('operacion')->map(fn (Collection $some, string $key): array => [self::operation($key), (int) $some->sum('tokens'), Spending::euros($some->sum('tokens'))])->sortByDesc(1)->values()->take(8)->all(),
        ];
    }

    private static function operation(string $key): string
    {
        return isset(Tools::all()[$key]) ? Tools::name($key) : __('casafari.consumo.operaciones.'.$key);
    }

    public function table(Table $table): Table
    {
        $t = fn (string $key): string => __('casafari.consumo.'.$key);

        return $table
            // The account is one for the whole installation, so its spending is too.
            ->query(fn (): Builder => Call::query()->with('user'))
            ->columns([
                TextColumn::make('created_at')->label($t('fecha'))->dateTime('d/m/Y H:i', 'Europe/Madrid')->sortable(),
                TextColumn::make('operacion')->label($t('operacion'))->formatStateUsing(fn (string $state): string => self::operation($state)),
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
            ->defaultSort('id', 'desc')->stackedOnMobile();
    }
}
