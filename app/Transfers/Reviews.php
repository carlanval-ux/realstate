<?php

declare(strict_types=1);

namespace App\Transfers;

use App\Intelligence\Analytics\Finance\Money;
use App\Models\User;
use App\Owners\Responsible;
use App\Transfers\Fees\Calculator;
use App\Transfers\Fees\TariffRules;
use App\Transfers\Models\DocumentRequest;
use App\Transfers\Models\Finding;
use App\Transfers\Models\Payer;
use App\Transfers\Models\Quote;
use App\Transfers\Models\Report;
use App\Transfers\Models\Review;
use App\Transfers\Models\Transfer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * The independent review of a business: what it finds and the papers handed over to whoever contracts it. Every step
 * checks DILIGENCE by itself with the transfer locked. The history of the transfer is also read by whoever carries it, who
 * does not see the review: there it only says that something was opened, handed over or called off. Nothing is sent to anybody.
 */
final class Reviews
{
    /** The states in which it can still be changed. */
    public const OPEN = ['en_curso', 'nota_entregada'];

    /** What is handed over (App\Transfers\Documents::REVIEW) => the state it leaves the review in. */
    public const PAPERS = ['nota-carencias' => 'nota_entregada', 'informe-revision' => 'informe_entregado'];

    /** In the private disk of the papers. */
    private const FOLDER = 'traspasos/revisiones/';

    /**
     * The accepted quotes with a review that nobody has opened yet, the latest first. Of the versions of a quote, only one
     * has a review that has not been called off, leaving out one already handed over whose client is no longer the same.
     *
     * @param  bool  $lock  to write afterwards: what others have just saved counts
     * @return Collection<int, Quote>
     */
    public static function openable(Transfer $transfer, User $by, bool $lock = false): Collection
    {
        self::ensureAllowed($transfer, $by);
        $locked = fn ($query) => $query->lockForUpdate();
        $taken = $transfer->reviews()->where('estado', '!=', 'cancelada')->when($lock, $locked)->get()
            ->reject(fn (Review $review): bool => $review->estado === 'informe_entregado' && self::quote($review) === null)->pluck('quote_id')->all();

        return $transfer->quotes()->where('estado', 'aceptado')->with('payers')->latest('id')->when($lock, $locked)->get()
            ->filter(fn (Quote $quote): bool => self::payer($quote) !== null && array_intersect(self::chain($quote), $taken) === [])->values();
    }

    /**
     * Starts the review of an accepted quote. Its scope stays in the quote. If we also work on the transfer and nobody has
     * said yet that there is no conflict of interest, it has to be said here.
     *
     * @param  array{quote_id?: mixed, encargado_id?: mixed, plazo_el?: mixed, sin_conflicto?: mixed, nota?: mixed}  $datos
     *
     * @throws TransferException
     */
    public static function open(Transfer $transfer, User $by, array $datos): Review
    {
        return DB::transaction(function () use ($transfer, $by, $datos): Review {
            self::lock($transfer, $by);
            $quote = self::openable($transfer, $by, lock: true)->find(self::id($datos['quote_id'] ?? null)) ?? throw self::no('no_se_puede_abrir');
            if (Quotes::lacksConflictCheck($quote)) {
                if (! filter_var($datos['sin_conflicto'] ?? null, FILTER_VALIDATE_BOOL)) {
                    throw new TransferException(isset($datos['sin_conflicto']) ? 'hay_conflicto' : 'falta_conflicto');
                }
                Quotes::noteConflict($quote, $by, true, is_string($datos['nota'] ?? null) ? $datos['nota'] : '');
            }
            $review = $transfer->reviews()->create([
                'quote_id' => $quote->getKey(), 'para' => self::payer($quote)->rol, 'estado' => 'en_curso', 'user_id' => $by->getKey(),
                'encargado_id' => self::member($transfer, $datos['encargado_id'] ?? null), 'plazo_el' => self::day($datos['plazo_el'] ?? null),
            ]);
            self::log($transfer, $by, 'revision_abierta');

            return $review;
        });
    }

