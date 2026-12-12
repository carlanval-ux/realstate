<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Collaborators\Collaborations;
use App\Collaborators\Collaborator;
use App\Filament\Collaborators\CollaboratorImportUi;
use App\Filament\Collaborators\CollaboratorUi;
use App\Filament\Communications\WhatsAppChatUi;
use App\Filament\Resources\CollaboratorResource\Pages\CreateCollaborator;
use App\Filament\Resources\CollaboratorResource\Pages\EditCollaborator;
use App\Filament\Resources\CollaboratorResource\Pages\ListCollaborators;
use App\Filament\Resources\CollaboratorResource\RelationManagers\AssignmentsRelationManager;
use App\Filament\Resources\CollaboratorResource\RelationManagers\NoticesRelationManager;
use App\Filament\Resources\CollaboratorResource\RelationManagers\SignaturesRelationManager;
use App\Models\User;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use App\Filament\MunicipalityField;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rules\Unique;

/** «Colaboradores» (staff): external agents and companies, their access to the collaborator panel and assignments. */
final class CollaboratorResource extends Resource
{
    protected static ?string $model = Collaborator::class;

    protected static ?string $slug = 'colaboradores';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-user-group';

    protected static ?int $navigationSort = 45;

    protected static ?string $recordTitleAttribute = 'name';

    public static function isScopedToTenant(): bool
    {
        return false;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('filament.nav_groups.people_relationships');
    }

    public static function getNavigationLabel(): string
    {
        return __('colaboradores.menu');
    }

