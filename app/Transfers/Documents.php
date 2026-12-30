<?php

declare(strict_types=1);

namespace App\Transfers;

use App\Albaranes\Albaran;
use App\Intelligence\Analytics\Finance\Money;
use App\Models\User;
use App\Signing\DocxPdf;
use App\Signing\FormTemplate;
use App\Signing\Signing;
use App\Signing\SigningFailed;
use App\Signing\TemplateEditor;
use App\Transfers\Fees\Calculator;
use App\Transfers\Models\DocumentRequest;
use App\Transfers\Models\Finding;
use App\Transfers\Models\Payer;
use App\Transfers\Models\Person;
use App\Transfers\Models\Quote;
use App\Transfers\Models\Review;
use App\Transfers\Models\Transfer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * The papers of an issued quote, one set for each payer: quote, engagement letter, annexes and change of terms. And those
 * of one person of a transfer (PERSONAL): confidentiality, the documents they have to bring and the handover. And those
 * of an independent review (REVIEW), for whoever contracts it. The templates are the company's own Word documents
 * («Formularios», key traspaso-…); this only says what goes in each one.
 *
 * What one party gets never says what the other one contracts on their own, who they are (but for the names in the
 * sharing annex), nor anything internal: adjustments, discounts, approvals, notes, or other brackets and prices of the
 * fee schedule. fields() leaves all that out, and only() what belongs to another paper.
 */
final class Documents
{
    public const PREFIX = 'traspaso-';

    public const TYPES = ['presupuesto', 'encargo-vendedor', 'encargo-comprador', 'anexo-reparto', 'anexo-revision', 'modificacion', ...self::PERSONAL, ...self::REVIEW];

    /** Those of a person of a transfer. The ones that are signed have blanks to fill in by hand, so they are signed on paper. */
    public const PERSONAL = ['confidencialidad', 'solicitud-documentacion', 'acta-entrega'];

    /** Those of an independent review: what is missing, and all it has found. App\Transfers\Reviews hands them over. */
    public const REVIEW = ['nota-carencias', 'informe-revision'];

    /** Those nobody signs. */
    public const UNSIGNED = ['presupuesto', 'solicitud-documentacion', ...self::REVIEW];

    /** What fields() says of a review that has to do with its price, which its own papers do not. */
    private const REVIEW_PRICE = ['revision_suplementos', 'revision_hitos', 'revision_base', 'revision_iva', 'revision_total'];

    /** As many as App\Transfers\Fees\Calculator takes. */
    private const MAX_PAYERS = 10;

    /** A line break inside a value (App\Signing\DocxPdf::fill). */
    private const BREAK = "\u{2028}";

    private const BLANK = '____________________';

    private const YES = 'Sí';

    /** @return list<string> which of TYPES there are for that payer; none before it is issued */
    public static function available(Quote $quote, Payer $payer): array
    {
        if (! in_array($quote->estado, ['emitido', 'aceptado'], true) || (int) $payer->quote_id !== (int) $quote->getKey()) {
            return [];
        }
        $service = $payer->servicio_cents > 0;

        return array_keys(array_filter([
            'presupuesto' => $payer->total_cents > 0,
            'encargo-'.$payer->rol => $service,
            'anexo-reparto' => $service && $quote->payers->where('servicio_cents', '>', 0)->count() > 1,
            'anexo-revision' => self::review($quote, $payer) !== [],
            'modificacion' => $quote->replaces_id !== null && $payer->total_cents > 0,
        ]));
    }

    /** @return list<string> what that payer has to sign: they have accepted once all of it is signed */
    public static function signable(Quote $quote, Payer $payer): array
    {
        return array_values(array_diff(self::available($quote, $payer), self::UNSIGNED));
    }

    /** @return list<string> which of PERSONAL there are for that person: the seller receives no secret, they are the secret */
    public static function personal(Person $person): array
    {
        $side = in_array($person->rol, ['vendedor', 'comprador'], true);

        return array_keys(array_filter(['confidencialidad' => $person->rol !== 'vendedor', 'solicitud-documentacion' => $side, 'acta-entrega' => $side]));
    }

    /**
     * @param  ?User  $by  who asks for it: only the papers that list documents depend on it (forPerson, forReview)
     * @param  bool  $preview  it says so where the notice of a draft goes, so that nobody takes it for the one handed over
     * @return array{nombre: string, pdf: string, borrador: bool}
     *
     * @throws TransferException
     */
    public static function make(string $tipo, Payer|Person|Review $of, ?User $by = null, bool $preview = false): array
    {
        try {
            $made = self::docx($tipo, $of, $by, $preview);
            $pdf = DocxPdf::toPdf($made['docx']);
        } catch (SigningFailed $e) {
            throw new TransferException('sin_pdf', ['motivo' => $e->getMessage()]);
        }

        return ['nombre' => $made['nombre'].'.pdf', 'pdf' => $pdf, 'borrador' => $made['borrador']];
    }

