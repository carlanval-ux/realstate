<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Documents\CompanyDocument;
use App\Filament\Resources\FormTemplateResource\Pages;
use App\Signing\DocxPdf;
use App\Signing\FormTemplate;
use App\Signing\Signing;
use App\Signing\SigningFailed;
use App\Signing\TemplateEditor;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * «Formularios»: catalogue of document templates for signature. A version already sent is read-only (only its
 * status changes); "New version" copies it as a draft with the next number.
 */
final class FormTemplateResource extends Resource
{
    protected static ?string $model = FormTemplate::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $slug = 'formularios';

    protected static ?int $navigationSort = 40;

    /** Data the fields can be filled from (dot paths; "a|b" = first one with a value). */
    public const SOURCES = [
        'propietario.name', 'propietario.email', 'propietario.phone', 'propietario.perfil.tax_id', 'propietario.perfil.fiscal_address',
        'propietario.perfil.fiscal_city', 'propietario.perfil.representative_name', 'propietario.metadata.documento',
        'propietario.domicilio', 'propietario.domicilio_fiscal', 'propietario.domicilio_postal', 'inmueble.domicilio', 'inmueble.referencia_catastral', 'inmueble.gastos_incluidos',
        'inmueble.renta_fija', 'inmueble.renta_negociable', 'inmueble.renta_mensual', 'inmueble.renta_minima', 'inmueble.renta_maxima',
        'inmueble.referencia', 'inmueble.address', 'inmueble.postal_code', 'inmueble.municipio', 'inmueble.area_sqft', 'inmueble.bedrooms',
        'inmueble.bathrooms', 'inmueble.price', 'inmueble.operacion', 'encargo.subject', 'hoy',
        'colaborador.name', 'colaborador.legal_name', 'colaborador.tax_id', 'colaborador.email', 'colaborador.whatsapp', 'colaborador.address',
        'colaborador.mercantile_registry', 'colaborador.agent_registry', 'colaborador.representative_name', 'colaborador.representative_tax_id',
        'colaborador.representative_capacity', 'colaborador.contacts.0.name', 'colaborador.contacts.0.email', 'colaborador.contacts.0.phone',
        'clarto.razon_social', 'clarto.cif', 'clarto.domicilio', 'clarto.registro_mercantil', 'clarto.representante', 'clarto.representante_nif',
        'clarto.representante_cargo', 'clarto.correo', 'clarto.telefono', 'clarto.localidad',
        // Owner contract placeholders (Signing::contractKeys): a field with one of these keys and no source reads it by itself.
        'contrato.propietario_nombre', 'contrato.propietario_apellido1', 'contrato.propietario_apellido2', 'contrato.propietario_tipo_documento',
        'contrato.propietario_documento', 'contrato.propietario_direccion', 'contrato.propietario_cp', 'contrato.propietario_municipio',
        'contrato.propietario_provincia', 'contrato.propietario_pais', 'contrato.propietario_email', 'contrato.propietario_telefono',
        'contrato.propietario_nombre_completo', 'contrato.propietario_titularidad', 'contrato.propietario_firmante', 'contrato.propietario_firmante_documento',
        'contrato.propietario_fisica', 'contrato.propietario_juridica', 'contrato.propietario_razon_social', 'contrato.propietario_representante',
        'contrato.propietario_representante_documento', 'contrato.inmueble_tipo', 'contrato.inmueble_direccion', 'contrato.inmueble_cp',
        'contrato.inmueble_municipio', 'contrato.inmueble_provincia', 'contrato.referencia_catastral', 'contrato.gastos_incluidos',
        'contrato.renta_fija', 'contrato.renta_negociable', 'contrato.renta_mensual', 'contrato.renta_minima', 'contrato.renta_maxima',
        'contrato.fecha_firma',
        'contrato.propietario_forma_juridica', 'contrato.propietario_domicilio_social', 'contrato.propietario_datos_registrales',
        'contrato.representante_nombre_completo', 'contrato.representante_tipo_documento', 'contrato.representante_documento', 'contrato.representante_cargo',
        'contrato.representante_titulo', 'contrato.representante2_nombre_completo', 'contrato.representante2_tipo_documento',
        'contrato.representante2_documento', 'contrato.representante2_cargo', 'contrato.lugar_firma',
    ];

    public static function staff(): bool
    {
        $user = auth()->user();

        return $user !== null && method_exists($user, 'isAdmin') && $user->isAdmin();
    }

    /** The team too: only those in use, to be read and downloaded. Changing them is of staff(). */
    public static function canViewAny(): bool
    {
        return self::staff() || CompanyDocument::canAccess(auth()->user(), Filament::getTenant()?->getKey());
    }

    public static function canCreate(): bool
    {
        return self::staff();
    }

    public static function canEdit(Model $record): bool
    {
        return self::staff();
    }

    public static function canDelete(Model $record): bool
    {
        return self::staff() && $record instanceof FormTemplate && ! $record->isLocked() && ! $record->requests()->exists();
    }