    /**
     * Adds a finding or changes one. Of $datos only what is given changes.
     *
     * @param  array<string, mixed>  $datos  categoria, descripcion, evidencia, request_id, riesgo, impacto (in euros with a point), responsable_id, recomendacion, limite_el (Y-m-d) and estado
     * @param  ?string  $mark  mark() of what was on screen, to refuse it if somebody has changed it since
     *
     * @throws TransferException
     */
    public static function saveFinding(Review $review, User $by, array $datos, ?Finding $finding = null, ?string $mark = null): Finding
    {
        return DB::transaction(function () use ($review, $by, $datos, $finding, $mark): Finding {
            [$transfer, $review] = self::row($review, $by);
            $row = $finding === null ? $review->findings()->make(['user_id' => $by->getKey()]) : self::finding($review, $finding, $mark);
            $datos += [
                ...$row->only(['categoria', 'descripcion', 'evidencia', 'request_id', 'riesgo', 'responsable_id', 'recomendacion', 'estado']),
                'impacto' => $row->impacto_cents === null ? null : Money::fromCents($row->impacto_cents)->toString(), 'limite_el' => $row->limite_el?->toDateString(),
            ];
            $row->fill([
                'categoria' => Transfers::value(Calculator::AREAS, $datos['categoria']) ?? throw self::no('sin_categoria'),
                'descripcion' => Calculator::text($datos['descripcion'], 5000) ?? throw self::no('sin_descripcion'),
                'evidencia' => Calculator::text($datos['evidencia'], 5000),
                'recomendacion' => Calculator::text($datos['recomendacion'], 5000),
                'request_id' => self::document($transfer, $by, $datos['request_id'], $row->request_id),
                'riesgo' => Transfers::value(Finding::RISKS, $datos['riesgo']) ?? 'sin_verificar',
                'impacto_cents' => self::cents($datos['impacto']),
                'responsable_id' => self::member($transfer, $datos['responsable_id'], $row->responsable_id),
                'limite_el' => self::day($datos['limite_el']),
                'estado' => Transfers::value(self::steps(), $datos['estado']) ?? 'abierto',
            ])->save();

            return $row;
        });
    }

    /** It was not one. It is not deleted: it stays in the list with its reason, and out of the papers and of the summary. */
    public static function dismiss(Finding $finding, User $by, string $reason, ?string $mark = null): Finding
    {
        return DB::transaction(function () use ($finding, $by, $reason, $mark): Finding {
            [, $review] = self::row($finding->review()->first(), $by);
            $row = self::finding($review, $finding, $mark);
            $row->fill(['estado' => 'descartado', 'motivo' => self::reason($reason)])->save();

            return $row;
        });
    }

    /** What the report concludes. */
    public static function conclude(Review $review, User $by, ?string $text, ?string $mark = null): Review
    {
        return DB::transaction(function () use ($review, $by, $text, $mark): Review {
            [, $row] = self::row($review, $by);
            self::ensureSame($mark, fn (): string => self::mark($row, lock: true));
            $row->fill(['conclusiones' => Calculator::text($text, 8000)])->save();

            return $row;
        });
    }

    /**
     * A paper as it would be handed over now. It is not kept.
     *
     * @return array{nombre: string, pdf: string, borrador: bool}
     *
     * @throws TransferException
     */
    public static function preview(Review $review, User $by, string $tipo): array
    {
        [, $row] = DB::transaction(fn (): array => self::row($review, $by));
        $made = Documents::make($tipo, $row, $by, preview: true);

        return [...$made, 'nombre' => 'vista-previa-'.$made['nombre']];
    }