    /**
     * The filled Word document, before it becomes a PDF, without the marks of the electronic signature: it is to be read or
     * signed on paper.
     *
     * @return array{nombre: string, docx: string, borrador: bool}
     *
     * @throws TransferException
     */
    public static function docx(string $tipo, Payer|Person|Review $of, ?User $by = null, bool $preview = false): array
    {
        $values = [...self::values($tipo, $of, $by), ...($preview ? ['aviso_borrador' => self::es('aviso_previa')] : [])];
        [$template, $filled] = self::fill($tipo, $values, self::own($tipo, $of));
        $docx = self::unmarked($filled);
        // Cut in two by Word when the template was edited, it would be read in the paper.
        if (str_contains(DocxPdf::text($docx), 'type=signature')) {
            throw new TransferException('plantilla_rota', ['campos' => __('traspasos_documentos.firma')]);
        }

        return ['nombre' => implode('-', array_filter([$values['referencia'], $tipo, Str::slug(Str::limit((string) $values['cliente_nombre'], 40, ''))])), 'docx' => $docx, 'borrador' => $template->status !== 'activo'];
    }

    /**
     * What it takes to have it signed: the template and what fills it, once everything docx() checks has been checked. The
     * marks of the signature stay in the template. A draft is never signed.
     *
     * @return array{template: FormTemplate, values: array<string, string>, texto: ?array<string, mixed>}
     *
     * @throws TransferException
     */
    public static function forSigning(string $tipo, Payer|Person $of): array
    {
        if (in_array($tipo, self::UNSIGNED, true)) {
            throw new TransferException('traspasos_firma.motivos.no_se_firma');
        }
        $values = self::values($tipo, $of);
        $own = self::own($tipo, $of);
        [$template] = self::fill($tipo, $values, $own);
        if ($template->status !== 'activo') {
            throw new TransferException('traspasos_firma.motivos.plantilla_borrador', ['documento' => __('traspasos_documentos.tipos.'.$tipo)]);
        }

        return ['template' => $template, 'values' => array_filter($values, filled(...)), 'texto' => $own];
    }

    /**
     * One of those that are signed, to be read and changed on the screen: its template and what goes in it, even if
     * something is still missing.
     *
     * @return array{0: FormTemplate, 1: array<string, ?string>}
     *
     * @throws TransferException
     */
    public static function toRead(string $tipo, Payer|Person $of): array
    {
        if (in_array($tipo, self::UNSIGNED, true)) {
            throw new TransferException('traspasos_firma.motivos.no_se_firma');
        }
        [$template] = self::template($tipo);

        return [$template, [...self::values($tipo, $of), 'aviso_borrador' => $template->status === 'activo' ? null : self::es('aviso_borrador')]];
    }

    /** @return ?array<string, mixed> what was changed in the text of that paper of theirs (Signatures::write) */
    public static function own(string $tipo, Payer|Person|Review $of): ?array
    {
        return $of instanceof Review ? null : ($of->textos[$tipo] ?? null);
    }

    /**
     * What goes in that paper of theirs, once it is known that there is one.
     *
     * @return array<string, ?string>
     */
    private static function values(string $tipo, Payer|Person|Review $of, ?User $by = null): array
    {
        if ($of instanceof Person) {
            return self::forPerson($tipo, $of, $by);
        }
        if ($of instanceof Review) {
            return self::forReview($tipo, $of, $by);
        }
        $quote = $of->quote;
        if ($quote === null || ! in_array($tipo, self::available($quote, $of), true)) {
            throw new TransferException('documento_no_disponible');
        }
        // That letter says that the seller pays it all.
        if ($tipo === 'encargo-vendedor' && (int) $of->servicio_cents !== (int) ($quote->resultado['servicio']['base'] ?? 0)) {
            throw new TransferException('encargo_repartido');
        }

        return self::only($tipo, self::fields($quote, $of));
    }