    /** The fictitious form only exists for the test suites (they copy it inside their own transaction): never listed. */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('fictitious', false)->when(! self::staff(), fn (Builder $query) => $query->where('status', 'activo'));
    }

    public static function isScopedToTenant(): bool
    {
        return false;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('filament.nav_groups.instructions_media');
    }

    public static function getNavigationLabel(): string
    {
        return __('Forms');
    }

    public static function getModelLabel(): string
    {
        return __('form');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Forms');
    }

    public static function form(Schema $schema): Schema
    {
        $locked = fn (?FormTemplate $record): bool => $record?->isLocked() ?? false;

        return $schema->components([
            Section::make(__('Template'))->columns(3)
                ->description(fn (?FormTemplate $record): ?string => $record?->isLocked()
                    ? __('This version has already been sent for signature: only its status can change. Use "New version" to modify it.') : null)
                ->schema([
                    TextInput::make('name')->label(__('Name'))->required()->maxLength(255)->columnSpan(2)->disabled($locked),
                    Select::make('status')->label(__('Status'))->options(fn () => array_map('__', FormTemplate::STATUSES))->required()->default('borrador'),
                    TextInput::make('key')->label(__('Key'))->required()->alphaDash()->maxLength(80)->disabled($locked)
                        ->helperText(__('Same key for every version of the document.')),
                    TextInput::make('version')->label(__('Version'))->numeric()->minValue(1)->default(1)->required()->disabled($locked),
                    Select::make('signature_level')->label(__('Signature level'))->options(fn () => array_map('__', FormTemplate::LEVELS))->required()->default('simple')->disabled($locked)
                        ->helperText(__('Advanced: only with DocuSeal EU (production) and a template with identity verification.')),
                    Textarea::make('notes')->label(__('Notes'))->rows(2)->columnSpanFull(),
                ]),
            Section::make(__('Source'))->columns(2)->disabled($locked)->schema([
                Select::make('source')->label(__('Source'))->options(fn () => array_map('__', FormTemplate::SOURCES))->required()->default('docuseal')->live(),
                TextInput::make('docuseal_template_ids.sandbox')->label(__('DocuSeal template id (sandbox)'))->numeric()
                    ->visible(fn (Get $get): bool => $get('source') === 'docuseal'),
                TextInput::make('docuseal_template_ids.production')->label(__('DocuSeal template id (production)'))->numeric()
                    ->visible(fn (Get $get): bool => $get('source') === 'docuseal'),
                FileUpload::make('pdf_path')->label(fn (Get $get): string => $get('source') === 'docx' ? __('Word document') : __('PDF'))->columnSpanFull()
                    ->disk(fn () => config('firma.disk'))->directory('firma/plantillas')->visibility('private')
                    ->acceptedFileTypes(fn (Get $get): array => $get('source') === 'docx'
                        ? ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'] : ['application/pdf'])->maxSize(15 * 1024)
                    ->helperText(fn (Get $get): string => $get('source') === 'docx'
                        ? __('Your Word document with {{field_key}} where each value goes and the DocuSeal signature tags, e.g. {{Firma CLARTO;type=signature;role=CLARTO}}.')
                        : __('Signature fields as DocuSeal text tags in the PDF, e.g. {{Firma;role=Propietario;type=signature}}.'))
                    ->visible(fn (Get $get): bool => in_array($get('source'), ['pdf', 'docx'], true))->required(fn (Get $get): bool => in_array($get('source'), ['pdf', 'docx'], true)),
                Textarea::make('body')->label(__('Preview text'))->rows(8)->columnSpanFull()
                    ->helperText(__('Text with {{field_key}} where each value goes; {{#field_key}}…{{/field_key}} only when that field has a value. In a document generated in the panel, "# " starts a heading and the signature fields are DocuSeal tags, e.g. {{Firma CLARTO;type=signature;role=CLARTO}}.')),
            ]),
            // Not part of the signed content: can be added to a version already sent.
            Section::make(__('Courtesy translations'))->columns(2)->visible(fn (Get $get): bool => $get('source') === 'docx')
                ->description(__('Word documents with the same {{keys}}, without signature tags. Sent by e-mail with the contract to an owner who filled in the form in that language; only the Spanish document is signed.'))
                ->schema(collect(['en' => __('English'), 'tr' => __('Turkish')])->map(fn (string $label, string $locale) => FileUpload::make('translations.'.$locale)->label($label)
                    ->disk(fn () => config('firma.disk'))->directory('firma/plantillas/traducciones')->visibility('private')
                    ->acceptedFileTypes(['application/vnd.openxmlformats-officedocument.wordprocessingml.document'])->maxSize(15 * 1024))->values()->all()),
            Section::make(__('Signer roles'))->disabled($locked)->schema([
                Repeater::make('roles')->hiddenLabel()->columns(5)->defaultItems(1)->minItems(1)->schema([
                    TextInput::make('key')->label(__('Key'))->required()->alphaDash(),
                    TextInput::make('label')->label(__('Label'))->required(),
                    TextInput::make('docuseal_role')->label(__('Role in DocuSeal')),
                    Select::make('from')->label(__('Filled from'))->options(fn () => ['owner' => __('Owner'), 'owner_2' => __('Owner: second representative (joint directors)'), 'collaborator' => __('Collaborator'), 'staff' => __('User sending'), 'other' => __('Typed in')])->default('other'),
                    Toggle::make('optional')->label(__('Only if the document carries their signature'))->inline(false),
                ]),
            ]),
            Section::make(__('Fields'))->disabled($locked)->schema([
                Repeater::make('fields')->hiddenLabel()->columns(6)->defaultItems(0)->schema([
                    TextInput::make('key')->label(__('Key'))->required()->alphaDash(),
                    TextInput::make('label')->label(__('Label'))->required(),
                    TextInput::make('source')->label(__('Data'))->datalist(self::SOURCES)->helperText(__('Empty = typed in when sending')),
                    TextInput::make('docuseal_field')->label(__('Field in DocuSeal')),
                    TextInput::make('role')->label(__('Role')),
                    Toggle::make('required')->label(__('Required'))->inline(false),
                ]),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label(__('Name'))->searchable()->description(fn (FormTemplate $r): string => $r->key.($r->fictitious ? ' · '.__('fictitious') : '')),
            TextColumn::make('version')->label(__('Version'))->prefix('v')->sortable(),
            TextColumn::make('status')->label(__('Status'))->badge()->formatStateUsing(fn (string $state): string => __(FormTemplate::STATUSES[$state] ?? $state))
                ->color(fn (string $state): string => ['activo' => 'success', 'borrador' => 'gray', 'retirado' => 'danger'][$state] ?? 'gray'),
            TextColumn::make('signature_level')->label(__('Signature level'))->formatStateUsing(fn (string $state): string => __(FormTemplate::LEVELS[$state] ?? $state))->visible(self::staff(...)),
            TextColumn::make('source')->label(__('Source'))->formatStateUsing(fn (string $state): string => __(FormTemplate::SOURCES[$state] ?? $state))->visible(self::staff(...)),
            IconColumn::make('used_at')->label(__('Used'))->boolean()->getStateUsing(fn (FormTemplate $r): bool => $r->isLocked())->visible(self::staff(...)),
        ])->defaultSort('key')
            ->recordActions([
                ActionGroup::make([
                    ...array_map(fn (string $locale): Action => Action::make('word_'.$locale)->label('Word · '.__('plantillas.idiomas.'.$locale))->icon('heroicon-m-document-arrow-down')
                        ->visible(fn (FormTemplate $r): bool => TemplateEditor::path($r, $locale) !== null)
                        ->action(fn (FormTemplate $r): ?StreamedResponse => self::blank($r, $locale, 'docx')), ['es', 'en', 'tr']),
                    Action::make('pdf')->label('PDF')->icon('heroicon-m-document-text')->action(fn (FormTemplate $r): ?StreamedResponse => self::blank($r, 'es', 'pdf')),
                ])->label(__('plantillas.descargar'))->icon('heroicon-m-arrow-down-tray')->button()->color('gray')
                    ->visible(fn (FormTemplate $r): bool => TemplateEditor::path($r, 'es') !== null),
                EditAction::make(),
                Action::make('newVersion')->label(__('New version'))->icon('heroicon-m-document-duplicate')->requiresConfirmation()
                    ->visible(fn (FormTemplate $r): bool => $r->isLocked() && self::staff())
                    ->action(fn (FormTemplate $r) => redirect(self::getUrl('edit', ['record' => $r->newVersion()]))),
                Action::make('preview')->label(__('Preview'))->icon('heroicon-m-eye')->color('gray')
                    ->visible(fn (FormTemplate $r): bool => self::staff() || $r->source !== 'docx')
                    ->action(fn (FormTemplate $r) => response()->streamDownload(function () use ($r): void {
                        echo Signing::documentPdf($r, [], $r->name);
                    }, 'vista-previa-'.$r->key.'-v'.$r->version.'.pdf', ['Content-Type' => 'application/pdf'])),
                DeleteAction::make()->visible(fn (FormTemplate $r): bool => self::canDelete($r)),   // by itself Filament only asks the policy, and there is none
            ]);
    }

    /** The form with nobody's data, to be downloaded. */
    private static function blank(FormTemplate $template, string $locale, string $as): ?StreamedResponse
    {
        try {
            $docx = TemplateEditor::blank($template, $locale);
            $file = $as === 'pdf' ? DocxPdf::toPdf($docx) : $docx;
        } catch (SigningFailed $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            return null;
        }

        return response()->streamDownload(function () use ($file): void {
            echo $file;
        }, $template->key.'-v'.$template->version.($locale === 'es' ? '' : '-'.$locale).'.'.$as);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListFormTemplates::route('/'),
            'create' => Pages\CreateFormTemplate::route('/create'),
            'edit' => Pages\EditFormTemplate::route('/{record}/edit'),
        ];
    }
}