    /**
     * Hands a paper over: it is kept as it is and never made again. The PDF takes a while, so it is made with nothing
     * locked and kept only if nothing has changed meanwhile, which is also what tells two clicks apart.
     *
     * @param  ?string  $seal  seal() of what was on screen
     *
     * @throws TransferException
     */
    public static function deliver(Review $review, User $by, string $tipo, ?string $seal = null): Report
    {
        $state = self::PAPERS[$tipo] ?? throw new TransferException('datos_no_validos');
        [$row, $seal] = DB::transaction(function () use ($review, $by, $tipo, $seal): array {
            [, $row] = self::row($review, $by);
            $now = self::seal($row, lock: true);
            self::ensureSame($seal, fn (): string => $now);
            if ($tipo === 'informe-revision' && blank($row->conclusiones)) {
                throw self::no('sin_conclusiones');
            }

            return [$row, $now];
        });
        $made = Documents::make($tipo, $row, $by);
        if ($made['borrador']) {
            throw self::no('plantilla_borrador', ['documento' => __('traspasos_documentos.tipos.'.$tipo)]);
        }

        $path = null;
        try {
            return DB::transaction(function () use ($review, $by, $tipo, $state, $seal, $made, &$path): Report {
                [$transfer, $row] = self::row($review, $by);
                self::ensureSame($seal, fn (): string => self::seal($row, lock: true));
                $version = self::version($row, $tipo, lock: true);
                $path = self::FOLDER.$row->getKey().'/'.$tipo.'-v'.$version.'-'.Str::random(12).'.pdf';
                if (! Storage::disk(config('firma.disk'))->put($path, $made['pdf'])) {
                    throw self::no('sin_guardar');
                }
                $report = $row->reports()->create(['tipo' => $tipo, 'version' => $version, 'path' => $path, 'sha256' => hash('sha256', $made['pdf']),
                    'entregado_el' => now('Europe/Madrid')->toDateString(), 'user_id' => $by->getKey()]);
                $row->fill(['estado' => $state])->save();
                self::log($transfer, $by, 'revision_'.$state);

                return $report;
            });
        } catch (Throwable $e) {
            $path === null || Storage::disk(config('firma.disk'))->delete($path);

            throw $e;
        }
    }

    /**
     * A paper that was handed over, the same file.
     *
     * @return array{nombre: string, pdf: string}
     *
     * @throws TransferException when it is no longer what was handed over, too
     */
    public static function download(Report $report, User $by): array
    {
        $report = Report::query()->with('review.transfer')->findOrFail($report->getKey());
        $transfer = $report->review->transfer;
        self::ensureAllowed($transfer, $by);
        self::ensureReadable($report->tipo, $transfer, $by);
        $pdf = Storage::disk(config('firma.disk'))->get($report->path);
        if ($pdf === null || ! hash_equals($report->sha256, hash('sha256', $pdf))) {
            throw self::no('archivo_alterado');
        }

        return ['nombre' => $transfer->referencia.'-'.$report->tipo.'-v'.$report->version.'.pdf', 'pdf' => $pdf];
    }

    /** It will not be finished. Another one can be opened from the same quote. */
    public static function cancel(Review $review, User $by, string $reason, ?string $mark = null): Review
    {
        return DB::transaction(function () use ($review, $by, $reason, $mark): Review {
            [$transfer, $row] = self::row($review, $by);
            self::ensureSame($mark, fn (): string => self::mark($row, lock: true));
            $row->fill(['estado' => 'cancelada', 'motivo' => self::reason($reason)])->save();
            self::log($transfer, $by, 'revision_cancelada');

            return $row;
        });
    }

    /** With the report handed over, to hand over another version of it. The former one is kept. */
    public static function reopen(Review $review, User $by, string $reason, ?string $mark = null): Review
    {
        return DB::transaction(function () use ($review, $by, $reason, $mark): Review {
            [$transfer, $row] = self::row($review, $by, ['informe_entregado']);
            self::ensureSame($mark, fn (): string => self::mark($row, lock: true));
            $noted = $row->reports()->where('tipo', 'nota-carencias')->exists();
            $row->fill(['estado' => $noted ? 'nota_entregada' : 'en_curso', 'motivo' => self::reason($reason)])->save();
            self::log($transfer, $by, 'revision_reabierta');

            return $row;
        });
    }

    /**
     * How many findings there are of each risk, leaving out those dismissed, and what those not settled yet may cost.
     *
     * @return array{riesgos: array<string, int>, impacto: ?int} the impact in cents, null when nobody has estimated any
     *
     * @throws TransferException
     */
    public static function summary(Review $review, User $by): array
    {
        self::ensureAllowed($review->transfer, $by);
        $findings = $review->findings()->where('estado', '!=', 'descartado')->get(['riesgo', 'impacto_cents', 'estado']);
        $counts = $findings->countBy('riesgo');

        return [
            'riesgos' => array_combine(Finding::RISKS, array_map(fn (string $risk): int => $counts->get($risk, 0), Finding::RISKS)),
            'impacto' => self::impact($findings),
        ];
    }

    /**
     * What those that are neither dismissed nor settled may cost, in cents; null when nobody has estimated any.
     *
     * @param  Collection<int, Finding>  $findings
     */
    public static function impact(Collection $findings): ?int
    {
        $open = $findings->whereNotIn('estado', ['descartado', 'resuelto'])->whereNotNull('impacto_cents');

        return $open->isEmpty() ? null : (int) $open->sum('impacto_cents');
    }

