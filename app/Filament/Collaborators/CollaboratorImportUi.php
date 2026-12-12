<?php

declare(strict_types=1);

namespace App\Filament\Collaborators;

use App\Owners\SpanishIds;
use App\Valuations\Municipalities;
use App\Support\Places;
use App\Collaborators\Collaborator;
use App\Collaborators\Import\CollaboratorImport;
use App\Collaborators\Import\CollaboratorImports;
use App\Collaborators\Import\ImportScope;
use App\Support\PropertyDetails;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Str;

/** «Importación de inmuebles» on the collaborator's record (staff) and its «Importar ahora» action. */
final class CollaboratorImportUi
{
    public static function section(): Section
    {
        $f = fn (string $k): string => __('importacion.fields.'.$k);
        $source = fn (Get $get): ?string => $get('source');
        $generic = fn (Get $get): bool => $get('source') === CollaboratorImport::FEED && in_array($get('feed_format'), ['xml', 'json'], true);
        $options = fn (string $group, array $keys): array => collect($keys)->mapWithKeys(fn (string $k): array => [$k => __("importacion.{$group}.{$k}")])->all();

        return Section::make(__('importacion.section'))->icon('heroicon-o-arrow-down-tray')->collapsible()->visibleOn('edit')
            ->relationship('import')
            ->mutateRelationshipDataBeforeCreateUsing(fn (array $data): array => $data + ['team_id' => CollaboratorUi::teamId(), 'updated_by' => auth()->id()])
            ->mutateRelationshipDataBeforeSaveUsing(fn (array $data): array => $data + ['updated_by' => auth()->id()])
            ->columns(2)
            ->schema([
                Callout::make(__('importacion.gate.title'))->warning()->columnSpanFull()
                    ->description(fn (Get $get): string => filled($get('authorized_at')) ? __('importacion.gate.ok') : __('importacion.gate.help').' '.(self::anyAuthorized() ? '' : __('importacion.gate.none_signed'))),
                ToggleButtons::make('source')->label($f('source'))->options($options('sources', CollaboratorImport::SOURCES))->default(CollaboratorImport::NONE)
                    ->inline()->required()->live()->columnSpanFull(),

                TextInput::make('feed_url')->label($f('feed_url'))->url()->maxLength(1000)->required(fn (Get $get): bool => $source($get) === CollaboratorImport::FEED)
                    ->visible(fn (Get $get): bool => $source($get) === CollaboratorImport::FEED),
                Select::make('feed_format')->label($f('feed_format'))->options($options('formats', CollaboratorImport::FORMATS))->default('kyero')->native(false)->live()
                    ->required(fn (Get $get): bool => $source($get) === CollaboratorImport::FEED)->visible(fn (Get $get): bool => $source($get) === CollaboratorImport::FEED),
                Fieldset::make($f('mapping'))->columns(3)->columnSpanFull()->visible($generic)->schema([
                    Text::make($f('mapping_help'))->columnSpanFull(),
                    ...collect(CollaboratorImport::MAPPABLE)->map(fn (string $k) => TextInput::make('feed_mapping.'.$k)->label(__('importacion.mapping.'.$k))
                        ->maxLength(200)->required(in_array($k, ['elementos', 'referencia', 'precio'], true) ? $generic : false))->all(),
                ]),

                TextInput::make('web_url')->label($f('web_url'))->helperText($f('web_url_help'))->url()->maxLength(1000)
                    ->required(fn (Get $get): bool => $source($get) === CollaboratorImport::WEB)->visible(fn (Get $get): bool => $source($get) === CollaboratorImport::WEB),
                TextInput::make('web_pattern')->label($f('web_pattern'))->helperText($f('web_pattern_help'))->maxLength(500)->placeholder('/inmueble/*')
                    ->visible(fn (Get $get): bool => $source($get) === CollaboratorImport::WEB),

                Fieldset::make($f('scope'))->columns(2)->columnSpanFull()->visible(fn (Get $get): bool => $source($get) !== CollaboratorImport::NONE)->schema([
                    Text::make($f('scope_help'))->columnSpanFull(),
                    // INE official names (Places::search); names saved before stay as they were.
                    Select::make('scope.municipios')->label($f('municipios'))->helperText($f('municipios_help'))->multiple()->searchable()->columnSpanFull()
                        ->getSearchResultsUsing(fn (string $search): array => collect(Places::search($search))->mapWithKeys(fn (string $label, int|string $ine): array => [(string) Municipalities::name((string) $ine) => $label])->all())
                        ->getOptionLabelsUsing(fn (array $values): array => array_combine($values, $values)),
                    TagsInput::make('scope.codigos_postales')->label($f('codigos_postales'))->helperText($f('codigos_postales_help'))->placeholder('46500'),
                    Select::make('scope.provincias')->label($f('provincias'))->helperText($f('provincias_help'))->multiple()->searchable()
                        ->getSearchResultsUsing(fn (string $search): array => collect(SpanishIds::PROVINCES)->filter(fn (string $p): bool => str_contains(Str::lower(Str::ascii($p)), Str::lower(Str::ascii($search))))->values()->mapWithKeys(fn (string $p): array => [$p => $p])->all())
                        ->getOptionLabelsUsing(fn (array $values): array => array_combine($values, $values)),
                    CheckboxList::make('scope.operaciones')->label($f('operaciones'))->options($options('operations', ImportScope::OPERATIONS))->columns(3),
                    CheckboxList::make('scope.tipos')->label($f('tipos'))->options($options('types', ImportScope::TYPES))->columns(2),
                    TextInput::make('scope.precio_min')->label($f('precio_min'))->numeric()->minValue(0),
                    TextInput::make('scope.precio_max')->label($f('precio_max'))->numeric()->minValue(0),
                ]),

                // «Detalles» this collaborator names its own way (owner, 02/12/2026): the common dictionary understands the
                // usual names; what it does not is listed here and staff assign it once (or ask for a new field).
                Fieldset::make($f('detail_mapping'))->columns(1)->columnSpanFull()->visible(fn (Get $get): bool => $source($get) !== CollaboratorImport::NONE)->schema([
                    Text::make($f('detail_mapping_help')),
                    Text::make(fn (?CollaboratorImport $record): string => self::unmapped($record)),
                    Repeater::make('detail_mapping')->hiddenLabel()->defaultItems(0)->reorderable(false)->columns(2)->addActionLabel($f('detail_mapping_add'))
                        ->schema([
                            TextInput::make('etiqueta')->label($f('detail_mapping_label'))->required()->maxLength(80),
                            Select::make('campo')->label($f('detail_mapping_field'))->options(PropertyDetails::mappable())->searchable()->required(),
                        ]),
                ]),

                ToggleButtons::make('schedule')->label($f('schedule'))->options($options('schedules', CollaboratorImport::SCHEDULES))->default('diario')->inline()
                    ->visible(fn (Get $get): bool => $source($get) !== CollaboratorImport::NONE),
                DatePicker::make('authorized_at')->label($f('authorized_at'))->helperText($f('authorized_at_help'))->native(false)->displayFormat('d/m/Y')
                    ->maxDate(now())->live(),
                FileUpload::make('authorization_path')->label($f('authorization_doc'))->helperText($f('authorization_doc_help'))
                    ->disk('local')->directory(fn (): string => 'colaboradores/autorizaciones/'.CollaboratorUi::teamId())->visibility('private')
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png'])->maxSize(10240)->downloadable()->columnSpanFull(),
                Toggle::make('watermark_removal_allowed')->label($f('watermark_removal_allowed'))->helperText($f('watermark_removal_allowed_help'))->default(false)->columnSpanFull(),
                Toggle::make('auto_publish')->label($f('auto_publish'))->helperText($f('auto_publish_help'))->default(false)->columnSpanFull(),

                Text::make(fn (?CollaboratorImport $record): string => self::lastRun($record))->columnSpanFull(),
            ]);
    }