    /**
     * Its template filled in, or why it cannot be.
     *
     * @param  array<string, ?string>  $values
     * @param  ?array<string, mixed>  $own  what was changed in its text for that one
     * @return array{0: FormTemplate, 1: string}
     */
    private static function fill(string $tipo, array $values, ?array $own): array
    {
        [$template, $source] = self::template($tipo);
        if ($own !== null) {
            try {
                $source = TemplateEditor::tailored($template, $own);
            } catch (SigningFailed $e) {
                throw new TransferException('traspasos_firma.motivos.no_hecho', ['motivo' => $e->getMessage()]);
            }
        }
        $draft = $template->status !== 'activo';
        $notice = self::es('aviso_borrador');
        $values['aviso_borrador'] = $draft ? $notice : ($values['aviso_borrador'] ?? null);

        if (($missing = self::missing($tipo, $template, $values)) !== []) {
            throw new TransferException('faltan_campos', ['campos' => implode(', ', $missing)]);
        }
        $filled = DocxPdf::fill($source, $values, [], []);
        $text = DocxPdf::text($filled);
        // A field nobody fills, or one Word has cut in two when the template was edited: it would go out blank or raw.
        $broken = [...array_diff(self::tags(DocxPdf::text($source)), array_keys($values)), ...self::tags($text)];
        if ($broken !== []) {
            throw new TransferException('plantilla_rota', ['campos' => implode(', ', array_unique($broken))]);
        }
        if ($draft && ! str_contains($text, $notice)) {
            throw new TransferException('plantilla_sin_aviso', ['documento' => __('traspasos_documentos.tipos.'.$tipo)]);
        }

        return [$template, $filled];
    }

