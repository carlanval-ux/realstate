<?php

declare(strict_types=1);

namespace App\Transfers;

use App\Filament\Communications\CommunicationsUi;
use App\Models\User;
use App\Signing\SignatureDocument;
use App\Signing\SignatureRequest;
use App\Signing\Signing;
use App\Signing\SigningFailed;
use App\Signing\TemplateEditor;
use App\Transfers\Models\Payer;
use App\Transfers\Models\Person;
use App\Transfers\Models\Quote;
use App\Transfers\Models\Transfer;
use App\Transfers\Models\TransferSignature;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The papers of «Traspasos» that are signed: those of a payer, electronically or on paper; those of a person of a transfer
 * (Documents::PERSONAL), only on paper. The signing itself is of App\Signing\Signing; here is who may do it, on what and
 * once only. What follows from a signature is in SignatureFollowUp.
 *
 * Sending and filing need SIGN. How each one stands and its files, only that they may see the quote or the transfer: the
 * screens of «Firmas» are of the administrators and do not look at the company.
 */
final class Signatures
{
    /** SignatureRequest::STATUSES => how it is told here. */
    public const STATES = ['borrador' => 'pendiente', 'error' => 'pendiente', 'enviada' => 'enviado', 'en_curso' => 'enviado', 'completada' => 'firmado', 'rechazada' => 'rechazado', 'caducada' => 'caducado', 'anulada' => 'anulado'];

    /** The files of a request (SignatureDocument::$kind). */
    public const FILES = ['firmado', 'auditoria', 'papel'];

    /** Where a form leaves the scan of a signed paper, on the disk of the signatures. */
    public const SCANS = 'firma/firmados/papel';

    /** With one of these there is nothing to send again. */
    private const STANDING = ['enviada', 'en_curso', 'completada'];

    /**
     * Sends a paper of a payer to be signed by them (or who represents them) and by the company. It takes a while (the
     * PDF, the provider), so nothing is locked in the database meanwhile: two clicks are told apart by whose turn it is.
     *
     * @throws TransferException
     */
    public static function send(string $tipo, Payer $payer, User $by): TransferSignature
    {
        $quote = self::allowed($payer, $by);
        assert($quote instanceof Quote);
        if ($quote->expired()) {
            throw new TransferException('caducado');
        }
        $client = $payer->cliente ?? [];
        if (blank($client['email'] ?? null) || blank($client['telefono'] ?? null)) {
            throw new TransferException('traspasos_firma.motivos.sin_correo_o_movil');
        }

        $signature = self::once($tipo, $payer, function () use ($tipo, $payer, $by, $quote, $client): TransferSignature {
            if (self::standing($tipo, $payer) !== null) {
                throw new TransferException('traspasos_firma.motivos.ya_enviado');
            }
            $paper = Documents::forSigning($tipo, $payer);
            $request = Signing::make()->send([
                'template_id' => $paper['template']->getKey(), 'title' => self::title($tipo, $quote), 'team_id' => (int) $quote->team_id, 'values' => $paper['values'], 'texto' => $paper['texto'],
                'expires_at' => $quote->estado === 'emitido' ? $quote->valido_hasta?->toDateString() : null,
                'signers' => [
                    ['role' => 'cliente', 'name' => $paper['values']['cliente_firmante'], 'email' => $client['email'], 'phone' => $client['telefono'], 'require_phone_2fa' => true],
                    ['role' => 'clarto', 'name' => config('clarto.empresa.representante'), 'email' => config('clarto.empresa.correo')],
                ],
            ], $by->getKey());

            return self::link($request, $tipo, $payer, $by);
        });
        self::note($signature, 'firma_enviada', $by);
        // Replaced or rejected while it was being sent.
        if (in_array($quote->refresh()->estado, ['sustituido', 'rechazado'], true)) {
            self::withdraw($quote);
        }

        return $signature;
    }

