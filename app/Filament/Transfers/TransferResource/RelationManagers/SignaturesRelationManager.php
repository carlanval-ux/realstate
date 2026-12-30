<?php

declare(strict_types=1);

namespace App\Filament\Transfers\TransferResource\RelationManagers;

use App\Filament\Documents\ContractEditor;
use App\Filament\Transfers\InTransferFile;
use App\Filament\Transfers\QuoteResource;
use App\Signing\FormTemplate;
use App\Transfers\Documents;
use App\Transfers\Models\Payer;
use App\Transfers\Models\Person;
use App\Transfers\Models\TransferSignature;
use App\Transfers\Signatures;
use App\Transfers\TransferAccess;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * What has been signed or sent to be signed, of its quotes and of its people. Those of a quote are sent from the quote; those
 * of a person are downloaded here, signed on paper and filed here.
 */
final class SignaturesRelationManager extends RelationManager
{
    use InTransferFile;

    protected static string $relationship = 'signatures';

    public function table(Table $table): Table
    {
        $download = fn (string $kind, string $icon): Action => Action::make($kind)->label(__('traspasos_firma.archivos.'.$kind))->icon($icon)->color('gray')
            ->visible(fn (TransferSignature $record): bool => $record->request->documents->contains('kind', $kind))
            ->action(fn (TransferSignature $record): StreamedResponse => self::orSay(fn (): StreamedResponse => Signatures::download($record, self::person(), $kind)));

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('id', Signatures::visible(self::person(), self::team())->select('id'))->with(['request.documents', 'quote', 'payer', 'person.party']))
            ->defaultSort('id', 'desc')->stackedOnMobile()
            ->description(__('traspasos_firma.ayudas.pestana'))
            ->columns([
                TextColumn::make('tipo')->label(__('traspasos_firma.campos.documento'))->formatStateUsing(fn (string $state): string => __('traspasos_documentos.tipos.'.$state))->weight('semibold')->wrap()
                    ->description(fn (TransferSignature $record): ?string => $record->quote?->referencia)
                    ->url(fn (TransferSignature $record): ?string => $record->quote === null ? null : QuoteResource::getUrl('edit', ['record' => $record->quote])),
                TextColumn::make('de')->label(__('traspasos_firma.campos.de'))->state(fn (TransferSignature $record): ?string => $record->payer !== null ? ($record->payer->cliente['nombre'] ?? null) : $record->person?->label())->placeholder('—')->wrap(),
                TextColumn::make('estado')->label(__('traspasos_firma.campos.estado'))->badge()->state(fn (TransferSignature $record): string => Signatures::state($record))
                    ->formatStateUsing(fn (string $state): string => __('traspasos_firma.estados.'.$state))
                    ->color(fn (string $state): string => ['enviado' => 'info', 'firmado' => 'success', 'rechazado' => 'danger', 'caducado' => 'warning'][$state] ?? 'gray'),
                TextColumn::make('created_at')->label(__('traspasos_firma.campos.enviado'))->dateTime('d/m/Y H:i', 'Europe/Madrid'),
                TextColumn::make('request.completed_at')->label(__('traspasos_firma.campos.firmado'))->dateTime('d/m/Y', 'Europe/Madrid')->placeholder('—'),
            ])
            ->headerActions([
                $this->paper('descargar', 'heroicon-m-arrow-down-tray')->modalDescription(__('traspasos_firma.ayudas.descargar'))
                    ->schema([$this->which()])
                    ->visible(fn (): bool => $this->options() !== [])
                    ->action(fn (array $data): StreamedResponse => $this->made($data)),
                $this->paper('texto', 'heroicon-m-document-magnifying-glass')->modalWidth('4xl')->modalSubmitActionLabel(__('plantillas.guardar'))
                    ->schema([
                        $this->which(signed: true)->live()->afterStateUpdated(fn (?string $state, Set $set) => $set('contrato', $this->texts($state))),
                        ContractEditor::make('contrato')->label(__('plantillas.documento'))->helperText(__('traspasos_firma.ayudas.texto'))->visible(fn (Get $get): bool => filled($get('de')))
                            ->contract(fn (Get $get): FormTemplate => $this->read($get('de'))[0], fn (Get $get): array => $this->read($get('de'))[1]),
                    ])
                    ->visible(fn (): bool => self::may(TransferAccess::SIGN) && $this->options(signed: true) !== [])
                    ->action(function (array $data): void {
                        [$person, $tipo] = $this->chosen($data);
                        self::orSay(fn () => Signatures::write($tipo, $person, self::person(), $data['contrato'] ?? null));
                        self::done('texto', 'traspasos_firma');
                    }),
                $this->paper('archivar', 'heroicon-m-arrow-up-tray')->modalDescription(__('traspasos_firma.ayudas.archivar'))
                    ->schema([$this->which(signed: true), ...self::scan()])
                    ->visible(fn (): bool => self::may(TransferAccess::SIGN) && $this->options(signed: true) !== [])
                    ->action(function (array $data): void {
                        [$person, $tipo] = $this->chosen($data);
                        self::orSay(fn (): TransferSignature => self::file($tipo, $person, $data));
                        self::done('papel', 'traspasos_firma');
                    }),
            ])
            ->recordActions([$download('firmado', 'heroicon-m-document-check'), $download('auditoria', 'heroicon-m-shield-check'), $download('papel', 'heroicon-m-document-text')])
            ->emptyStateIcon('heroicon-o-pencil-square')
            ->emptyStateHeading(__('traspasos_firma.vacio'))
            ->emptyStateDescription(__('traspasos_firma.vacio_ayuda'));
    }

    /**
     * What is asked for to file a paper signed by hand.
     *
     * @param  ?CarbonInterface  $since  when it was made
     * @return list<FileUpload|DatePicker>
     */
    public static function scan(?CarbonInterface $since = null): array
    {
        return [
            FileUpload::make('archivo')->label(__('traspasos_firma.campos.archivo'))->helperText(__('traspasos_firma.ayudas.archivo'))->required()
                ->disk(fn (): string => config('firma.disk'))->directory(Signatures::SCANS)->visibility('private')
                ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png'])->maxSize(20 * 1024)->storeFileNamesIn('nombre_original')->preventFilePathTampering(),
            DatePicker::make('firmado_el')->label(__('traspasos_firma.campos.firmado_el'))->required()->default(fn (): string => now('Europe/Madrid')->toDateString())->minDate($since?->timezone('Europe/Madrid')->toDateString())->maxDate(fn (): string => now('Europe/Madrid')->toDateString()),
        ];
    }

    /**
     * Files what scan() has asked for.
     *
     * @param  array<string, mixed>  $data
     */
    public static function file(string $tipo, Payer|Person $of, array $data): TransferSignature
    {
        return Signatures::paper($tipo, $of, self::person(), (string) $data['archivo'], $data['nombre_original'] ?? null, Carbon::parse($data['firmado_el'].' 12:00', 'Europe/Madrid'));
    }

    private function paper(string $name, string $icon): Action
    {
        return Action::make($name)->label(__('traspasos_firma.acciones.'.$name))->modalSubmitActionLabel(__('traspasos_firma.acciones.'.$name))->icon($icon)->color('gray');
    }

    private function which(bool $signed = false): Select
    {
        return Select::make('de')->label(__('traspasos_firma.campos.documento'))->required()->options(fn (): array => $this->options($signed));
    }

    /**
     * The papers there are for each one who takes part, by «person:paper».
     *
     * @return array<string, array<string, string>>
     */
    private function options(bool $signed = false): array
    {
        $options = [];
        foreach ($this->transfer()->people()->with('party')->get() as $person) {
            foreach (array_diff(Documents::personal($person), $signed ? Documents::UNSIGNED : []) as $tipo) {
                $options[$person->label()][$person->getKey().':'.$tipo] = __('traspasos_documentos.tipos.'.$tipo);
            }
        }

        return $options;
    }

    /**
     * Always through its transfer: a number of another one finds nobody.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: Person, 1: string}
     */
    private function chosen(array $data): array
    {
        [$id, $tipo] = [...explode(':', (string) $data['de'], 2), ''];

        return [$this->transfer()->people()->findOrFail((int) $id), $tipo];
    }

    /** @return array{0: FormTemplate, 1: array<string, ?string>} */
    private function read(?string $of): array
    {
        [$person, $tipo] = $this->chosen(['de' => $of]);

        return Documents::toRead($tipo, $person);
    }

    /** What was changed in the one just chosen, as the editor takes it. */
    private function texts(?string $of): ?string
    {
        if (blank($of)) {
            return null;
        }
        [$person, $tipo] = $this->chosen(['de' => $of]);

        return ContractEditor::fromOwn(Documents::own($tipo, $person));
    }

    /** @param  array<string, mixed>  $data */
    private function made(array $data): StreamedResponse
    {
        [$person, $tipo] = $this->chosen($data);
        $made = self::orSay(fn (): array => Documents::make($tipo, $person, self::person()));

        return response()->streamDownload(function () use ($made): void {
            echo $made['pdf'];
        }, $made['nombre'], ['Content-Type' => 'application/pdf']);
    }
}
