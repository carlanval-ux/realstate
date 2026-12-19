<?php

declare(strict_types=1);

namespace App\Filament\Intelligence\Prompts;

use App\Intelligence\Ai\AiFlows;
use App\Intelligence\Ai\AiLimit;
use App\Intelligence\Ai\AiPrompt;
use App\Intelligence\Ai\AiRun;
use App\Intelligence\Ai\StudyAnalyst;
use App\Intelligence\IntelligenceAccess;
use App\Models\User;
use App\Modules\ClartoModules;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;

/**
 * «Instrucciones de IA» (issue #197): the instructions of each flow of «Inteligencia inmobiliaria», edited by whoever
 * holds inteligencia.instrucciones. Saving creates a version; any older one (or the default) can be brought back.
 * Below, this month's AI consumption and the cost limits (inteligencia.proveedores edits them; «responsable» sees them).
 *
 * @property-read Schema $form
 * @property-read Schema $limitsForm
 */
final class AiInstructionsPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-sparkles';

    protected static ?string $slug = 'inteligencia/instrucciones-ia';

    protected static ?int $navigationSort = 90;

    /** @var array<string, mixed> */
    public array $data = [];

    /** @var array<string, mixed> */
    public array $limits = [];

    public string $flow = StudyAnalyst::FLOW_QUERY;

    public static function getNavigationLabel(): string
    {
        return 'Instrucciones de IA';
    }

    public static function getNavigationGroup(): string
    {
        return __('inteligencia.menu');
    }

    public function getTitle(): string
    {
        return 'Instrucciones de IA';
    }

    public static function canAccess(): bool
    {
        $team = Filament::getTenant()?->getKey();

        return ClartoModules::switchedOn(IntelligenceAccess::MODULE)
            && (IntelligenceAccess::allows(auth()->user(), $team, IntelligenceAccess::INSTRUCTIONS) || IntelligenceAccess::canViewUsage(auth()->user(), $team));
    }

    public function mount(): void
    {
        $this->loadFlow($this->flow);
        $limits = AiLimit::forTeam((int) Filament::getTenant()?->getKey());
        $this->limitsForm->fill(['limite_equipo' => $limits->limite_equipo, 'limite_usuario' => $limits->limite_usuario, 'aviso_pct' => $limits->aviso_pct]);
    }

    public function form(Schema $schema): Schema
    {
        $locked = fn (): bool => ! $this->canEdit();

        return $schema->statePath('data')->components([
            Select::make('flujo')->label('Flujo')->options(AiFlows::options())->required()->selectablePlaceholder(false)->live()
                ->afterStateUpdated(fn (?string $state) => $this->loadFlow((string) $state)),
            Textarea::make('instrucciones')->label('Instrucciones')->disabled($locked)->rows(18)->required()->minLength(20)->maxLength(20000)
                ->helperText('Lo que la IA recibe como instrucciones. Las cifras siempre salen de los motores: la IA solo interpreta y redacta, y lo que no cuadre se descarta.'),
            TextInput::make('modelo')->label('Modelo')->disabled($locked)->maxLength(200)
                ->placeholder('Vacío: el modelo de redacción de «Inteligencia artificial»')
                ->helperText('Identificador del modelo en el proveedor configurado en «Inteligencia artificial» (OpenRouter u OpenAI), por ejemplo meta-llama/llama-3.3-70b-instruct:free.'),
            TextInput::make('nota')->label('Qué cambias')->disabled($locked)->maxLength(250)->placeholder('Por ejemplo: pide también el código postal'),
        ]);
    }

    public function limitsForm(Schema $schema): Schema
    {
        $money = fn (TextInput $input): TextInput => $input->numeric()->minValue(0)->step(0.01)->suffix('$')->placeholder('Sin límite');

        return $schema->statePath('limits')->disabled(! $this->canManageLimits())->columns(3)->components([
            $money(TextInput::make('limite_equipo')->label('Límite mensual del equipo')),
            $money(TextInput::make('limite_usuario')->label('Límite mensual por persona')),
            TextInput::make('aviso_pct')->label('Avisar al llegar al')->integer()->minValue(1)->maxValue(100)->suffix('%')->required(),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Instrucciones por flujo')
                ->description('Cada vez que guardas se crea una versión nueva; las anteriores se conservan y puedes volver a cualquiera. Solo afecta a los flujos de Inteligencia inmobiliaria: la valoración gratuita y la manual no cambian.')
                ->schema([
                    Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('save')
                        ->footer([Actions::make([
                            Action::make('save')->label('Guardar como versión nueva')->submit('save')->visible(fn (): bool => $this->canEdit()),
                            Action::make('restoreDefault')->label('Volver a las predeterminadas')->color('gray')->requiresConfirmation()
                                ->modalDescription('Se guarda una versión nueva con las instrucciones que trae el programa. Las versiones actuales se conservan.')
                                ->visible(fn (): bool => $this->canEdit())->action(fn () => $this->restore(0)),
                        ])]),
                ]),
            Section::make('Versiones de este flujo')->schema([EmbeddedTable::make()]),
            Section::make('Consumo de IA este mes')->visible(fn (): bool => $this->canSeeUsage())->schema([
                Text::make(fn (): HtmlString => $this->usageSummary()),
                Form::make([EmbeddedSchema::make('limitsForm')])->id('limitsForm')->livewireSubmitHandler('saveLimits')
                    ->footer([Actions::make([Action::make('saveLimits')->label('Guardar límites')->submit('saveLimits')->visible(fn (): bool => $this->canManageLimits())])]),
            ]),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => AiPrompt::query()->where('flujo', $this->flow))
            ->defaultSort('version', 'desc')
            ->paginated([10, 25])
            ->emptyStateHeading('Sin versiones guardadas')
            ->emptyStateDescription('Se usan las instrucciones predeterminadas (versión 0). Al guardar se crea la versión 1.')
            ->columns([
                TextColumn::make('version')->label('Versión')->prefix('v'),
                IconColumn::make('activa')->label('En uso')->boolean(),
                TextColumn::make('created_at')->label('Fecha')->dateTime('d/m/Y H:i', 'Europe/Madrid'),
                TextColumn::make('autor_id')->label('Autor')->formatStateUsing(fn ($state): string => (string) (User::query()->find($state)->name ?? '—')),
                TextColumn::make('modelo')->label('Modelo')->placeholder('El de «Inteligencia artificial»'),
                TextColumn::make('nota')->label('Cambio')->wrap()->placeholder('—'),
            ])
            ->recordActions([
                Action::make('view')->label('Ver')->icon('heroicon-m-eye')->color('gray')
                    ->modalHeading(fn (AiPrompt $record): string => "Versión {$record->version}")->modalSubmitAction(false)->modalCancelActionLabel('Cerrar')
                    ->modalContent(fn (AiPrompt $record): HtmlString => new HtmlString('<pre style="white-space:pre-wrap;font-size:.85rem">'.e($record->instrucciones).'</pre>')),
                Action::make('restore')->label('Volver a esta versión')->icon('heroicon-m-arrow-uturn-left')->requiresConfirmation()
                    ->modalDescription('Se guarda como versión nueva y pasa a ser la que se usa. No se borra ninguna.')
                    ->visible(fn (AiPrompt $record): bool => $this->canEdit() && ! $record->activa)
                    ->action(fn (AiPrompt $record) => $this->restore($record->version)),
            ]);
    }

    public function save(): void
    {
        abort_unless($this->canEdit(), 403);
        $data = $this->form->getState();
        try {
            $version = AiPrompt::saveVersion($this->flow, (string) $data['instrucciones'], $data['modelo'] ?? null, $data['nota'] ?? null, auth()->id());
        } catch (InvalidArgumentException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }
        Notification::make()->title("Guardada la versión {$version->version}")->success()->send();
        $this->loadFlow($this->flow);
    }

    public function saveLimits(): void
    {
        abort_unless($this->canManageLimits(), 403);
        $data = $this->limitsForm->getState();
        $value = fn ($v): ?float => is_numeric($v) && (float) $v > 0 ? round((float) $v, 2) : null;
        AiLimit::query()->updateOrCreate(['team_id' => Filament::getTenant()?->getKey()], [
            'limite_equipo' => $value($data['limite_equipo'] ?? null), 'limite_usuario' => $value($data['limite_usuario'] ?? null), 'aviso_pct' => (int) $data['aviso_pct'],
        ]);
        Notification::make()->title('Límites guardados')->success()->send();
    }

    private function restore(int $version): void
    {
        abort_unless($this->canEdit(), 403);
        $new = AiPrompt::restore($this->flow, $version, auth()->id());
        Notification::make()->title("Guardada la versión {$new->version}")->success()->send();
        $this->loadFlow($this->flow);
    }

    private function loadFlow(string $flow): void
    {
        $this->flow = array_key_exists($flow, AiFlows::all()) ? $flow : StudyAnalyst::FLOW_QUERY;
        $active = AiPrompt::active($this->flow);
        $this->form->fill(['flujo' => $this->flow, 'instrucciones' => $active->instrucciones, 'modelo' => $active->modelo, 'nota' => null]);
        $this->resetTable();
    }

    private function usageSummary(): HtmlString
    {
        $team = Filament::getTenant()?->getKey();
        $runs = AiRun::query()->thisMonth()->where('team_id', $team);
        $limits = AiLimit::forTeam((int) $team);
        $total = (float) (clone $runs)->sum('coste');
        $lines = [sprintf('<p><strong>Equipo:</strong> %s%s en %d llamadas.</p>', AiLimit::money($total),
            $limits->limite_equipo ? ' de '.AiLimit::money($limits->limite_equipo) : '', (clone $runs)->count())];

        $perUser = (clone $runs)->selectRaw('user_id, count(*) as llamadas, sum(coste) as gasto, sum(case when resultado = ? then 1 else 0 end) as fallos', ['error'])
            ->groupBy('user_id')->orderByDesc('gasto')->limit(20)->toBase()->get();
        if ($perUser->isNotEmpty()) {
            $names = User::query()->whereIn('id', $perUser->pluck('user_id')->filter())->pluck('name', 'id');
            $lines[] = '<ul style="list-style:disc;padding-left:1.25rem">'.$perUser->map(fn ($row): string => sprintf('<li>%s: %s en %d llamadas%s</li>',
                e((string) ($names[$row->user_id] ?? 'Sistema')), AiLimit::money((float) $row->gasto), (int) $row->llamadas,
                (int) $row->fallos > 0 ? ' ('.(int) $row->fallos.' con error)' : ''))->implode('').'</ul>';
        }
        $lines[] = '<p style="font-size:.85rem;opacity:.75">El coste es el que informa el proveedor (OpenRouter, en dólares); los modelos gratuitos cuentan 0. Al pasar el porcentaje de aviso se avisa a quien la usa; al llegar al límite la IA se detiene y se sigue con el formulario.</p>';

        return new HtmlString(implode('', $lines));
    }

    private function canEdit(): bool
    {
        return IntelligenceAccess::allows(auth()->user(), Filament::getTenant()?->getKey(), IntelligenceAccess::INSTRUCTIONS);
    }

    private function canManageLimits(): bool
    {
        return IntelligenceAccess::allows(auth()->user(), Filament::getTenant()?->getKey(), IntelligenceAccess::PROVIDERS);
    }

    private function canSeeUsage(): bool
    {
        return IntelligenceAccess::canViewUsage(auth()->user(), Filament::getTenant()?->getKey());
    }
}