    /** Without DocuSeal's marks, {{Name;type=signature;…}}: what somebody types never looks like one (clean). */
    private static function unmarked(string $docx): string
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'traspaso-docx-');
        try {
            file_put_contents($tmp, $docx);
            $zip = new ZipArchive();
            if ($zip->open($tmp) !== true) {
                throw new SigningFailed(__('The Word document of the form cannot be read.'));
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (preg_match('~^word/(document|header\d*|footer\d*)\.xml$~', $name) === 1) {
                    $zip->addFromString($name, (string) preg_replace('/\{\{[^{}<]*;[^{}<]*\}\}/', '', (string) $zip->getFromIndex($i)));
                }
            }
            $zip->close();

            return (string) file_get_contents($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * As fields(), for a paper of somebody who takes part in a transfer: only what that paper may say. They are not told who
     * else takes part, and whoever signs a confidentiality agreement does not know yet which business it is.
     *
     * @param  ?User  $by  who asks for it: only whoever may know of the reserved documents gets those still missing (pending)
     * @return array<string, ?string>
     *
     * @throws TransferException
     */
    public static function forPerson(string $tipo, Person $person, ?User $by = null): array
    {
        $transfer = $person->transfer;
        $party = $person->party;
        if ($transfer === null || $party === null || ! in_array($tipo, self::personal($person), true)) {
            throw new TransferException('traspasos_firma.motivos.no_corresponde');
        }
        $client = Albaran::clientDataFor($party);
        $agent = $transfer->people->first(fn (Person $one): bool => $one->rol === 'representante' && $one->representa_id === $person->getKey())?->party;
        $agentId = $agent === null ? null : Albaran::clientDataFor($agent)['client_tax_id'];
        $values = [
            'referencia' => $transfer->referencia,
            'fecha' => now('Europe/Madrid')->format('d/m/Y'),
            'cliente_nombre' => $client['client_name'],
            'cliente_nif' => $client['client_tax_id'],
            'cliente_domicilio' => $client['client_address'],
            'cliente_email' => $client['client_email'],
            'cliente_telefono' => $client['client_phone'],
            'cliente_representante' => $agent === null ? null : implode(', ', array_filter([$agent->name, filled($agentId) ? 'NIF '.$agentId : null])),
            'cliente_firmante' => $agent->name ?? $client['client_name'],
            'negocio_actividad' => $transfer->actividad,
            ...self::company(),
        ];
        if ($tipo !== 'confidencialidad') {
            $values += [
                'cliente_parte' => self::es('partes.'.$person->rol),
                'cliente_vendedor' => $person->rol === 'vendedor' ? self::YES : null,
                'cliente_comprador' => $person->rol === 'comprador' ? self::YES : null,
                'negocio_nombre' => $transfer->nombre,
                'negocio_direccion' => self::address($transfer->only(['direccion', 'municipio', 'provincia'])),
            ];
        }
        if ($tipo === 'solicitud-documentacion') {
            $values['documentos_solicitados'] = self::bullets(self::pending($transfer, $person, $by)) ?: throw new TransferException('traspasos_firma.motivos.sin_documentos');
        }
        if ($tipo === 'acta-entrega') {
            $values['precio_definitivo'] = filled($transfer->precios['definitivo'] ?? null) ? self::euros(Money::euros($transfer->precios['definitivo'])->cents) : null;
        }

        return array_map(self::clean(...), $values);
    }

    /**
     * What that person still has to bring; the seller, the whole usual list while nobody has prepared it. Asked for by
     * somebody who may not know of the reserved ones, all the usual ones of those are listed however they stand: the client
     * learns that they are needed and nobody learns what has been handed in.
     *
     * @return list<string>
     */
    private static function pending(Transfer $transfer, Person $person, ?User $by): array
    {
        $usual = array_map(fn (array $group): array => array_values($group['documentos']), $person->rol === 'vendedor' ? (array) trans('traspasos_documentacion.lista', [], 'es') : []);
        if ($transfer->requests()->doesntExist()) {
            return array_merge(...array_values($usual));
        }
        $reserved = TransferAccess::allows($by, $transfer->team_id, TransferAccess::FINANCE) ? [] : array_intersect_key($usual, array_flip(DocumentRequest::RESERVED));

        return [...Requests::limit($transfer->requests()->getQuery(), $by, $transfer->team_id)->where('parte', $person->rol)
            ->where(fn ($query) => $query->whereNull('person_id')->orWhere('person_id', $person->getKey()))->orderBy('id')->get()
            ->filter(fn (DocumentRequest $request): bool => in_array($request->state(), DocumentRequest::MISSING, true))->pluck('nombre')->all(), ...array_merge(...array_values($reserved))];
    }

    /**
     * As fields(), for a paper of an independent review: for whoever contracts it, without its price nor who the other
     * party is. The scope is that of the quote. The evidence of a finding, who sees to it and its document stay inside.
     *
     * @param  ?User  $by  who asks for it: the note names the documents that are missing, and some are reserved
     * @return array<string, ?string>
     *
     * @throws TransferException
     */
    public static function forReview(string $tipo, Review $review, ?User $by = null): array
    {
        if (! in_array($tipo, self::REVIEW, true)) {
            throw new TransferException('documento_no_disponible');
        }
        $payer = Reviews::client($review) ?? throw new TransferException('traspasos_revision.motivos.contrato_cambiado');
        $note = $tipo === 'nota-carencias';
        $missing = [];
        if ($note) {
            Reviews::ensureReadable($tipo, $review->transfer, $by);
            $missing = self::lacking($review->transfer, $payer);
        }
        $findings = $review->findings()->where('estado', '!=', 'descartado')->orderBy('id')->get();
        if ($note && $missing === [] && $findings->isEmpty()) {
            throw new TransferException('traspasos_revision.motivos.nota_vacia');
        }
        $values = array_filter(self::fields($payer->quote, $payer), fn (string $key): bool => preg_match('/^(referencia$|aviso_borrador$|cliente_|negocio_|clarto_|revision|area_)/', $key) === 1
            && ! in_array($key, self::REVIEW_PRICE, true), ARRAY_FILTER_USE_KEY);
        $values = [
            // A line to be filled in by hand has no place here: nobody writes on it.
            ...array_map(fn (?string $value): ?string => trim((string) $value, '_') === '' ? null : $value, $values),
            'fecha' => now('Europe/Madrid')->format('d/m/Y'),
            'informe_version' => Reviews::version($review, $tipo),
            'documentos_pendientes' => self::bullets($missing),
            'impacto_total' => ($impact = Reviews::impact($findings)) === null ? null : self::euros($impact),
            'conclusiones' => $note ? null : $review->conclusiones,
            // A template can only ask whether something is there.
            'hay_hallazgos' => $findings->isEmpty() ? null : self::YES,
            'sin_hallazgos' => $findings->isEmpty() ? self::es('hallazgo.ninguno') : null,
        ];
        foreach (Finding::RISKS as $risk) {
            $values['hallazgos_'.$risk] = self::bullets($findings->where('riesgo', $risk)->map(self::finding(...))->all());
        }

        return array_map(self::clean(...), $values);
    }

    /** A finding as whoever contracts the review reads it. */
    private static function finding(Finding $finding): string
    {
        return implode(self::BREAK, array_filter([
            self::list('areas')[$finding->categoria].': '.$finding->descripcion,
            $finding->impacto_cents === null ? null : self::es('hallazgo.impacto', ['importe' => self::euros($finding->impacto_cents)]),
            filled($finding->recomendacion) ? self::es('hallazgo.recomendacion', ['texto' => $finding->recomendacion]) : null,
            $finding->estado === 'resuelto' ? self::es('hallazgo.resuelto') : null,
        ]));
    }

    /**
     * The documents still missing from either side, for the one that contracts the review. Of the other one, what somebody
     * wrote by hand may say who they are: only what it is about. What is asked of somebody else on the same side, another
     * one interested, has nothing to do with this review.
     *
     * @return list<string>
     */
    private static function lacking(Transfer $transfer, Payer $client): array
    {
        $side = $transfer->people->where('rol', $client->rol);
        // Without a contact in the quote, the only one there is.
        $own = $client->party_id === null ? ($side->count() === 1 ? $side : $side->take(0)) : $side->where('party_id', $client->party_id);
        $others = $side->diff($own)->modelKeys();

        return $transfer->requests()->where('parte', '!=', 'interno')->orderBy('id')->get()
            ->reject(fn (DocumentRequest $request): bool => in_array($request->person_id, $others, true))
            ->filter(fn (DocumentRequest $request): bool => in_array($request->state(), DocumentRequest::MISSING, true))
            ->map(fn (DocumentRequest $request): string => $request->clave !== null || $request->parte === $client->rol ? $request->nombre
                : self::es('hallazgo.otro_documento', ['categoria' => trans('traspasos_documentacion.lista.'.$request->categoria.'.nombre', [], 'es')]))
            ->unique()->values()->all();
    }

    /**
     * What a template can say to that payer: every key always, null when there is nothing to say. The documents are in
     * Spanish whatever the language of the screen.
     *
     * @return array<string, ?string>
     */
    public static function fields(Quote $quote, Payer $payer): array
    {
        $result = (array) $quote->resultado;
        $person = (array) $payer->cliente;
        $business = (array) $quote->negocio;
        $sharing = $quote->payers->where('servicio_cents', '>', 0)->values();
        $service = $payer->servicio_cents > 0 ? (array) ($result['servicio'] ?? []) : [];
        $review = self::review($quote, $payer);
        $scope = $review === [] ? [] : (array) ($quote->entrada['revision'] ?? []);
        $seller = $payer->rol === 'vendedor';
        $shared = $service !== [] && $sharing->count() > 1;
        $formula = $service === [] || $quote->closed() ? null : self::formula($service['formula']);
        $fixed = $service === [] || ($cents = Calculator::fixedPart($result)) === null ? null : self::euros($cents);
        $origin = $quote->entrada['origen_precio'] ?? Calculator::ORIGINS[0];
        $price = $service !== [] && ($result['precio'] ?? 0) > 0 ? self::euros((int) $result['precio']) : null;
        $milestones = fn (string $of): string => implode('; ', array_map(fn (array $m): string => self::percent((string) $m['porcentaje']).' '.$m['nombre'], (array) ($result['hitos'][$of] ?? [])));
        $services = $service === [] ? [] : (array) ($result['servicios'][$payer->rol] ?? []);
        $outOfService = $service === [] ? [] : (array) ($result['exclusiones']['servicio'] ?? []);
        $outOfReview = $review === [] ? [] : (array) ($result['exclusiones']['revision'] ?? []);
        $areas = array_intersect_key(self::list('areas'), array_flip((array) ($scope['areas'] ?? [])));
        $names = fn (array $of): string => implode(', ', array_column((array) ($of['suplementos'] ?? []), 'nombre'));
        $reviewVat = $payer->reviewVat();

        $values = [
            'aviso_borrador' => null,
            'referencia' => $quote->referencia,
            'fecha' => ($quote->emitido_at ?? $quote->created_at)?->copy()->timezone('Europe/Madrid')->format('d/m/Y'),
            'valido_hasta' => $quote->valido_hasta?->format('d/m/Y'),
            'anterior_referencia' => $quote->replaces?->referencia,
            'anterior_fecha' => $quote->replaces?->emitido_at?->copy()->timezone('Europe/Madrid')->format('d/m/Y'),

            'cliente_nombre' => $person['nombre'] ?? null,
            'cliente_nif' => $person['nif'] ?? null,
            'cliente_domicilio' => filled($person['direccion'] ?? null) ? self::address($person) : null,
            'cliente_email' => $person['email'] ?? null,
            'cliente_telefono' => $person['telefono'] ?? null,
            'cliente_representante' => filled($person['representante'] ?? null)
                ? implode(', ', array_filter([$person['representante'], filled($person['representante_nif'] ?? null) ? 'NIF '.$person['representante_nif'] : null, $person['facultades'] ?? null], filled(...))) : null,
            'cliente_firmante' => filled($person['representante'] ?? null) ? $person['representante'] : ($person['nombre'] ?? null),
            'cliente_parte' => self::es('partes.'.$payer->rol),
            'cliente_vendedor' => $seller ? self::YES : null,
            'cliente_comprador' => $seller ? null : self::YES,

            'negocio_nombre' => $business['nombre'] ?? null,
            'negocio_actividad' => $business['actividad'] ?? null,
            'negocio_titular' => $seller ? ($business['titular'] ?? null) : null,   // the buyer's papers do not name the other party
            'negocio_direccion' => self::address($business),
            'negocio_local' => self::list('locales')[$business['local'] ?? ''] ?? $business['local'] ?? null,
            'negocio_bienes' => $business['bienes'] ?? null,
            'negocio_condiciones' => $business['condiciones'] ?? null,
            'negocio_fecha_limite' => self::date($business['fecha_limite'] ?? null),
            'precio_traspaso' => $price,
            'partidas_excluidas' => $service !== [] ? self::excluded((array) ($quote->entrada['exclusiones'] ?? [])) : null,
            'base_calculo' => $service !== [] && ($result['excluido'] ?? 0) > 0 ? self::euros((int) $result['base_calculo']) : null,

            // What the parties share. The total is of everybody; servicio_base, _iva and _total, what this payer pays of it.
            'servicio' => $service === [] ? null : self::es('modalidades.'.$service['modalidad']),
            'modalidad_a' => ($service['modalidad'] ?? null) === 'A' ? self::YES : null,
            'modalidad_b' => ($service['modalidad'] ?? null) === 'B' ? self::YES : null,
            'servicios' => self::bullets($services),
            'servicios_texto' => self::sentences($services),
            'servicio_exclusiones' => self::sentence($outOfService),
            'servicio_honorarios' => $service === [] ? null : self::euros((int) $service['base']),
            'suplementos' => $names($service),
            'formula' => $formula,
            'importe_fijo' => $fixed,
            'importe_fijo_cerrado' => $formula === null ? $fixed : null,
            'honorarios_estimados' => $formula === null ? null : self::YES,
            'honorarios_cerrados' => $service !== [] && $formula === null ? self::YES : null,
            'hitos_servicio' => $service === [] ? null : $milestones('servicio'),
            'reparto_compartido' => $shared ? self::YES : null,
            'reparto_propio' => match (true) {
                $service === [] => null,
                ! $shared => self::es('reparto.todo'),
                filled($payer->porcentaje) => self::es('reparto.porcentaje', ['porcentaje' => self::percent($payer->porcentaje)]),
                default => self::es('reparto.importe', ['importe' => self::euros($payer->servicio_cents)]),
            },
            'servicio_base' => $service === [] ? null : self::euros($payer->servicio_cents),
            'servicio_iva' => $service === [] ? null : self::euros($payer->iva_cents - $reviewVat),
            'servicio_total' => $service === [] ? null : self::euros($payer->serviceTotal()),

            // The independent review, only in the papers of whoever contracts it.
            'revision' => $review['nombre'] ?? null,
            'revision_areas' => implode(', ', $areas),
            'area_ninguna' => $review !== [] && $areas === [] ? self::YES : null,
            'revision_ejercicios' => $scope['ejercicios'] ?? null,
            'revision_sociedades' => $scope['sociedades'] ?? null,
            'revision_centros' => $scope['centros'] ?? null,
            'revision_volumen' => $scope['volumen'] ?? null,
            'revision_muestras' => $scope['muestras'] ?? null,
            'revision_profesionales' => $review === [] ? null : (filled($scope['profesionales'] ?? null) ? $scope['profesionales'] : self::BLANK),
            'revision_plazo' => $review === [] ? null : (filled($scope['plazo_dias'] ?? null) ? $scope['plazo_dias'] : '______'),
            'revision_entregables' => $scope['entregables'] ?? null,
            'revision_suplementos' => $names($review),
            'revision_servicios' => $review === [] ? null : self::sentences((array) ($result['servicios']['revision'] ?? [])),
            'revision_exclusiones' => self::sentence($outOfReview),
            'revision_hitos' => $review === [] ? null : $milestones('revision'),
            'revision_autonoma' => $review !== [] && $service === [] ? self::YES : null,
            'revision_base' => $review === [] ? null : self::euros($payer->revision_cents),
            'revision_iva' => $review === [] ? null : self::euros($reviewVat),
            'revision_total' => $review === [] ? null : self::euros($payer->revision_cents + $reviewVat),

            // Everything this payer pays.
            'exclusiones' => self::sentence(array_values(array_unique([...$outOfService, ...$outOfReview]))),
            'base' => self::euros($payer->base_cents),
            'iva_porcentaje' => self::percent((string) ($result['iva_porcentaje'] ?? '0')),
            'iva' => self::euros($payer->iva_cents),
            'total' => self::euros($payer->total_cents),
            'anexos' => implode(', ', array_map(fn (string $tipo): string => self::es('tipos.'.$tipo), array_intersect(self::available($quote, $payer), ['anexo-reparto', 'anexo-revision']))),
        ];
        foreach (array_keys(self::list('areas')) as $area) {
            $values['area_'.$area] = isset($areas[$area]) ? self::YES : null;
        }
        // Whose price it is, each in its own field: a template says one thing or another with the one that is there.
        foreach (Calculator::ORIGINS as $one) {
            $values['precio_'.$one] = $origin === $one ? $price : null;
        }
        foreach ((array) trans('traspasos_documentacion.lista', [], 'es') as $category => $group) {
            $values['documentos_valoracion_'.$category] = self::boxes($group['documentos']);
        }
        for ($i = 1; $i <= self::MAX_PAYERS; $i++) {
            $one = $shared ? $sharing->get($i - 1) : null;
            $values['reparto_'.$i.'_nombre'] = $one === null ? null : (((array) $one->cliente)['nombre'] ?? self::BLANK);
            $values['reparto_'.$i.'_parte'] = $one === null ? null : self::es('partes.'.$one->rol);
            $values['reparto_'.$i.'_cuota'] = $one === null ? null : (filled($one->porcentaje) ? self::percent($one->porcentaje) : self::es('reparto.fijo'));
            $values['reparto_'.$i.'_importe'] = $one === null ? null : self::euros($one->servicio_cents);
        }

        return array_map(self::clean(...), [...$values, ...self::company()]);
    }

    /** @return array<string, mixed> who provides the service, the same in every paper */
    private static function company(): array
    {
        $values = ['clarto_privacidad' => config('clarto.pie_correo.privacidad')];
        foreach ((array) config('clarto.empresa') as $key => $value) {
            $values['clarto_'.$key] = $value;
        }

        return $values;
    }

    /** «1.234,56 €» */
    public static function euros(int $cents): string
    {
        return ($cents < 0 ? '-' : '').number_format(intdiv(abs($cents), 100), 0, ',', '.').sprintf(',%02d €', abs($cents) % 100);
    }

    /**
     * What belongs to one paper only: the formula to the engagement letter, its fixed part to that of the seller, the names
     * of the others to the sharing annex, and that annex says nothing but the shared service.
     *
     * @param  array<string, ?string>  $values
     * @return array<string, ?string>
     */
    private static function only(string $tipo, array $values): array
    {
        $annex = $tipo === 'anexo-reparto';
        foreach (array_keys($values) as $key) {
            $hidden = match (true) {
                $key === 'formula' => ! str_starts_with($tipo, 'encargo-'),
                in_array($key, ['importe_fijo', 'importe_fijo_cerrado'], true) => $tipo !== 'encargo-vendedor',
                preg_match('/^reparto_\d/', $key) === 1 => ! $annex,
                preg_match('/^(revision|area)(_|$)/', $key) === 1, in_array($key, ['exclusiones', 'base', 'iva', 'total', 'anexos'], true) => $annex,
                default => false,
            };
            if ($hidden) {
                $values[$key] = null;
            }
        }

        return $values;
    }

    /**
     * The active version, or the latest draft while there is none.
     *
     * @return array{0: FormTemplate, 1: string}
     */
    private static function template(string $tipo): array
    {
        $versions = FormTemplate::query()->where('key', self::PREFIX.$tipo)->where('source', 'docx')->orderByDesc('version')->get();
        $template = $versions->firstWhere('status', 'activo') ?? $versions->firstWhere('status', 'borrador');
        $bytes = filled($template?->pdf_path) ? Storage::disk(config('firma.disk'))->get($template->pdf_path) : null;
        if ($template === null || blank($bytes)) {
            throw new TransferException('sin_plantilla', ['documento' => __('traspasos_documentos.tipos.'.$tipo)]);
        }

        return [$template, $bytes];
    }

    /**
     * @param  array<string, ?string>  $values
     * @return list<string>
     */
    private static function missing(string $tipo, FormTemplate $template, array $values): array
    {
        $needed = in_array($tipo, self::UNSIGNED, true) ? ['cliente_nombre'] : ['cliente_nombre', 'cliente_nif', 'cliente_domicilio'];
        $empty = array_filter($needed, fn (string $key): bool => blank($values[$key]));
        $others = (clone $template)->forceFill(['fields' => array_values(array_filter((array) $template->fields, fn (array $f): bool => ! in_array($f['key'] ?? null, $needed, true)))]);

        return [...array_values(array_map(fn (string $key): string => __('traspasos_documentos.datos.'.$key), $empty)), ...Signing::missing($others, $values)];
    }

    /** @return array<string, mixed> the review as calculated, when it is this payer who contracts it */
    private static function review(Quote $quote, Payer $payer): array
    {
        $review = (array) ($quote->resultado['revision'] ?? []);

        return ($review['contrata'] ?? null) === $payer->clave ? $review : [];
    }

    /**
     * Only the bracket contracted.
     *
     * @param  array<string, mixed>  $formula
     */
    private static function formula(array $formula): string
    {
        $fixed = $formula['fijo'] ?? null;
        $percent = filled($formula['porcentaje'] ?? null)
            ? self::es('formula.'.$formula['sobre'], ['porcentaje' => self::percent((string) $formula['porcentaje']), 'limite' => self::euros((int) ($formula['limite'] ?? 0))]) : null;
        $text = match (true) {
            $percent === null => self::es('formula.fijo', ['fijo' => self::euros((int) $fixed)]),
            (int) $fixed === 0 => $percent,
            default => self::es('formula.suma', ['fijo' => self::euros((int) $fixed), 'porcentaje' => $percent]),
        };

        return $text.((int) ($formula['minimo'] ?? 0) === 0 ? '' : self::es('formula.minimo', ['minimo' => self::euros((int) $formula['minimo'])]));
    }

    /** @param list<array<string, mixed>> $items */
    private static function excluded(array $items): string
    {
        $items = array_filter($items, fn (array $item): bool => filled($item['importe'] ?? null) && Money::euros((string) $item['importe'])->isPositive());

        return implode(', ', array_map(fn (array $item): string => (self::list('partidas')[$item['concepto'] ?? ''] ?? self::es('partidas.otro')).' '.self::euros(Money::euros((string) $item['importe'])->cents), $items));
    }

    /** @param array<string, mixed> $of */
    private static function address(array $of): string
    {
        $street = trim((string) ($of['direccion'] ?? ''));
        $places = array_unique(array_filter([$of['municipio'] ?? null, $of['provincia'] ?? null], fn (mixed $place): bool => filled($place) && mb_stripos($street, (string) $place) === false));

        return implode(', ', array_filter([$street, ...$places], filled(...)));
    }

    private static function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1 ? rescue(fn (): string => Carbon::parse($value)->format('d/m/Y'), $value, false) : (is_string($value) ? $value : null);
    }

    private static function percent(string $percent): string
    {
        return str_replace('.', ',', str_contains($percent, '.') ? rtrim(rtrim($percent, '0'), '.') : $percent).' %';
    }

    /** @param array<mixed> $items */
    private static function bullets(array $items): string
    {
        return implode(self::BREAK, array_map(fn (string $item): string => '•  '.$item, self::texts($items)));
    }

    /** @param array<mixed> $items */
    private static function boxes(array $items): string
    {
        return implode(self::BREAK, array_map(fn (string $item): string => '□  '.$item, self::texts($items)));
    }

    /** @param array<mixed> $items */
    private static function sentences(array $items): string
    {
        return implode(' ', array_map(fn (string $item): string => Str::ucfirst($item).'.', self::texts($items)));
    }

    /** @param array<mixed> $items */
    private static function sentence(array $items): string
    {
        $text = implode('; ', self::texts($items));

        return $text === '' ? '' : Str::ucfirst($text).'.';
    }

    /**
     * @param  array<mixed>  $items
     * @return list<string>
     */
    private static function texts(array $items): array
    {
        return array_values(array_filter(array_map(fn (mixed $item): string => is_scalar($item) ? rtrim(trim((string) $item), '.') : '', $items), filled(...)));
    }

    /** @return list<string> the {{field}} marks of a text; DocuSeal's own tags, which carry «;», are not among them */
    private static function tags(string $text): array
    {
        preg_match_all('/\{\{[#\/]?([a-zA-Z0-9_]+)\}\}/', $text, $found);

        return array_values(array_unique($found[1]));
    }

    /** Safe inside the document: one line break mark, no control characters and no marks somebody typed in. */
    private static function clean(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }
        $text = (string) preg_replace(['/\{{2,}/', '/\}{2,}/', '/\s*\R\s*/u', '/[\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]/u'], ['{', '}', self::BREAK, ''], trim((string) $value));

        return $text === '' ? null : $text;
    }

    /** @param array<string, string> $replace */
    private static function es(string $key, array $replace = []): string
    {
        return (string) trans('traspasos_documentos.'.$key, $replace, 'es');
    }

    /** @return array<string, string> */
    private static function list(string $key): array
    {
        return (array) trans('traspasos_documentos.'.$key, [], 'es');
    }
}
