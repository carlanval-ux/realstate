<?php

declare(strict_types=1);

namespace App\Filament\Capture;

use App\Capture\CaptureAccess;
use App\Capture\Models\Campaign;
use App\Capture\Models\Text;
use App\Capture\Profiles;
use App\Capture\Sequences;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;

/** «Mensajes y secuencias»: exactly what is written. Changing one makes a new version, and nothing is sent until it is approved. */
final class TextsPage extends Page implements HasTable
{
    use InCapture;
    use InteractsWithTable;

    private const GROUP = 'mensaje';

    private const NEEDS = [CaptureAccess::OPERATE, CaptureAccess::CONFIGURE];

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chat-bubble-bottom-center-text';

    protected static ?int $navigationSort = 11;

    protected static ?string $slug = 'mensajes';

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('nuevo')->label(__('captacion.mensajes.nuevo'))->modalSubmitActionLabel(__('captacion.guardar'))->icon('heroicon-m-plus')->visible(fn (): bool => self::may(CaptureAccess::CONFIGURE))
                ->schema([
                    Select::make('etapa')->label(__('captacion.campos.etapa'))->options(collect(Text::STAGES)->mapWithKeys(fn (string $s): array => [$s => __('captacion.etapas.'.$s)])->all())->required()->live()->default('inicial'),
                    TextInput::make('objecion')->label(__('captacion.campos.objecion'))->maxLength(60)->required()->visible(fn (Get $get): bool => $get('etapa') === 'objecion'),
                    Select::make('objecion')->label(__('captacion.campos.objecion_llamada'))->options(collect(Text::OBJECTIONS)->mapWithKeys(fn (string $one): array => [$one => __('captacion.objeciones.'.$one)])->all())->placeholder(__('captacion.campos.cualquiera'))
                        ->visible(fn (Get $get): bool => in_array(Sequences::of((string) $get('etapa')), ['llamada', 'propuesta'], true)),
                    Select::make('perfil')->label(__('captacion.campos.perfil'))->options(Profiles::names())->placeholder(__('captacion.campos.cualquiera')),
                    Select::make('campaign_id')->label(__('captacion.campos.campana'))->options(fn (): array => Campaign::query()->where('team_id', self::team())->where('estado', '!=', 'archivada')->pluck('nombre', 'id')->all())->placeholder(__('captacion.mensajes.biblioteca')),
                    Select::make('idioma')->label(__('captacion.campos.idioma'))->options(self::languages())->default('es')->required()->selectablePlaceholder(false),
                    Select::make('variante')->label(__('captacion.campos.variante'))->options(array_combine(Text::VARIANTS, Text::VARIANTS))->placeholder(__('captacion.mensajes.control'))->helperText(__('captacion.mensajes.variante_ayuda'))->live(),
                    Select::make('elemento')->label(__('captacion.campos.elemento'))->options(collect(Text::ELEMENTS)->mapWithKeys(fn (string $e): array => [$e => __('captacion.mensajes.elementos.'.$e)])->all())->required()->visible(fn (Get $get): bool => filled($get('variante'))),
                    self::bodyField(),
                ])
                ->action(fn (array $data) => self::attempt(fn () => Text::draft([...$data, 'team_id' => self::team()]), __('captacion.mensajes.borrador_guardado'))),
        ];
    }

    public function table(Table $table): Table
    {
        $configure = fn (): bool => self::may(CaptureAccess::CONFIGURE);
        $stages = collect(Text::STAGES)->mapWithKeys(fn (string $s): array => [$s => __('captacion.etapas.'.$s)])->all();
        $inUse = fn (Text $text): ?int => $text->versions()->where('estado', 'aprobado')->value('version');

        return $table
            // The latest version of each text.
            ->query(fn (): Builder => Text::query()->whereIn('id', Text::query()->selectRaw('max(id)')->where('team_id', self::team())->whereIn('etapa', Text::STAGES)->groupBy('campaign_id', 'perfil', 'etapa', 'objecion', 'idioma', 'variante'))->with('campaign'))
            ->columns([
                TextColumn::make('etapa')->label(__('captacion.campos.texto'))->state(fn (Text $record): string => $record->label())->weight(FontWeight::Medium)->wrap()->sortable()
                    ->description(fn (Text $record): string => str($record->cuerpo)->squish()->limit(90)->toString()),
                TextColumn::make('campaign.nombre')->label(__('captacion.campos.campana'))->default(__('captacion.mensajes.biblioteca'))->wrap()->visibleFrom('xl'),
                TextColumn::make('idioma')->label(__('captacion.campos.idioma'))->formatStateUsing(fn (string $state): string => self::languages()[$state] ?? $state)->visibleFrom('xl'),
                TextColumn::make('estado')->label(__('captacion.campos.estado'))->badge()->state(fn (Text $record): string => $record->estado)->formatStateUsing(fn (string $state, Text $record): string => __('captacion.mensajes.estados.'.$state).' · v'.$record->version)
                    ->color(fn (string $state): string => ['aprobado' => 'success', 'borrador' => 'warning'][$state] ?? 'gray')
                    ->description(fn (Text $record): ?string => $record->estado === 'borrador' ? (($v = $inUse($record)) === null ? __('captacion.mensajes.ninguna_en_uso') : __('captacion.mensajes.en_uso', ['v' => $v])) : null),
            ])
            ->filters([
                SelectFilter::make('etapa')->label(__('captacion.campos.etapa'))->multiple()->options($stages),
                SelectFilter::make('perfil')->label(__('captacion.campos.perfil'))->multiple()->options(Profiles::names()),
                SelectFilter::make('estado')->label(__('captacion.campos.estado'))->options(['borrador' => __('captacion.mensajes.estados.borrador'), 'aprobado' => __('captacion.mensajes.estados.aprobado')]),
            ])->filtersFormColumns(3)->deferFilters(false)
            ->recordActions([
                Action::make('ver')->label(__('captacion.mensajes.ver'))->icon('heroicon-m-eye')->color('gray')->modalHeading(fn (Text $record): string => $record->label())
                    ->modalContent(fn (Text $record): View => view('captacion::texto', ['sample' => self::sample($record), 'versions' => $record->versions()->with('aprobadoPor')->orderByDesc('version')->limit(20)->get()]))->modalSubmitAction(false)->modalCancelActionLabel(__('captacion.cerrar')),
                Action::make('editar')->label(__('captacion.editar'))->modalSubmitActionLabel(__('captacion.guardar'))->icon('heroicon-m-pencil-square')->visible($configure)->modalHeading(fn (Text $record): string => $record->label())->modalDescription(__('captacion.mensajes.editar_ayuda'))
                    ->fillForm(fn (Text $record): array => ['cuerpo' => $record->cuerpo])->schema([self::bodyField()])
                    ->action(fn (Text $record, array $data) => self::attempt(fn () => Text::draft([...$record->only([...Text::KEY, 'elemento']), 'cuerpo' => $data['cuerpo']]), __('captacion.mensajes.borrador_guardado'))),
                Action::make('aprobar')->label(__('captacion.mensajes.aprobar'))->icon('heroicon-m-check')->color('success')->visible(fn (Text $record): bool => $configure() && $record->estado === 'borrador')
                    ->modalHeading(fn (Text $record): string => __('captacion.mensajes.aprobar').' · '.$record->label())->modalContent(fn (Text $record): View => view('captacion::texto', ['sample' => self::sample($record), 'versions' => collect()]))->modalSubmitActionLabel(__('captacion.mensajes.aprobar'))
                    ->action(fn (Text $record) => self::attempt(fn () => $record->approve(), __('captacion.mensajes.aprobado_hecho'))),
            ])
            ->emptyStateHeading(__('captacion.mensajes.vacio'))->emptyStateDescription(__('captacion.mensajes.vacio_ayuda'))
            ->defaultSort('etapa')->defaultPaginationPageOption(10)->stackedOnMobile();
    }

    /** How it reads, with made-up details that say they are. */
    public static function sample(?Text $text): ?string
    {
        if ($text === null) {
            return null;
        }
        $values = collect(Text::VARIABLES)->mapWithKeys(fn (string $v): array => ['{'.$v.'}' => __('captacion.ejemplo.'.$v)])->all();
        $settings = self::settings();
        $values['{enlace_privacidad}'] = $settings->get('privacidad_url') ?? $values['{enlace_privacidad}'];

        $body = $text->cuerpo.($text->etapa === 'inicial' && filled($settings->get('pie_inicial')) ? "\n\n".$settings->get('pie_inicial') : '');

        return strtr((string) preg_replace('/\[\[([^\[\]|]*)(?:\|[^\[\]]*)?\]\]/u', '$1', $body), $values);
    }

    /** @return array<string, string> */
    public static function languages(): array
    {
        return array_combine(Text::LANGUAGES, array_map(fn (string $l): string => __('captacion.idiomas.'.$l), Text::LANGUAGES));
    }

    private static function bodyField(): Textarea
    {
        return Textarea::make('cuerpo')->label(__('captacion.campos.texto'))->required()->rows(9)->maxLength(2000)->helperText(__('captacion.mensajes.variables', ['lista' => '{'.implode('}, {', Text::VARIABLES).'}']))
            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                if (($problem = Text::problem((string) $value)) !== null) {
                    $fail($problem);
                }
            });
    }
}
