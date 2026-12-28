<?php

declare(strict_types=1);

namespace App\Transfers;

use App\Documents\RecordDocument;
use App\Models\User;
use App\Modules\ClartoModules;
use App\Transfers\Fees\Calculator;
use App\Transfers\Models\DocumentRequest;
use App\Transfers\Models\Transfer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * The documents a transfer needs: the usual list, those added by hand, their files and how each one stands. Every step
 * checks the permission by itself with the transfer locked, and leaves a line in its history.
 *
 * What is of a reserved category (DocumentRequest::RESERVED) is only for whoever has FINANCE: the request, the names of
 * its files and the files. Whoever carries the transfer may still hand it in, because it is them the client gives the
 * papers to; nothing they get back says what there was or how it stands. The history is read by all of them, so there it
 * has no name either.
 */
final class Requests
{
    /** What a request can be moved to => from which of DocumentRequest::state(). To «recibido» only a file takes it. */
    public const STEPS = [
        'solicitado' => ['pendiente', 'solicitado', 'incompleto', 'caducado'],
        'en_revision' => ['recibido', 'incompleto'],
        'validado' => ['recibido', 'en_revision', 'caducado'],
        'incompleto' => ['recibido', 'en_revision', 'validado'],
        'no_aplicable' => ['pendiente', 'solicitado', 'recibido', 'en_revision', 'validado', 'incompleto', 'caducado'],
        'pendiente' => ['no_aplicable'],
    ];

    /**
     * Puts in the transfer whatever of the usual list it does not have yet.
     *
     * @return int how many it has added
     */
    public static function prepare(Transfer $transfer, User $by): int
    {
        return DB::transaction(function () use ($transfer, $by): int {
            Transfers::lock($transfer, $by);
            $there = $transfer->requests()->whereNotNull('clave')->lockForUpdate()->pluck('clave')->all();
            $new = array_diff_key(self::catalogue(), array_flip($there));
            foreach ($new as $key => $document) {
                $transfer->requests()->create(['clave' => $key, 'parte' => 'vendedor', ...$document]);
            }
            if ($new !== []) {
                $transfer->log('lista_preparada', $by, ['documentos' => count($new)]);
                $transfer->save();
            }

            return count($new);
        });
    }

    /**
     * One more, written by hand.
     *
     * @param  array{categoria?: mixed, nombre?: mixed, parte?: mixed, person_id?: mixed}  $datos
     */
    public static function add(Transfer $transfer, User $by, array $datos): DocumentRequest
    {
        return DB::transaction(function () use ($transfer, $by, $datos): DocumentRequest {
            Transfers::lock($transfer, $by);
            $category = Transfers::value(self::categories($by, $transfer->team_id), $datos['categoria'] ?? null);
            $side = Transfers::value(DocumentRequest::SIDES, $datos['parte'] ?? null);
            $person = blank($datos['person_id'] ?? null) ? null : $transfer->people()->find($datos['person_id']);
            if ($category === null || $side === null || ($person === null && filled($datos['person_id'] ?? null))) {
                throw new TransferException('datos_no_validos');
            }
            $request = $transfer->requests()->create([
                'categoria' => $category, 'parte' => $side, 'person_id' => $person?->getKey(),
                'nombre' => Calculator::text($datos['nombre'] ?? null, 200) ?? throw new TransferException('traspasos_documentacion.motivos.sin_nombre'),
            ]);
            self::note($transfer, $by, $request, 'documento_anadido');

            return $request;
        });
    }