    /**
     * «Portales» tab of the collaborator's record: every portal linked to the panel (config/portales.php) with one tick
     * each, none by default (owner, 01/12/2026: a decision of the team tied to the contract; what is not ticked is never
     * sent).
     *
     * @return list<\Filament\Schemas\Components\Component|\Filament\Forms\Components\Field>
     */
    public static function portals(): array
    {
        $portals = \App\Portals\Portals::names();

        return [
            Text::make(__('portales.tab.help')),
            $portals === []
                ? Text::make(__('portales.tab.none'))
                : CheckboxList::make('portals')->label(__('portales.tab.field'))->options($portals)->default([])->columns(2)->bulkToggleable(),
        ];
    }

    public static function action(Collaborator $collaborator): Action
    {
        $current = fn (): ?CollaboratorImport => $collaborator->import()->first();   // fresh: the form may have just saved it

        return Action::make('import_now')->label(__('importacion.actions.now'))->icon('heroicon-o-arrow-down-tray')->color('gray')
            ->visible(fn (): bool => ($current()?->source ?? CollaboratorImport::NONE) !== CollaboratorImport::NONE)
            ->disabled(fn (): bool => ! ($current()?->isAuthorized() ?? false))
            ->tooltip(fn (): ?string => ($current()?->isAuthorized() ?? false) ? null : __('importacion.gate.refused'))
            ->requiresConfirmation()->modalDescription(__('importacion.actions.now_help'))
            ->action(function () use ($collaborator, $current): void {
                $import = $current();
                abort_unless($import !== null && (int) $import->team_id === CollaboratorUi::teamId(), 404);
                if (! $import->isAuthorized()) {   // the gate is enforced again by CollaboratorImports::run
                    Notification::make()->danger()->title(__('importacion.gate.refused'))->send();

                    return;
                }
                $import->forceFill(['requested_at' => now(), 'requested_by' => auth()->id()])->save();
                Collaborator::log($import, 'importacion_solicitada', ['colaborador' => $collaborator->id]);
                Notification::make()->success()->title(__('importacion.actions.requested'))->send();
            });
    }

    private static function unmapped(?CollaboratorImport $import): string
    {
        $labels = $import !== null ? CollaboratorImports::unmapped($import) : [];

        return $labels === [] ? __('importacion.fields.unmapped_none')
            : __('importacion.fields.unmapped', ['list' => collect($labels)->map(fn (int $n, string $label): string => "«{$label}» ({$n})")->implode(', ')]);
    }

    private static function lastRun(?CollaboratorImport $import): string
    {
        if ($import === null || $import->last_run_at === null) {
            return __('importacion.status.never').($import?->requested_at ? ' '.__('importacion.status.requested') : '');
        }
        $counts = collect($import->last_counts ?? [])->filter()->map(fn (int $n, string $k): string => __('importacion.counts.'.$k).': '.$n)->implode(' · ');

        return __('importacion.status.last', ['date' => $import->last_run_at->format('d/m/Y H:i'), 'status' => __('importacion.status.'.$import->last_status)])
            .($counts !== '' ? ' — '.$counts : '').($import->last_message ? ' — '.Str::limit($import->last_message, 300) : '')
            .($import->requested_at ? ' '.__('importacion.status.requested') : '');
    }

    private static function anyAuthorized(): bool
    {
        return CollaboratorImport::query()->where('team_id', CollaboratorUi::teamId())->whereNotNull('authorized_at')->exists();
    }
}