    /**
     * Files the scan of a paper signed by hand: on the request that was open, whose link stops working, or on one of its own.
     *
     * @param  string  $path  where the form has just left it, in SCANS
     *
     * @throws TransferException
     */
    public static function paper(string $tipo, Payer|Person $of, User $by, string $path, ?string $name, Carbon $signedAt): TransferSignature
    {
        // Not one that the form has left: refused before anything is deleted.
        if (! str_starts_with($path, self::SCANS.'/') || str_contains($path, '..') || self::filed($path)) {
            throw new TransferException('datos_no_validos');
        }
        try {
            $owner = self::allowed($of, $by);
            if ($signedAt->copy()->timezone('Europe/Madrid')->toDateString() > now('Europe/Madrid')->toDateString()) {
                throw new TransferException('traspasos_firma.motivos.fecha_futura');
            }
            // The exclusivity counts from that day, and what is filed is not changed.
            if ($owner instanceof Quote && $signedAt->copy()->timezone('Europe/Madrid')->toDateString() < $owner->emitido_at?->timezone('Europe/Madrid')->toDateString()) {
                throw new TransferException('traspasos_firma.motivos.fecha_anterior');
            }

            return self::once($tipo, $of, function () use ($tipo, $of, $by, $owner, $path, $name, $signedAt): TransferSignature {
                $signature = self::standing($tipo, $of);
                if ($signature?->request->status === 'completada') {
                    throw new TransferException('traspasos_firma.motivos.ya_firmado');
                }
                $new = $signature === null;
                $signature ??= self::open($tipo, $of, $owner, $by);
                try {
                    Signing::make()->signedOnPaper($signature->request, $path, $name, $signedAt);
                } catch (Throwable $e) {
                    // Left open it would look sent, and whoever it is of could not be taken out of the transfer.
                    if ($new && ! self::filed($path)) {
                        $signature->request->signers()->delete();
                        $signature->request->delete();
                    }

                    throw $e;
                }

                return $signature->refresh();
            });
        } catch (Throwable $e) {
            if (! self::filed($path)) {
                Storage::disk(config('firma.disk'))->delete($path);
            }

            throw $e;
        }
    }

    /**
     * Changes the text of one paper of theirs, that is still to be signed. The template stays as it is.
     *
     * @param  ?string  $state  what the editor sends (App\Filament\Documents\ContractEditor); nothing puts back that of the template
     *
     * @throws TransferException
     */
    public static function write(string $tipo, Payer|Person $of, User $by, ?string $state): void
    {
        $owner = self::allowed($of, $by);
        self::once($tipo, $of, function () use ($tipo, $of, $by, $owner, $state): void {
            if (self::standing($tipo, $of) !== null) {
                throw new TransferException('traspasos_firma.motivos.ya_enviado');
            }
            $own = TemplateEditor::own(Documents::toRead($tipo, $of)[0], $state, (int) $by->getKey());
            if ($own === null && Documents::own($tipo, $of) === null) {
                throw new TransferException('traspasos_firma.motivos.no_hecho', ['motivo' => __('plantillas.sin_cambios')]);
            }
            DB::transaction(function () use ($tipo, $of, $by, $owner, $own): void {
                $owner = $owner->newQuery()->lockForUpdate()->findOrFail($owner->getKey());
                $of->update(['textos' => array_filter([...($of->textos ?? []), $tipo => $own]) ?: null]);
                $owner->log($own === null ? 'texto_restaurado' : 'texto_cambiado', $by, ['nota' => implode(' · ', array_filter([trans('traspasos_documentos.tipos.'.$tipo, [], 'es'), $of instanceof Payer ? ($of->cliente['nombre'] ?? null) : $of->name()]))]);
                $owner->save();
            });
        });
    }

    /** Its link stops working and nobody else can sign it. SignatureFollowUp writes it down. */
    public static function cancel(TransferSignature $signature, User $by): void
    {
        self::ensure($signature, $by, TransferAccess::SIGN);
        try {
            Signing::make()->cancel($signature->request()->firstOrFail());
        } catch (SigningFailed $e) {
            throw new TransferException('traspasos_firma.motivos.no_hecho', ['motivo' => $e->getMessage()]);
        }
    }

    /**
     * A quote that no longer counts is not to be signed: what was sent of it stops working. The provider may fail, and that
     * does not undo what was done to the quote: its page goes on offering to cancel it.
     */
    public static function withdraw(Quote $quote): void
    {
        foreach (self::ofQuote($quote)->filter(fn (TransferSignature $signature): bool => self::state($signature) === 'enviado') as $signature) {
            rescue(fn (): SignatureRequest => Signing::make()->cancel($signature->request), report: true);
        }
    }