    public static function getModelLabel(): string
    {
        return __('colaboradores.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('colaboradores.plural');
    }

    public static function canViewAny(): bool
    {
        return CollaboratorUi::staff();
    }

    public static function canCreate(): bool
    {
        return CollaboratorUi::staff() && Collaborations::enabled();
    }

    public static function canEdit(Model $record): bool
    {
        return CollaboratorUi::staff() && (int) $record->team_id === CollaboratorUi::teamId();
    }

    public static function canDelete(Model $record): bool
    {
        return false;   // «Dar de baja» keeps the history
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('team_id', CollaboratorUi::teamId())->withCount(['activeAssignments']);
    }

    /** @return list<string> */
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'legal_name', 'email', 'whatsapp'];
    }

    public static function form(Schema $schema): Schema
    {
        $f = fn (string $k): string => __('colaboradores.fields.'.$k);
        $company = fn (Get $get): bool => $get('kind') === 'empresa';

        $t = fn (string $k, array $r = []): string => __('colaboradores.ficha.'.$k, $r);
        $embed = fn (string $manager, string $key): Livewire => Livewire::make($manager, fn (?Collaborator $record): array => ['ownerRecord' => $record, 'pageClass' => EditCollaborator::class])
            ->key($key)->visible(fn (?Collaborator $record): bool => $record?->exists === true);

        // Tabs like «Proveedores de servicios» (owner, 01/12/2026: the record was one long page): ?pestana=firmas opens
        // one directly, the last one opened is remembered, and the header actions stay at the top.
        return $schema->components([Tabs::make('ficha')->id('ficha-colaborador')->persistTab()->persistTabInQueryString('pestana')->columnSpanFull()->tabs([
            Tab::make($t('datos'))->id('datos')->key('datos', isInheritable: false)->icon('heroicon-o-identification')->schema([
            Section::make(__('colaboradores.sections.contact'))->columns(2)->schema([
                ToggleButtons::make('kind')->label($f('kind'))->options(CollaboratorUi::options('kinds', Collaborator::KINDS))->default('persona')->inline()->required()->live()->columnSpanFull(),
                TextInput::make('name')->label(fn (Get $get): string => $company($get) ? $f('name_company') : $f('name'))->required()->maxLength(190),
                TextInput::make('legal_name')->label($f('legal_name'))->maxLength(190)->visible($company),
                TextInput::make('tax_id')->label($f('tax_id'))->maxLength(32),
                TextInput::make('email')->label($f('email'))->email()->maxLength(190)
                    ->unique(table: 'clarto_collaborators', column: 'email', ignoreRecord: true, modifyRuleUsing: fn (Unique $rule): Unique => $rule->where('team_id', CollaboratorUi::teamId())),
                TextInput::make('whatsapp')->label($f('whatsapp'))->tel()->maxLength(32)->placeholder('+34 600 000 000'),
                Select::make('locale')->label($f('locale'))->options(CollaboratorUi::options('locales', \App\Collaborators\Collaborator::LOCALES))->default('es')->required()->native(false),
                Repeater::make('contacts')->label($f('contacts'))->visible($company)->defaultItems(0)->columns(4)->columnSpanFull()->schema([
                    TextInput::make('name')->label($f('contact_name'))->required()->maxLength(120),
                    TextInput::make('role')->label($f('contact_role'))->maxLength(80),
                    TextInput::make('email')->label($f('contact_email'))->email()->maxLength(190),
                    TextInput::make('phone')->label($f('contact_phone'))->tel()->maxLength(32),
                ]),
            ]),
            ]),
            WhatsAppChatUi::collaboratorTab(),
            Tab::make($t('firmas'))->id('firmas')->key('firmas', isInheritable: false)->icon('heroicon-o-pencil-square')->schema([
            Section::make(__('colaboradores.sections.contract'))->description(__('colaboradores.sections.contract_help'))->columns(2)->schema([
                // The address in parts, INE municipality (the «address» line of the contract is composed from them on save).
                MunicipalityField::places(TextInput::make('address_street')->label(fn (Get $get): string => ($company($get) ? $f('address_company') : $f('address')).': '.$f('address_street'))
                    ->maxLength(200)->columnSpanFull()
                    ->helperText(fn (Get $get): ?string => blank($get('address_street')) && filled($get('address')) ? __('colaboradores.fields.address_saved', ['address' => $get('address')]) : null),
                    ['cp' => 'address_postal_code', 'ine' => 'address_city_ine']),
                TextInput::make('address_postal_code')->label($f('address_postal_code'))->maxLength(5)->live(onBlur: true)
                    ->rule('regex:/^\d{5}$/')->validationMessages(['regex' => __('propietarios.validation.postal_code')]),
                MunicipalityField::make('address_city_ine', 'address_city', 'address_postal_code')->label($f('address_city'))
                    ->required(fn (Get $get): bool => filled($get('address_street'))),
                MunicipalityField::name('address_city', 'address_city_ine', 'address_postal_code'),
                TextInput::make('mercantile_registry')->label($f('mercantile_registry'))->helperText($f('mercantile_registry_help'))->maxLength(255)->visible($company),
                TextInput::make('agent_registry')->label($f('agent_registry'))->maxLength(80),
                TextInput::make('representative_name')->label($f('representative_name'))->maxLength(190)->visible($company),
                TextInput::make('representative_tax_id')->label($f('representative_tax_id'))->maxLength(32)->visible($company),
                TextInput::make('representative_capacity')->label($f('representative_capacity'))->helperText($f('representative_capacity_help'))->maxLength(190)->visible($company)->columnSpanFull(),
            ]),
            Section::make($t('signatures'))->visibleOn('edit')->schema([$embed(SignaturesRelationManager::class, 'ficha-firmas')]),
            ]),
            Tab::make($t('inmuebles'))->id('inmuebles')->key('inmuebles', isInheritable: false)->icon('heroicon-o-home-modern')->visibleOn('edit')->schema([
                Text::make(fn (?Collaborator $record): string => filled($record?->reference_code) ? $t('code', ['code' => $record->reference_code]) : $t('code_pending')),
                Section::make($t('assignments'))->description($t('assignments_help'))->schema([$embed(AssignmentsRelationManager::class, 'ficha-inmuebles')]),
                CollaboratorImportUi::section(),
            ]),
            Tab::make($t('portales'))->id('portales')->key('portales', isInheritable: false)->icon('heroicon-o-globe-alt')->visibleOn('edit')->schema(CollaboratorImportUi::portals()),
            Tab::make($t('avisos'))->id('avisos')->key('avisos', isInheritable: false)->icon('heroicon-o-bell')->visibleOn('edit')->schema([
                Section::make($t('notices'))->description($t('notices_help'))->schema([$embed(NoticesRelationManager::class, 'ficha-avisos')]),
            ]),
            Tab::make($t('notas'))->id('notas')->key('notas', isInheritable: false)->icon('heroicon-o-user-circle')->schema([
            Section::make(__('colaboradores.sections.access'))->columns(2)->schema([
                Select::make('owner_id')->label($f('owner'))->native(false)->searchable()
                    ->options(fn (): array => User::query()->whereHas('teams', fn (Builder $q) => $q->whereKey(CollaboratorUi::teamId()))
                        ->orWhereKey(\Filament\Facades\Filament::getTenant()?->user_id)->orderBy('name')->pluck('name', 'id')->all())
                    ->default(fn (): ?int => auth()->id()),
                TextInput::make('status')->label($f('status'))->disabled()->dehydrated(false)
                    ->formatStateUsing(fn (?string $state): string => __('colaboradores.statuses.'.($state ?: Collaborator::PENDING)))
                    ->visibleOn('edit'),
                Textarea::make('notes')->label($f('notes'))->helperText($f('notes_help'))->rows(3)->columnSpanFull(),
            ]),
            ]),
        ])]);
    }

    public static function table(Table $table): Table
    {
        $f = fn (string $k): string => __('colaboradores.fields.'.$k);

        return $table
            ->columns([
                TextColumn::make('name')->label($f('name'))->searchable()->sortable()->description(fn (Collaborator $record): ?string => $record->legal_name),
                TextColumn::make('kind')->label($f('kind'))->formatStateUsing(CollaboratorUi::label('kinds')),
                TextColumn::make('email')->label($f('email'))->searchable()->placeholder('—'),
                TextColumn::make('whatsapp')->label($f('whatsapp'))->searchable()->placeholder('—'),
                TextColumn::make('owner.name')->label($f('owner'))->placeholder('—'),
                TextColumn::make('active_assignments_count')->label($f('properties')),
                TextColumn::make('status')->label($f('status'))->badge()->formatStateUsing(CollaboratorUi::label('statuses'))
                    ->color(fn (string $state): string => ['activo' => 'success', 'pendiente' => 'warning'][$state] ?? 'gray'),
            ])
            ->filters([SelectFilter::make('status')->label($f('status'))->options(CollaboratorUi::options('statuses', Collaborator::STATUSES))])
            ->recordActions([EditAction::make()])
            ->defaultSort('name');
    }

    /** Shown inside the record's tabs (form()), not as a list under the form. */
    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCollaborators::route('/'),
            'create' => CreateCollaborator::route('/create'),
            'edit' => EditCollaborator::route('/{record}/edit'),
        ];
    }
}