    /** The accepted quote its scope is read from: the version in force of the one it was opened with. Null when that one no longer has the review for the same client. */
    public static function quote(Review $review): ?Quote
    {
        $quote = Quote::query()->where('transfer_id', $review->transfer_id)->where('estado', 'aceptado')->with('payers')->latest('id')->get()
            ->first(fn (Quote $quote): bool => in_array($review->quote_id, self::chain($quote), true));

        $payer = $quote === null ? null : self::payer($quote);

        return $payer !== null && $payer->rol === $review->para && self::isSame($payer, self::openedFor($review)) ? $quote : null;
    }

    /** Whoever contracts it, as in quote(). */
    public static function client(Review $review): ?Payer
    {
        $quote = self::quote($review);

        return $quote === null ? null : self::payer($quote)->setRelation('quote', $quote);
    }

    /** Whoever contracted it when it was opened. */
    public static function openedFor(Review $review): ?Payer
    {
        return $review->quote === null ? null : self::payer($review->quote);
    }

    /** The version of that paper that would be handed over next. */
    public static function version(Review $review, string $tipo, bool $lock = false): int
    {
        return (int) $review->reports()->where('tipo', $tipo)->when($lock, fn ($query) => $query->lockForUpdate())->pluck('version')->max() + 1;
    }

    /** Changes whenever that row does. */
    public static function mark(Review|Finding $of, bool $lock = false): string
    {
        return self::digest([$of->newQuery()->whereKey($of->getKey())], $lock);
    }

    /** Changes whenever what its papers are made of does: the review, its findings, what has been handed over, the documents of the transfer and its accepted quotes with who pays them. */
    public static function seal(Review $review, bool $lock = false): string
    {
        $accepted = Quote::query()->where('transfer_id', $review->transfer_id)->where('estado', 'aceptado');

        return self::digest([$review->newQuery()->whereKey($review->getKey()), $review->findings()->getQuery(), $review->reports()->getQuery(),
            DocumentRequest::query()->where('transfer_id', $review->transfer_id), $accepted, Payer::query()->whereIn('quote_id', (clone $accepted)->select('id'))], $lock);
    }

    /**
     * The note says by their name which documents are missing. If the transfer has reserved ones, it is only for whoever may know of them.
     *
     * @throws TransferException
     */
    public static function ensureReadable(string $tipo, Transfer $transfer, ?User $by): void
    {
        if ($tipo === 'nota-carencias' && ! TransferAccess::allows($by, $transfer->team_id, TransferAccess::FINANCE)
            && $transfer->requests()->whereIn('categoria', DocumentRequest::RESERVED)->exists()) {
            throw self::no('reservada');
        }
    }

    /** @return list<string> the states a finding is moved to by hand; to be dismissed it needs a reason (dismiss) */
    public static function steps(): array
    {
        return array_values(array_diff(Finding::STATES, ['descartado']));
    }

    /** @param  list<Builder<covariant Review|Finding|Report|DocumentRequest|Quote|Payer>>  $queries */
    private static function digest(array $queries, bool $lock): string
    {
        return sha1(implode('|', array_map(fn (Builder $query): string => $query->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->toBase()->get()->toJson(), $queries)));
    }

    /** @param  callable(): string  $now */
    private static function ensureSame(?string $seen, callable $now): void
    {
        if ($seen !== null && ! hash_equals($now(), $seen)) {
            throw self::no('ha_cambiado');
        }
    }

    /** Who contracts the review of that quote, if it has one. */
    private static function payer(Quote $quote): ?Payer
    {
        $key = $quote->resultado['revision']['contrata'] ?? null;

        return $key === null ? null : $quote->payers->firstWhere('clave', $key);
    }

    /** Whether they are the same client: by the contact or, when one of them has none, by the tax number or the name. What is not known does not tell them apart. */
    private static function isSame(Payer $one, ?Payer $other): bool
    {
        if ($other === null) {
            return true;
        }
        if ($one->party_id !== null && $other->party_id !== null) {
            return (int) $one->party_id === (int) $other->party_id;
        }
        foreach (['nif', 'nombre'] as $key) {
            [$a, $b] = array_map(fn (Payer $payer): string => Str::slug((string) ($payer->cliente[$key] ?? ''), ''), [$one, $other]);
            if ($a !== '' && $b !== '') {
                return $a === $b;
            }
        }

        return true;
    }