    /**
     * Sends the client their link, when somebody asks for it. It tells how it went by itself.
     *
     * @param  string  $channel  «whatsapp» or «email»
     * @return bool whether it has gone out
     */
    public static function deliver(TransferSignature $signature, User $by, string $channel): bool
    {
        self::ensure($signature, $by, TransferAccess::SIGN);
        $request = $signature->request()->firstOrFail();
        $signer = $request->signers()->where('role', 'cliente')->first();
        if ($request->isFinal() || $signer === null || $signer->status === 'firmado' || blank($signer->sign_url)) {
            throw new TransferException('traspasos_firma.motivos.sin_enlace');
        }
        if ($signature->payer?->party === null) {
            throw new TransferException('traspasos_firma.motivos.sin_contacto');
        }
        // The client reads it, so in Spanish as the paper, and it says no more than what the paper is.
        $texts = ['nombre' => $signer->name, 'documento' => trans('traspasos_documentos.tipos.'.$signature->tipo, [], 'es'), 'enlace' => $signer->sign_url];

        return CommunicationsUi::deliver($signature->payer->party, [
            'to' => $channel === 'email' ? $signer->email : $signer->phone, 'key' => (string) Str::uuid(),
            'subject' => trans('traspasos_firma.mensaje.asunto', $texts, 'es'), 'body' => trans('traspasos_firma.mensaje.texto', $texts, 'es'),
        ], $channel);
    }

    /** The signed document, its evidence or its scan, for whoever may see what it is of. */
    public static function download(TransferSignature $signature, User $by, string $kind): StreamedResponse
    {
        self::ensure($signature, $by, TransferAccess::CALCULATE);
        $file = in_array($kind, self::FILES, true) ? $signature->request->documents()->where('kind', $kind)->latest('id')->first() : null;
        if ($file === null) {
            throw new TransferException('traspasos_firma.motivos.sin_archivo');
        }

        return Storage::disk(config('firma.disk'))->download($file->path, implode('-', [$kind, ($signature->quote ?? $signature->transfer)?->referencia, $signature->tipo]).'.'.pathinfo($file->path, PATHINFO_EXTENSION));
    }

    public static function state(TransferSignature $signature): string
    {
        return self::STATES[$signature->request->status] ?? 'pendiente';
    }

    /**
     * The signatures that person may know of: those of the quotes they see and, of a person, those of the transfers they see.
     *
     * @return Builder<TransferSignature>
     */
    public static function visible(?object $user, int|string|null $teamId): Builder
    {
        $allowed = TransferAccess::allows($user, $teamId, TransferAccess::CALCULATE);

        return TransferSignature::query()->when(! $allowed, fn (Builder $query) => $query->whereKey(0))->where(fn (Builder $query) => $query
            ->whereIn('quote_id', TransferAccess::limit(Quote::query(), $user, $teamId)->select('id'))
            ->orWhere(fn (Builder $query) => $query->whereNull('quote_id')->whereIn('transfer_id', TransferAccess::limit(Transfer::query(), $user, $teamId)->select('id'))));
    }

    /** @return Collection<string, TransferSignature> the last one of each paper of a quote, by «payer:paper» */
    public static function ofQuote(Quote $quote): Collection
    {
        return TransferSignature::query()->where('quote_id', $quote->getKey())->with('request.documents')->orderBy('id')->get()
            ->keyBy(fn (TransferSignature $signature): string => $signature->payer_id.':'.$signature->tipo);
    }

    /** When everybody had signed the last of the papers that payer has to sign; null while one is missing. */
    public static function signedAt(Quote $quote, Payer $payer): ?Carbon
    {
        $papers = Documents::signable($quote, $payer);
        $signed = TransferSignature::query()->where('quote_id', $quote->getKey())->where('payer_id', $payer->getKey())
            ->whereHas('request', fn (Builder $query) => $query->where('status', 'completada')->whereNotNull('completed_at'))->with('request')->get()
            ->groupBy('tipo')->map(fn (Collection $same): Carbon => $same->min('request.completed_at'));

        return $papers === [] || $signed->only($papers)->count() < count($papers) ? null : $signed->only($papers)->max();
    }

    /**
     * A line in the history of what it is of, once for each request: a notice may come twice.
     *
     * @return bool whether it is new
     */
    public static function note(TransferSignature $signature, string $what, ?User $by, ?string $why = null): bool
    {
        return DB::transaction(function () use ($signature, $what, $by, $why): bool {
            $of = $signature->quote_id !== null ? Quote::query()->lockForUpdate()->find($signature->quote_id) : Transfer::query()->lockForUpdate()->find($signature->transfer_id);
            if ($of === null || array_any($of->historial ?? [], fn (array $line): bool => $line['que'] === $what && ($line['datos']['solicitud'] ?? null) === $signature->signature_request_id)) {
                return false;
            }
            $whose = $signature->payer !== null ? ($signature->payer->cliente['nombre'] ?? null) : $signature->person?->name();
            $of->log($what, $by, array_filter(['solicitud' => $signature->signature_request_id, 'motivo' => $why,
                'nota' => implode(' · ', array_filter([trans('traspasos_documentos.tipos.'.$signature->tipo, [], 'es'), $whose]))]));
            $of->save();

            return true;
        });
    }