    /**
     * Moves it to another of STEPS. Asking for it is for whoever carries the transfer; the rest, for whoever has REVIEW.
     *
     * @param  ?string  $why  what is missing («incompleto», which needs it) or why it does not apply
     * @param  ?string  $expires  its last day, only when it is found good
     */
    public static function move(DocumentRequest $request, User $by, string $state, ?string $why = null, ?string $expires = null): void
    {
        DB::transaction(function () use ($request, $by, $state, $why, $expires): void {
            $transfer = $request->transfer;
            $review = $state !== 'solicitado';
            $row = self::lock($request, $transfer, $by, $review);
            if (! self::follows($row, $state)) {
                throw new TransferException('traspasos_documentacion.motivos.ha_cambiado');
            }
            $why = Calculator::text($why, 2000);
            if ($state === 'incompleto' && $why === null) {
                throw new TransferException('falta_motivo');
            }
            $row->fill([
                'estado' => $state, 'revisado_por' => $review ? $by->getKey() : null, 'revisado_at' => $review ? now() : null,
                // Asked for again, it still says what was missing.
                'nota' => match ($state) {
                    'incompleto', 'no_aplicable' => $why,
                    'solicitado' => $row->nota,
                    default => null,
                },
            ]);
            if ($state === 'solicitado') {
                $row->fill(['pedido_el' => self::today(), 'caduca_el' => null]);
            } elseif ($state === 'validado') {
                $row->fill(['caduca_el' => Transfers::value('fecha', $expires)]);
                if ($row->state() === 'caducado') {
                    throw new TransferException('traspasos_documentacion.motivos.caducado');
                }
            }
            $row->save();
            self::note($transfer, $by, $row, 'documento_'.$state, $why);
        });
    }

    /**
     * Keeps the files that have come for one request, which has then to be reviewed, again if it already had been. By the
     * key of the usual list it is found, or made, without telling whether it was there.
     *
     * @param  array<string, ?string>  $files  path on RecordDocument::DISK, where the form has just left it => its own name
     * @param  ?string  $expires  the last day of what has come; without one, that of the request stays if it has not passed
     */
    public static function receive(Transfer $transfer, User $by, DocumentRequest|string $request, array $files, ?string $expires = null): void
    {
        if ($files === []) {
            throw new TransferException('traspasos_documentacion.motivos.sin_archivos');
        }
        foreach (array_keys($files) as $path) {
            // Not one that the form has left: refused before anything is deleted.
            if (! str_starts_with((string) $path, RecordDocument::folder($transfer->team_id).'/') || str_contains((string) $path, '..') || RecordDocument::query()->where('path', $path)->exists()) {
                throw new TransferException('datos_no_validos');
            }
        }
        try {
            DB::transaction(function () use ($transfer, $by, $request, $files, $expires): void {
                Transfers::lock($transfer, $by);
                if (! ClartoModules::enabled(ClartoModules::DOCUMENTOS)) {
                    throw new TransferException('traspasos_documentacion.motivos.modulo_apagado');
                }
                $row = $transfer->requests()->where(is_string($request) ? ['clave' => $request] : ['id' => $request->getKey()])->lockForUpdate()->first();
                if ($row === null) {
                    $document = is_string($request) ? self::catalogue()[$request] ?? null : null;
                    $row = $transfer->requests()->make(['clave' => $request, 'parte' => 'vendedor', ...($document ?? throw new TransferException('datos_no_validos'))]);
                }
                $row->fill([
                    'estado' => 'recibido', 'nota' => null, 'revisado_por' => null, 'revisado_at' => null,
                    'caduca_el' => Transfers::value('fecha', $expires) ?? ($row->caduca_el?->toDateString() < self::today() ? null : $row->caduca_el),
                ])->save();
                foreach ($files as $path => $name) {
                    $kept = RecordDocument::keep($path, $name, [
                        'team_id' => $transfer->team_id, 'transfer_id' => $transfer->getKey(), 'transfer_request_id' => $row->getKey(),
                        'category' => $row->categoria, 'created_by' => $by->getKey(),
                    ]);
                    if ($kept === null) {
                        throw new TransferException('traspasos_documentacion.motivos.archivo_no_valido', ['archivo' => $name ?? '—']);
                    }
                }
                self::note($transfer, $by, $row, 'documento_recibido');
            });
        } catch (Throwable $e) {
            Storage::disk(RecordDocument::DISK)->delete(array_keys($files));

            throw $e;
        }
    }

