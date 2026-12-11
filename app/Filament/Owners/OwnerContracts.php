<?php

declare(strict_types=1);

namespace App\Filament\Owners;

use App\Filament\Resources\FormTemplateResource;
use App\Filament\Resources\SignatureRequestResource;
use App\Owners\RgpdConsentDocument;
use App\Signing\SignatureRequest;
use App\Signing\Signing;
use App\Signing\SigningFailed;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Liberu\RealEstate\Parties\Models\Party;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * «Contratos» of the owner file: every document sent to the owner for signature (contracts, annexes, RGPD consent)
 * with its state; open it, download its PDF to sign on paper (even when it was sent online) and upload the
 * paper-signed scan, which marks it signed on paper. Only the user's current team.
 */
final class OwnerContracts extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    #[Locked]
    public int $partyId;

    public function mount(int $partyId): void
    {
        abort_unless(FormTemplateResource::staff(), 403);
        $this->partyId = $partyId;
        $this->party();   // 404 for another team's owner
    }

    public function party(): Party
    {
        return Party::query()->forTeam((int) auth()->user()?->current_team_id)->findOrFail($this->partyId);
    }

    public function table(Table $table): Table
    {
        $party = $this->party();

        return $table
            ->query(SignatureRequest::query()->with('documents')->where('team_id', $party->team_id)->where('party_id', $party->getKey()))
            ->defaultSort('id', 'desc')
            ->paginated([10, 25, 50])
            ->emptyStateHeading(__('No documents sent for signature yet.'))
            ->emptyStateIcon('heroicon-o-pencil-square')
            ->columns([
                TextColumn::make('title')->label(__('Document'))->wrap()
                    ->url(fn (SignatureRequest $r): string => SignatureRequestResource::getUrl('view', ['record' => $r]))
                    ->description(fn (SignatureRequest $r): ?string => $r->driver === 'simulado' ? __('simulation') : null),
                TextColumn::make('status')->label(__('Status'))->badge()
                    ->formatStateUsing(fn (SignatureRequest $r): string => self::paper($r) ? __('propietarios.contratos.firmado_papel') : $r->statusLabel())
                    ->color(fn (SignatureRequest $r): string => SignatureRequest::STATUSES[$r->status][1] ?? 'gray'),
                TextColumn::make('sent_at')->label(__('Sent'))->dateTime('d/m/Y H:i', 'Europe/Madrid')->placeholder('—'),
                TextColumn::make('completed_at')->label(__('Signed'))->dateTime('d/m/Y H:i', 'Europe/Madrid')->placeholder('—'),
            ])
            ->recordActions([
                Action::make('open')->label(__('propietarios.contratos.ver'))->icon('heroicon-m-eye')->color('gray')
                    ->url(fn (SignatureRequest $r): string => SignatureRequestResource::getUrl('view', ['record' => $r])),
                Action::make('paper_pdf')->label(__('propietarios.contratos.pdf_papel'))->icon('heroicon-m-printer')->color('gray')
                    ->visible(fn (SignatureRequest $r): bool => filled($r->document_path))
                    ->action(fn (SignatureRequest $r) => Storage::disk(config('firma.disk'))->download($r->document_path, 'para-firmar-'.$r->getKey().'.pdf')),
                Action::make('paper_upload')->label(__('propietarios.contratos.subir'))->icon('heroicon-m-arrow-up-tray')
                    ->visible(fn (SignatureRequest $r): bool => ! in_array($r->status, ['completada', 'anulada'], true))
                    ->modalHeading(__('propietarios.contratos.subir'))->modalDescription(__('propietarios.contratos.subir_ayuda'))
                    ->schema(fn (SignatureRequest $r): array => [
                        FileUpload::make('file')->label(__('propietarios.rgpd.archivo'))->required()
                            ->disk(fn () => config('firma.disk'))->directory('firma/firmados/papel')->visibility('private')
                            ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png'])->maxSize(20 * 1024)->storeFileNamesIn('original_name'),
                        DatePicker::make('signed_at')->label(__('propietarios.rgpd.fecha_firma'))->required()->default(now())->maxDate(now()),
                        ToggleButtons::make('marketing')->label(__('propietarios.rgpd.comerciales'))->inline()
                            ->options(['Sí' => __('propietarios.yes'), 'No' => __('propietarios.no')])
                            ->visible(self::isRgpd($r))->required(self::isRgpd($r)),
                    ])
                    ->action(function (array $data, SignatureRequest $r, Action $action): void {
                        try {
                            Signing::make()->signedOnPaper($r, (string) $data['file'], $data['original_name'] ?? null, Carbon::parse($data['signed_at'].' 12:00', 'Europe/Madrid'),
                                filled($data['marketing'] ?? null) ? [RgpdConsentDocument::MARKETING_FIELD => $data['marketing']] : []);
                        } catch (SigningFailed $e) {
                            Notification::make()->danger()->title($e->getMessage())->send();
                            $action->halt();

                            return;
                        }
                        Notification::make()->success()->title(__('propietarios.contratos.subido'))->send();
                    }),
            ]);
    }

    public function render(): View
    {
        return view('filament.owners.owner-contracts');
    }

    private static function paper(SignatureRequest $r): bool
    {
        return $r->status === 'completada' && $r->documents->contains('kind', 'papel');
    }

    private static function isRgpd(SignatureRequest $r): bool
    {
        return str_starts_with((string) $r->template_key, RgpdConsentDocument::TEMPLATE_KEY);
    }
}