    /** @return list<int> that quote and those it comes from. A quote only replaces older ones, so this ends. */
    private static function chain(Quote $quote): array
    {
        $ids = [];
        for ($one = $quote; $one !== null; $one = $one->replaces) {
            $ids[] = (int) $one->getKey();
        }

        return $ids;
    }

    /** To read: whoever has the permission, of the transfers they see. */
    private static function ensureAllowed(?Transfer $transfer, User $by): void
    {
        if ($transfer === null || ! TransferAccess::allows($by, $transfer->team_id, TransferAccess::DILIGENCE) || ! TransferAccess::allows($by, $transfer->team_id, TransferAccess::CALCULATE)
            || TransferAccess::limit(Transfer::query(), $by, $transfer->team_id)->whereKey($transfer->getKey())->doesntExist()) {
            throw new TransferException('sin_permiso');
        }
    }

    private static function lock(?Transfer $transfer, User $by): void
    {
        self::ensureAllowed($transfer, $by);
        Transfers::lock($transfer, $by);
    }

    /**
     * To write on it: allowed, locked with its transfer and in one of those states.
     *
     * @param  list<string>  $states
     * @return array{Transfer, Review}
     */
    private static function row(?Review $review, User $by, array $states = self::OPEN): array
    {
        $transfer = $review?->transfer()->first();
        self::lock($transfer, $by);
        $row = $transfer->reviews()->whereKey($review->getKey())->lockForUpdate()->first() ?? throw new TransferException('sin_permiso');
        if (! in_array($row->estado, $states, true)) {
            throw self::no('no_en_ese_estado', ['estado' => __('traspasos_revision.estados.'.$row->estado)]);
        }

        return [$transfer, $row->setRelation('transfer', $transfer)];
    }

    /** One of that review that has not been dismissed, locked and as it was seen. */
    private static function finding(Review $review, Finding $finding, ?string $mark): Finding
    {
        $row = $review->findings()->whereKey($finding->getKey())->lockForUpdate()->first() ?? throw new TransferException('sin_permiso');
        if ($row->estado === 'descartado') {
            throw self::no('ya_descartado');
        }
        self::ensureSame($mark, fn (): string => self::mark($row, lock: true));

        return $row;
    }

    /** One of the team, or whoever it already was. */
    private static function member(Transfer $transfer, mixed $id, ?int $current = null): ?int
    {
        if (blank($id)) {
            return null;
        }
        $id = self::id($id);

        return $id === $current || array_key_exists($id, Responsible::options($transfer->team_id)) ? $id : throw new TransferException('responsable_no_valido');
    }

    /** A document of the transfer that person may know of, or the one it already had. */
    private static function document(Transfer $transfer, User $by, mixed $id, ?int $current): ?int
    {
        if (blank($id)) {
            return null;
        }
        $id = self::id($id);

        return $id === $current || Requests::limit($transfer->requests()->getQuery(), $by, $transfer->team_id)->whereKey($id)->exists() ? $id : throw new TransferException('datos_no_validos');
    }

    private static function id(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function cents(mixed $amount): ?int
    {
        return match (true) {
            blank($amount) => null,
            TariffRules::isAmount($amount) => Money::euros((string) $amount)->cents,
            default => throw self::no('importe_no_valido'),
        };
    }

    private static function day(mixed $date): ?string
    {
        if (blank($date)) {
            return null;
        }

        return is_string($date) && Carbon::hasFormat($date, 'Y-m-d') && Carbon::parse($date)->toDateString() === $date ? $date : throw self::no('fecha_no_valida');
    }

    private static function reason(string $text): string
    {
        return Calculator::text($text, 1000) ?? throw new TransferException('falta_motivo');
    }

    /** Only what has happened: nothing of what was found, why nor how much. */
    private static function log(Transfer $transfer, User $by, string $que): void
    {
        $transfer->log($que, $by);
        $transfer->save();
    }

    /** @param  array<string, string>  $replace */
    private static function no(string $reason, array $replace = []): TransferException
    {
        return new TransferException('traspasos_revision.motivos.'.$reason, $replace);
    }
}
