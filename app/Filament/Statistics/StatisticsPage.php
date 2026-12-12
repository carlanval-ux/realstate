<?php

declare(strict_types=1);

namespace App\Filament\Statistics;

use App\Filament\Statistics\Widgets\ByCollaboratorChart;
use App\Filament\Statistics\Widgets\ByResponsibleChart;
use App\Filament\Statistics\Widgets\CollectionsChart;
use App\Filament\Statistics\Widgets\FeesChart;
use App\Filament\Statistics\Widgets\KpiOverview;
use App\Filament\Statistics\Widgets\MonthlyChart;
use App\Filament\Statistics\Widgets\PendingKpis;
use App\Statistics\KpiFilters;
use App\Statistics\Kpis;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Dashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;

/**
 * «Estadísticas»: the portfolio's KPIs (cards and charts) with filters set on screen — dates, responsible person,
 * collaborator, operation, municipality and type. Every figure comes from App\Statistics\Kpis; nothing is estimated.
 * The filters live in the URL and the session (Filament's dashboard filters), so a filtered view can be shared.
 */
final class StatisticsPage extends Dashboard
{
    use HasFiltersForm;

    protected static string $routePath = 'estadisticas';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?int $navigationSort = 32;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user !== null && Filament::getTenant() !== null && method_exists($user, 'hasAdminAccess') && $user->hasAdminAccess();
    }

    public static function getNavigationLabel(): string
    {
        return __('estadisticas.menu');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('filament.nav_groups.organisation');
    }

    public function getTitle(): string|Htmlable
    {
        return __('estadisticas.titulo');
    }

    public function getSubheading(): ?string
    {
        return __('estadisticas.subtitulo');
    }

    public function filtersForm(Schema $schema): Schema
    {
        $teamId = Filament::getTenant()?->getKey();
        $x = fn (string $key): string => __('estadisticas.filtros.'.$key);
        $any = $x('todos');

        return $schema->components([
            Section::make($x('titulo'))->columns(['md' => 3, 'xl' => 4])->compact()->schema([
                DatePicker::make('desde')->label($x('desde'))->native(false)->displayFormat('d/m/Y')->default(now()->startOfYear()->toDateString()),
                DatePicker::make('hasta')->label($x('hasta'))->native(false)->displayFormat('d/m/Y')->default(now()->toDateString()),
                Select::make('responsable')->label($x('responsable'))->placeholder($any)->searchable()->options(fn (): array => Kpis::responsibleOptions($teamId)),
                Select::make('colaborador')->label($x('colaborador'))->placeholder($any)->searchable()->options(fn (): array => Kpis::collaboratorOptions($teamId)),
                Select::make('operacion')->label($x('operacion'))->placeholder($any)->options(KpiFilters::operations()),
                Select::make('municipio')->label($x('municipio'))->placeholder($any)->searchable()->options(fn (): array => Kpis::municipalityOptions($teamId)),
                Select::make('tipo')->label($x('tipo'))->placeholder($any)->options(fn (): array => Kpis::typeOptions($teamId)),
            ])->columnSpanFull(),
        ]);
    }

    /** @return list<class-string|\Filament\Widgets\WidgetConfiguration> */
    public function getWidgets(): array
    {
        return [KpiOverview::class, MonthlyChart::class, ByResponsibleChart::class, ByCollaboratorChart::class,
            FeesChart::make(['by' => 'responsible']), FeesChart::make(['by' => 'collaborator']), CollectionsChart::class, PendingKpis::class];
    }

    /** @return array<string, int> */
    public function getColumns(): array
    {
        return ['default' => 1, 'lg' => 2];
    }
}