    /**
     * Deletes for good a file that should not have been there, for whoever has REVIEW. Without any left, the request waits
     * for one again; one that does not apply goes on not applying.
     */
    public static function remove(DocumentRequest $request, User $by, mixed $fileId, ?string $why): void
    {
        DB::transaction(function () use ($request, $by, $fileId, $why): void {
            $transfer = $request->transfer;
            $row = self::lock($request, $transfer, $by, true);
            $why = Calculator::text($why, 2000) ?? throw new TransferException('falta_motivo');
            $file = is_numeric($fileId) ? $row->files()->where('team_id', $transfer->team_id)->where('transfer_id', $transfer->getKey())->whereKey((int) $fileId)->lockForUpdate()->first() : null;
            if ($file === null) {
                throw new TransferException('datos_no_validos');
            }
            $file->delete();   // and what is on the disk, once this is committed (RecordDocument)
            // The reason is also here because the history does not say that of what is reserved.
            $row->nota = implode("\n", array_filter([$row->nota, $why]));
            if ($row->estado !== 'no_aplicable' && $row->files()->doesntExist()) {
                $row->fill(['estado' => $row->pedido_el === null ? 'pendiente' : 'solicitado', 'nota' => $why, 'caduca_el' => null, 'revisado_por' => null, 'revisado_at' => null]);
            }
            $row->save();
            self::note($transfer, $by, $row, 'documento_quitado', $why);
        });
    }

    /** It can go to that state from the one it is in; who may take it there is asked apart. */
    public static function follows(DocumentRequest $request, string $state): bool
    {
        return in_array($request->state(), self::STEPS[$state] ?? [], true);
    }

    /**
     * Those that person may know of, within the transfers they may see.
     *
     * @param  Builder<DocumentRequest>  $query
     * @return Builder<DocumentRequest>
     */
    public static function limit(Builder $query, ?object $user, int|string|null $teamId): Builder
    {
        return $query->whereIn('categoria', self::categories($user, $teamId));
    }

    /** That person may download it: they see its transfer and its request. Asked by RecordDocument, also outside the panel. */
    public static function opens(RecordDocument $file, ?object $user): bool
    {
        $team = $file->team_id;

        return TransferAccess::allows($user, $team, TransferAccess::CALCULATE)
            && TransferAccess::limit(Transfer::query(), $user, $team)->whereKey($file->transfer_id)->exists()
            && self::limit(DocumentRequest::query(), $user, $team)->whereKey($file->transfer_request_id)->where('transfer_id', $file->transfer_id)->exists();
    }

    /** @return list<string> the categories that person may see */
    public static function categories(?object $user, int|string|null $teamId): array
    {
        return array_values(array_diff(
            array_keys(trans('traspasos_documentacion.lista')),
            TransferAccess::allows($user, $teamId, TransferAccess::FINANCE) ? [] : DocumentRequest::RESERVED,
        ));
    }

    /**
     * How many are still missing in each category, of those that person may see.
     *
     * @return array<string, int>
     */
    public static function missing(Transfer $transfer, ?object $user): array
    {
        return self::limit($transfer->requests()->getQuery(), $user, $transfer->team_id)->orderBy('id')->get()
            ->filter(fn (DocumentRequest $request): bool => in_array($request->state(), DocumentRequest::MISSING, true))->countBy('categoria')->all();
    }

    /** The request as it is now, locked with its transfer, if that person may know of it and, for $review, say how it is. */
    private static function lock(DocumentRequest $request, Transfer $transfer, User $by, bool $review): DocumentRequest
    {
        Transfers::lock($transfer, $by);
        $row = self::limit(DocumentRequest::query(), $by, $transfer->team_id)->whereKey($request->getKey())->lockForUpdate()->first();
        if ($row === null || ($review && ! TransferAccess::allows($by, $transfer->team_id, TransferAccess::REVIEW))) {
            throw new TransferException('sin_permiso');
        }

        return $row;
    }

    /** @return array<string, array{categoria: string, nombre: string}> the usual list by its key, as it is kept: in Spanish */
    private static function catalogue(): array
    {
        $documents = [];
        foreach (trans('traspasos_documentacion.lista', [], 'es') as $category => $group) {
            foreach ($group['documentos'] as $key => $name) {
                $documents[$key] = ['categoria' => $category, 'nombre' => $name];
            }
        }

        return $documents;
    }

    /** A line in the history, which every one who opens the transfer reads: of what is reserved, only that something has moved. */
    private static function note(Transfer $transfer, User $by, DocumentRequest $request, string $what, ?string $why = null): void
    {
        $reserved = in_array($request->categoria, DocumentRequest::RESERVED, true);
        $transfer->log($reserved ? 'documento_reservado' : $what, $by, $reserved ? [] : array_filter(['nota' => $request->nombre, 'motivo' => $why]));
        $transfer->save();
    }

    private static function today(): string
    {
        return now('Europe/Madrid')->toDateString();
    }
}
