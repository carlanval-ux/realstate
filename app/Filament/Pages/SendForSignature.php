<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Collaborators\Collaborator;
use App\Filament\Collaborators\CollaboratorUi;
use App\Filament\Documents\ContractEditor;
use App\Filament\Resources\FormTemplateResource;
use App\Filament\Resources\SignatureRequestResource;
use App\Owners\OwnerDocuments;
use App\Signing\FormTemplate;
use App\Signing\SignatureRequest;
use App\Signing\Signing;
use App\Signing\SigningFailed;
use App\Signing\TemplateEditor;
use App\Transfers\Documents as TransferDocuments;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Liberu\RealEstate\Instructions\Models\Instruction;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * Prepare a document for signature from the owner, the property, the mandate or the collaborator (?propietario=,
 * ?inmueble=, ?encargo=, ?colaborador=): choose a «Formulario» (or attach a PDF), fields prefilled from that data,
 * missing fields shown,
 * preview, and only then send to one or several signers.
 */
final class SendForSignature extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-paper-airplane';

    protected static ?string $slug = 'enviar-a-firma';

    protected static bool $shouldRegisterNavigation = false;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** Hash of the document last previewed: sending requires a preview of exactly what is sent. */
    public ?string $previewedHash = null;

    /** The send this one corrects («Correct and send again»). */
    public ?int $replacesId = null;

    public static function canAccess(): bool
    {
        return FormTemplateResource::staff();
    }

    public function getTitle(): string
    {
        return __('Prepare document for signature');
    }

    public function mount(): void
    {
        $id = fn (string $key): ?int => is_numeric(request()->query($key)) ? (int) request()->query($key) : null;
        $this->form->fill([
            'mode' => 'plantilla', 'signature_level' => 'simple',
            'party_id' => $id('propietario'), 'property_id' => $id('inmueble'), 'instruction_id' => $id('encargo'), 'collaborator_id' => $id('colaborador'),
            'template_id' => $id('formulario'), 'values' => [], 'signers' => [],
        ]);
        $this->refill(true);
        if (($copy = $id('copia')) !== null) {
            $this->copyFrom($copy);
        }
    }

    /** «Correct and send again»: the same file links, form, typed data and signers of a previous send, to correct. */
    private function copyFrom(int $id): void
    {
        $old = SignatureRequest::query()->whereKey($id)->where(fn ($q) => $q->whereNull('team_id')->orWhere('team_id', CollaboratorUi::teamId()))->first();
        if ($old === null || str_starts_with((string) $old->template_key, TransferDocuments::PREFIX)) {   // those of «Traspasos» are sent again from their quote
            return;
        }
        $this->data = array_merge($this->data, [
            'party_id' => $old->party_id, 'property_id' => $old->property_id, 'instruction_id' => $old->instruction_id, 'collaborator_id' => $old->collaborator_id,
            'template_id' => FormTemplate::query()->where('key', $old->template_key)->where('status', 'activo')->value('id') ?? $old->form_template_id,
            'mode' => 'plantilla', 'values' => (array) $old->values,
        ]);
        $this->replacesId = $old->getKey();
        $this->refill(true);   // the version in force for the collaborator, and the data of the files as they are now
        $this->data['contrato'] = ContractEditor::fromOwn($old->template_snapshot['texto'] ?? null);
        $this->data['title'] = $old->title;
        $this->data['signers'] = $old->signers()->get()->mapWithKeys(fn ($s): array => [(string) Str::uuid() => [
            'role' => $s->role, 'name' => $s->name, 'email' => $s->email, 'phone' => $s->phone, 'require_phone_2fa' => (bool) $s->require_phone_2fa,
        ]])->all();
    }

    public function form(Schema $schema): Schema
    {
        $template = fn (Get $get): ?FormTemplate => filled($get('template_id')) ? FormTemplate::query()->find($get('template_id')) : null;

        return $schema->statePath('data')->components([
            Section::make(__('File'))->columns(4)
                ->description(__('Link the document to the owner, the property and the mandate it belongs to; their data fill the form.'))
                ->schema([
                    Select::make('party_id')->label(__('Owner'))->searchable()->live()
                        ->getSearchResultsUsing(fn (string $search): array => Party::query()->where('name', 'like', '%'.$search.'%')->orderBy('name')->limit(25)->pluck('name', 'id')->all())
                        ->getOptionLabelUsing(fn ($value): ?string => Party::query()->find($value)?->name)
                        ->afterStateUpdated(fn () => $this->refill()),
                    Select::make('property_id')->label(__('Property'))->searchable()->live()
                        ->getSearchResultsUsing(fn (string $search): array => Property::query()->where('address', 'like', '%'.$search.'%')->orWhere('id', (int) Str::afterLast($search, '-'))->limit(25)->get()
                            ->mapWithKeys(fn (Property $p): array => [$p->getKey() => $p->reference().' · '.Str::limit((string) $p->address, 50)])->all())
                        ->getOptionLabelUsing(fn ($value): ?string => ($p = Property::query()->find($value)) ? $p->reference().' · '.Str::limit((string) $p->address, 50) : null)
                        ->afterStateUpdated(fn () => $this->refill()),
                    Select::make('instruction_id')->label(__('Mandate'))->searchable()->live()
                        ->getSearchResultsUsing(fn (string $search): array => Instruction::query()->where('subject', 'like', '%'.$search.'%')->latest('id')->limit(25)->pluck('subject', 'id')->all())
                        ->getOptionLabelUsing(fn ($value): ?string => Instruction::query()->find($value)?->subject)
                        ->afterStateUpdated(fn () => $this->refill()),
                    Select::make('collaborator_id')->label(__('Collaborator'))->searchable()->live()
                        ->getSearchResultsUsing(fn (string $search): array => self::collaborators()->where(fn ($q) => $q->where('name', 'like', '%'.$search.'%')->orWhere('legal_name', 'like', '%'.$search.'%'))->orderBy('name')->limit(25)->pluck('name', 'id')->all())
                        ->getOptionLabelUsing(fn ($value): ?string => self::collaborators()->find($value)?->name)
                        ->afterStateUpdated(fn () => $this->refill()),
                ]),
            Section::make(__('Document'))->columns(2)
                ->description(fn (): string => config('firma.driver') === 'docuseal'
                    ? __('Real sends are ON (DocuSeal :env).', ['env' => config('firma.docuseal.environment')])
                    : __('Real sends are OFF: the send is simulated and nothing leaves the server until DocuSeal is configured.'))
                ->schema([
                    Radio::make('mode')->label(__('Source'))->inline()->live()->options(fn (): array => ['plantilla' => __('Form'), 'pdf' => __('Attach a PDF')]),
                    TextInput::make('title')->label(__('Title'))->required()->maxLength(200),
                    Select::make('template_id')->label(__('Form'))->live()->required(fn (Get $get): bool => $get('mode') === 'plantilla')
                        ->options(fn (): array => FormTemplate::query()->where('status', 'activo')->where('fictitious', false)
                            // Those of «Traspasos» are filled in from their quote: typed by hand they would skip its price and its approval.
                            ->where('key', 'not like', TransferDocuments::PREFIX.'%')->orderBy('name')->get()
                            ->mapWithKeys(fn (FormTemplate $t): array => [$t->getKey() => $t->name.' · v'.$t->version.' · '.__(FormTemplate::LEVELS[$t->signature_level])])->all())
                        ->visible(fn (Get $get): bool => $get('mode') === 'plantilla')
                        ->afterStateUpdated(fn () => $this->refill(true)),
                    FileUpload::make('attachment')->label(__('PDF'))->disk(fn () => config('firma.disk'))->directory('firma/adjuntos')->visibility('private')
                        ->acceptedFileTypes(['application/pdf'])->maxSize(15 * 1024)
                        ->helperText(__('Signature fields as DocuSeal text tags in the PDF, e.g. {{Firma;role=Propietario;type=signature}}.'))
                        ->visible(fn (Get $get): bool => $get('mode') === 'pdf')->required(fn (Get $get): bool => $get('mode') === 'pdf'),
                    DatePicker::make('expires_at')->label(__('Expires'))->native()->minDate(now()->addDay()->toDateString())
                        ->helperText(__('Optional: nobody can sign after this day. It can be changed from the request.')),
                    Select::make('signature_level')->label(__('Signature level'))->options(fn () => array_map('__', FormTemplate::LEVELS))
                        ->visible(fn (Get $get): bool => $get('mode') === 'pdf'),
                ]),
            Section::make(__('Data of the document'))->columns(2)
                ->visible(fn (Get $get): bool => $get('mode') === 'plantilla' && $template($get) !== null)
                ->schema(fn (Get $get): array => [
                    Text::make(fn (Get $get): string => $template($get) ? self::missingText($template($get), (array) $get('values')) : '')
                        ->color(fn (Get $get): string => $template($get) && Signing::missing($template($get), (array) $get('values')) !== [] ? 'danger' : 'success')
                        ->columnSpanFull(),
                    ...array_map(fn (array $f) => TextInput::make('values.'.$f['key'])->label($f['label'] ?? $f['key'])
                        ->live(onBlur: true)->markAsRequired((bool) ($f['required'] ?? false))->readOnly(Signing::fromFile($f))
                        ->helperText(filled($f['source'] ?? null) ? __('From: :source', ['source' => $f['source']]) : __('Typed in')),
                        (array) $template($get)?->fields),
                ]),
            Section::make(__('plantillas.documento'))->description(__('plantillas.ayuda_contrato'))
                ->visible(fn (Get $get): bool => $get('mode') === 'plantilla' && $template($get)?->source === 'docx')
                ->schema([ContractEditor::make('contrato')->hiddenLabel()->label(__('plantillas.documento'))->contract($template, fn (Get $get): array => (array) $get('values'))]),
            Section::make(__('Signers'))
                ->description(__('The provider sends each signer the link by e-mail; the SMS with the link or a reminder is sent from the request. A code by SMS is sent by DocuSeal itself and does not change the signature level.'))
                ->schema([
                    Repeater::make('signers')->hiddenLabel()->columns(5)->addActionLabel(__('Add signer'))->schema([
                        TextInput::make('role')->label(__('Role'))->datalist(fn (Get $get): array => collect((array) FormTemplate::query()->find($get('../../template_id'))?->roles)->pluck('key')->all()),
                        TextInput::make('name')->label(__('Name')),   // checked on send (Signing::signers), so the preview is never blocked by them
                        TextInput::make('email')->label(__('E-mail'))->email(),
                        TextInput::make('phone')->label(__('Mobile'))->tel(),
                        Toggle::make('require_phone_2fa')->label(__('Code by SMS'))->inline(false),
                    ]),
                ]),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])->id('form')->footer([Actions::make([
                Action::make('preview')->label(__('Preview'))->icon('heroicon-m-eye')->color('gray')->action(fn () => $this->preview()),
                Action::make('send')->label(__('Send for signature'))->icon('heroicon-m-paper-airplane')
                    ->disabled(fn (): bool => $this->previewedHash === null)
                    ->requiresConfirmation()->modalDescription(__('The document you previewed is sent to the signers. This cannot be undone.'))
                    ->action(fn () => $this->send()),
            ])]),
        ]);
    }

    public function preview(): mixed
    {
        $input = $this->input();
        $template = filled($input['template_id']) ? FormTemplate::query()->find($input['template_id']) : null;
        try {
            $pdf = Signing::documentPdf($template, $input['values'], $input['title'], $input['attachment'], self::own($input));
        } catch (SigningFailed $e) {
            Notification::make()->title($e->getMessage())->danger()->persistent()->send();

            return null;
        }
        $this->previewedHash = $this->hash($input);

        return response()->streamDownload(function () use ($pdf): void {
            echo $pdf;
        }, 'vista-previa.pdf', ['Content-Type' => 'application/pdf']);
    }

    public function send(): void
    {
        $input = $this->input();
        if ($this->previewedHash !== $this->hash($input)) {
            $this->previewedHash = null;
            Notification::make()->title(__('The document changed since the preview: preview it again before sending.'))->warning()->send();

            return;
        }

        try {
            $request = Signing::make()->send([...$input, 'texto' => self::own($input)], auth()->id());
        } catch (SigningFailed $e) {
            Notification::make()->title(__('Not sent'))->body($e->getMessage())->danger()->persistent()->send();

            return;
        }

        // Only the Spanish document is signed; an owner who reads English or Turkish also gets the courtesy translation.
        $translation = OwnerDocuments::courtesyAfterSend($request, auth()->id());
        Notification::make()->title($request->driver === 'simulado' ? __('Send simulated (real sends are OFF)') : __('Sent for signature'))->body($translation)->success()->send();
        $this->redirect(SignatureRequestResource::getUrl('view', ['record' => $request]));
    }

    /** Prefills the values and default signers from the linked owner/property/mandate. */
    private function refill(bool $templateChanged = false): void
    {
        $id = fn (string $k): ?int => filled($this->data[$k] ?? null) ? (int) $this->data[$k] : null;
        $ctx = Signing::context(
            $id('party_id') ? Party::query()->find($id('party_id')) : null,
            $id('property_id') ? Property::query()->find($id('property_id')) : null,
            $id('instruction_id') ? Instruction::query()->find($id('instruction_id')) : null,
            $id('collaborator_id') ? self::collaborators()->find($id('collaborator_id')) : null,
        );
        foreach (['party_id' => 'party', 'property_id' => 'property', 'instruction_id' => 'instruction', 'collaborator_id' => 'collaborator'] as $field => $model) {
            $this->data[$field] ??= $ctx['_models'][$model]?->getKey();
        }

        $template = $id('template_id') ? FormTemplate::query()->find($id('template_id')) : null;
        // A collaborator gets the agreement version of its type (persona física / jurídica), chosen from its file.
        $kind = $ctx['_models']['collaborator']?->kind;
        if ($kind !== null && ($template === null || ($template->collaboratorKind() ?? $kind) !== $kind) && ($match = FormTemplate::forCollaborator($kind)) !== null) {
            [$template, $templateChanged] = [$match, true];
            $this->data['template_id'] = $match->getKey();
            $this->data['mode'] = 'plantilla';
        }
        if ($template !== null) {
            $prefilled = Signing::prefill($template, $ctx)['values'];
            $typed = array_filter((array) ($this->data['values'] ?? []), 'filled');
            $values = [];
            foreach ($prefilled as $key => $value) {   // data from the file wins; what staff typed stays where there is none
                $values[$key] = $value ?? ($typed[$key] ?? null);
            }
            $this->data['values'] = $values;
            if ($templateChanged || blank($this->data['title'] ?? null)) {
                $this->data['title'] = $template->name;
            }
        }
        if ($templateChanged) {
            $this->data['contrato'] = null;
        }
        if ($templateChanged || empty($this->data['signers'])) {
            $this->data['signers'] = collect(Signing::defaultSigners($template, $ctx, auth()->user()))
                ->mapWithKeys(fn (array $s): array => [(string) Str::uuid() => $s])->all();
        }
        $this->previewedHash = null;
    }

    /** @return array<string, mixed> */
    private function input(): array
    {
        $s = $this->form->getState();
        $pdf = ($s['mode'] ?? 'plantilla') === 'pdf';

        return [
            'template_id' => $pdf ? null : ($s['template_id'] ?? null),
            'attachment' => $pdf ? (is_array($s['attachment'] ?? null) ? (array_values($s['attachment'])[0] ?? null) : ($s['attachment'] ?? null)) : null,
            'signature_level' => $pdf ? ($s['signature_level'] ?? 'simple') : null,
            'title' => (string) ($s['title'] ?? ''),
            'party_id' => $s['party_id'] ?? null, 'property_id' => $s['property_id'] ?? null, 'instruction_id' => $s['instruction_id'] ?? null,
            'collaborator_id' => $s['collaborator_id'] ?? null,
            'expires_at' => $s['expires_at'] ?? null,
            'replaces_id' => $this->replacesId,
            'values' => $pdf ? [] : (array) ($s['values'] ?? []),
            'contrato' => $pdf ? null : ($s['contrato'] ?? null),
            'signers' => array_values((array) ($s['signers'] ?? [])),
        ];
    }

    /**
     * What is missing, said where to complete it: the collaborator's file, CLARTO's fixed data, or here.
     *
     * @param  array<string, mixed>  $values
     */
    private static function missingText(FormTemplate $template, array $values): string
    {
        $missing = collect((array) $template->fields)->filter(fn (array $f): bool => ($f['required'] ?? false) && blank($values[$f['key']] ?? null))
            ->groupBy(fn (array $f): string => explode('.', (string) ($f['source'] ?? ''))[0])
            ->map(fn ($fields): string => $fields->pluck('label')->unique()->implode(' · '));
        if ($missing->isEmpty()) {
            return __('All required data is filled in.');
        }

        return $missing->map(fn (string $labels, string $where): string => match ($where) {
            'colaborador' => __('Missing in the collaborator\'s file (complete it there): :fields', ['fields' => $labels]),
            'clarto' => __('Pending in CLARTO\'s fixed data (config/clarto.php): :fields', ['fields' => $labels]),
            default => __('Missing: :fields', ['fields' => $labels]),
        })->implode(' — ');
    }

    /** Collaborators of the current team (never another team's). */
    private static function collaborators(): Builder
    {
        return Collaborator::query()->where('team_id', CollaboratorUi::teamId());
    }

    /**
     * What was changed in the text of this one.
     *
     * @param  array<string, mixed>  $input
     * @return ?array<string, mixed>
     *
     * @throws SigningFailed
     */
    private static function own(array $input): ?array
    {
        $template = filled($input['template_id']) ? FormTemplate::query()->find($input['template_id']) : null;

        return $template?->source === 'docx' ? TemplateEditor::own($template, $input['contrato'], auth()->id()) : null;
    }

    /** Identity of the document content (not of the signers). @param array<string, mixed> $input */
    private function hash(array $input): string
    {
        return hash('sha256', (string) json_encode([$input['template_id'], $input['attachment'], $input['values'], $input['title'], $input['contrato']]));
    }
}