    /** What it is of, as it is now, if that person may have it signed. */
    private static function allowed(Payer|Person $of, User $by): Quote|Transfer
    {
        $owner = $of instanceof Payer ? Quote::query()->find($of->quote_id) : Transfer::query()->find($of->transfer_id);
        if ($owner === null || ! TransferAccess::allows($by, $owner->team_id, TransferAccess::SIGN)
            || TransferAccess::limit($owner->newQuery(), $by, $owner->team_id)->whereKey($owner->getKey())->doesntExist()) {
            throw new TransferException('sin_permiso');
        }
        $of->refresh()->setRelation($of instanceof Payer ? 'quote' : 'transfer', $owner);

        return $owner;
    }

    private static function ensure(TransferSignature $signature, User $by, string $permission): void
    {
        $team = $signature->request->team_id;
        if (! TransferAccess::allows($by, $team, $permission) || self::visible($by, $team)->whereKey($signature->getKey())->doesntExist()) {
            throw new TransferException('sin_permiso');
        }
    }

    /**
     * One at a time for each paper of each one. Whoever comes meanwhile does not wait: they are told.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private static function once(string $tipo, Payer|Person $of, Closure $work): mixed
    {
        $turn = Cache::lock('firma-traspaso:'.$of->getTable().':'.$of->getKey().':'.$tipo, 300);
        if (! $turn->get()) {
            throw new TransferException('traspasos_firma.motivos.en_curso');
        }
        try {
            return $work();
        } catch (SigningFailed $e) {
            throw new TransferException('traspasos_firma.motivos.no_hecho', ['motivo' => $e->getMessage()]);
        } finally {
            $turn->release();
        }
    }

    /** The one that is still open or already signed, if there is. */
    private static function standing(string $tipo, Payer|Person $of): ?TransferSignature
    {
        return TransferSignature::query()->where($of->getForeignKey(), $of->getKey())->where('tipo', $tipo)
            ->whereHas('request', fn (Builder $query) => $query->whereIn('status', self::STANDING))->with('request')->latest('id')->first();
    }

    /** A request to file a paper on: it never goes to the provider. */
    private static function open(string $tipo, Payer|Person $of, Quote|Transfer $owner, User $by): TransferSignature
    {
        $paper = Documents::forSigning($tipo, $of);
        $template = $paper['template'];

        return DB::transaction(function () use ($tipo, $of, $owner, $by, $paper, $template): TransferSignature {
            if ($of instanceof Person) {
                // App\Transfers\People::remove looks for signatures under this same lock: nobody takes them out meanwhile.
                assert($owner instanceof Transfer);
                Transfers::lock($owner, $by);
                if (Person::query()->whereKey($of->getKey())->where('transfer_id', $owner->getKey())->lockForUpdate()->first() === null) {
                    throw new TransferException('traspasos_firma.motivos.no_corresponde');
                }
            }
            $request = SignatureRequest::query()->create([
                'team_id' => $owner->team_id, 'form_template_id' => $template->getKey(), 'template_key' => $template->key, 'template_version' => $template->version,
                'template_snapshot' => $template->snapshot() + array_filter(['texto' => $paper['texto']]), 'title' => self::title($tipo, $owner), 'values' => $paper['values'], 'signature_level' => $template->signature_level,
                'driver' => 'papel', 'status' => 'borrador', 'created_by' => $by->getKey(),
            ]);
            $request->signers()->create(['role' => 'cliente', 'position' => 0, 'name' => $paper['values']['cliente_firmante'], 'external_id' => 'clarto-'.Str::uuid()]);
            if ($template->used_at === null) {
                $template->forceFill(['used_at' => now()])->save();   // from now on this version is immutable
            }

            return self::link($request, $tipo, $of, $by);
        });
    }

    private static function link(SignatureRequest $request, string $tipo, Payer|Person $of, User $by): TransferSignature
    {
        return TransferSignature::query()->create([
            'signature_request_id' => $request->getKey(), 'tipo' => $tipo, 'enviado_por' => $by->getKey(), 'transfer_id' => $of instanceof Payer ? $of->quote?->transfer_id : $of->transfer_id,
            'quote_id' => $of instanceof Payer ? $of->quote_id : null, $of->getForeignKey() => $of->getKey(),
        ])->setRelation('request', $request);
    }

    /** What the paper is and its number, in Spanish: signers and administrators read it, and it never says which business it is. */
    private static function title(string $tipo, Quote|Transfer $owner): string
    {
        return trans('traspasos_documentos.tipos.'.$tipo, [], 'es').' · '.$owner->referencia;
    }

    private static function filed(string $path): bool
    {
        return SignatureDocument::query()->where('path', $path)->exists();
    }
}
