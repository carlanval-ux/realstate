<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Modules\ClartoModules;
use App\Valuations\Catastro;
use App\Valuations\GhlValuationSync;
use App\Valuations\Municipalities;
use App\Valuations\ProcessSellerLead;
use App\Valuations\ProcessValuation;
use App\Valuations\Provinces;
use App\Valuations\SellerLead;
use App\Valuations\ValuationDelivery;
use App\Valuations\ValuationEngine;
use App\Valuations\ValuationRequest;
use App\Valuations\ValuationRun;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Liberu\Foundation\Organizations\Models\Team;
use Symfony\Component\HttpFoundation\Response;

/**
 * Website → Liberu valuations API (contract: docs/clarto/valoraciones.md). Server-to-server with X-Valoraciones-Clave;
 * the report itself is served by a signed, expiring link (no login) or, in the panel, to staff allowed to see it.
 */
final class ValoracionesController
{
    public const MODULE = 'valoraciones';

    public function catastro(Request $request, Catastro $catastro): JsonResponse
    {
        if (($refusal = ClartoModules::refusal(self::MODULE)) !== null) {
            return response()->json(['message' => $refusal, 'estado' => 'desactivado'], 403);
        }
        $parcel = $request->input('modo') === 'parcela';   // rustic land («partidas»): polígono + parcela
        $data = $request->validate([
            'modo' => ['nullable', Rule::in(['direccion', 'parcela'])],
            'rc' => ['nullable', 'string', 'max:25'],
            'direccion' => [Rule::requiredIf(! $parcel && blank($request->input('rc'))), 'nullable', 'string', 'max:200'],
            'municipio' => ['required_without_all:rc,municipio_ine', 'nullable', 'string', 'max:120'],
            'municipio_ine' => [Rule::requiredIf($parcel), 'nullable', 'regex:/^\d{5}$/'],
            'poligono' => [Rule::requiredIf($parcel), 'nullable', 'integer', 'min:1', 'max:9999'],
            'parcela' => [Rule::requiredIf($parcel), 'nullable', 'integer', 'min:1', 'max:99999'],
            'provincia' => ['nullable', 'string', 'max:60'],
        ]);

        return response()->json(match (true) {
            $parcel => $catastro->byParcel((string) $data['municipio_ine'], (int) $data['poligono'], (int) $data['parcela']),
            filled($data['rc'] ?? null) => $catastro->byReference((string) $data['rc']),
            default => $catastro->search($data['direccion'] ?? null, $data['municipio'] ?? null, $data['provincia'] ?? null, $data['municipio_ine'] ?? null),
        });
    }

    /** Autocomplete of the form's municipality: official list of the province with INE codes (Municipalities). */
    public function municipalities(Request $request, Catastro $catastro): JsonResponse
    {
        if (($refusal = ClartoModules::refusal(self::MODULE)) !== null) {
            return response()->json(['message' => $refusal, 'estado' => 'desactivado'], 403);
        }
        $data = $request->validate([
            'provincia' => ['required', 'string', 'max:60', function (string $attribute, mixed $value, \Closure $fail): void {
                if (Provinces::code((string) $value) === null) {
                    $fail(__('clarto.valoraciones.provincia_no_valida'));
                }
            }],
            'q' => ['required', 'string', 'min:2', 'max:80'],
        ]);

        return response()->json((new Municipalities($catastro))->search((string) Provinces::code($data['provincia']), $data['q']));
    }

    public function store(Request $request, ValuationEngine $engine): JsonResponse
    {
        $data = $request->validate(self::rules());
        $data['contacto']['telefono'] = \App\WhatsApp\Phone::e164((string) $data['contacto']['telefono']);
        $commercial = (array) ($data['consentimiento']['comercial'] ?? []);
        $data['consentimiento']['comercial'] = [...$commercial,
            'solicitud' => array_key_exists('solicitud', $commercial),   // validated as accepted when present
            'general' => (bool) ($commercial['general'] ?? false)];
        $existing = ValuationRequest::query()->where('request_id', $data['request_id'])->first();
        if ($existing === null && ($refusal = ClartoModules::refusal(self::MODULE)) !== null) {
            return response()->json(['message' => $refusal, 'estado' => 'desactivado'], 403);
        }
        if ($existing === null) {
            // Official municipality (INE): chosen from the list, or resolved here for clients that still send free text.
            [$data['inmueble'], $error] = app(Municipalities::class)->apply($data['inmueble']);
            if ($error !== null) {
                return response()->json(['message' => $error['mensaje'], 'errors' => [$error['campo'] => [$error['mensaje']]], 'sugerencias' => $error['sugerencias']], 422);
            }
        }

        $valuation = Cache::lock('clarto:valoracion-alta:'.$data['request_id'], 30)->block(25, function () use ($data, $request): ValuationRequest {
            $found = ValuationRequest::query()->where('request_id', $data['request_id'])->first();
            if ($found !== null) {
                return $found;
            }
            $property = $data['inmueble'];
            if (! ($property['confirmado_por_usuario'] ?? false)) {
                $property['rc'] = null;   // only a dwelling the visitor confirmed is looked up
            }
            $valuation = ValuationRequest::query()->create([
                'request_id' => $data['request_id'],
                'team_id' => Team::query()->oldest()->value('id'),
                'operation' => $data['operacion'],
                'property' => $property,
                'contact' => $data['contacto'],
                'consent' => $data['consentimiento'],
                'attribution' => $data['atribucion'] ?? null,
                'client_ip' => (string) ($request->header('X-Cliente-Ip') ?: $request->ip()),
                'delivery' => ValuationDelivery::initial(),
            ]);
            $valuation->forceFill(['reference' => 'VAL-'.str_pad((string) $valuation->getKey(), 6, '0', STR_PAD_LEFT)])->save();

            return $valuation;
        });

        // New request, or a retry after an error: calculate (a finished one is returned as it is).
        $isNew = $valuation->wasRecentlyCreated || $valuation->current_run_id === null;
        if ($valuation->current_run_id === null || $valuation->status === 'error') {
            $engine->run($valuation, $isNew ? 'api' : 'reintento');
        }
        $this->processLater($valuation->refresh());

        return response()->json($valuation->refresh()->apiResponse(), $existing === null ? 201 : 200);
    }

    public function show(string $requestId): JsonResponse
    {
        $valuation = ValuationRequest::query()->where('request_id', $requestId)->first();
        if ($valuation === null) {
            return response()->json(['message' => 'No encontrada.'], 404);
        }
        $this->processLater($valuation);

        return response()->json($valuation->apiResponse());
    }

    /** Signed link (web, GHL, e-mail): the report of that run, while the signature is valid. */
    public function signedReport(Request $request, string $requestId, int $run): Response
    {
        $valuation = ValuationRequest::query()->where('request_id', $requestId)->firstOrFail();
        // Links revoked by the team (panel): the signed ones sent before the short links stop working too.
        if ($valuation->report_links_revoked_at !== null) {
            return InformeEnlaceController::page('revocado', 410);
        }
        $response = self::pdf($valuation, $valuation->runs()->where('number', $run)->firstOrFail());
        if (! self::isPreview($request)) {
            $valuation->increment('report_opens');
            dispatch(fn () => (new GhlValuationSync)->reportOpens($valuation->refresh()))->afterResponse();
        }

        return $response;
    }

    /** Panel: staff allowed to see this request (ValuationAccess). */
    public function panelReport(ValuationRequest $valuationRequest, ?int $run = null): Response
    {
        abort_unless(Gate::allows('viewValuation', $valuationRequest), 403);
        $model = $run === null ? $valuationRequest->currentRun : $valuationRequest->runs()->where('number', $run)->first();
        abort_if($model === null, 404);

        return self::pdf($valuationRequest, $model);
    }

    /**
     * L-15: «aperturas del informe» in GHL (the 2nd one raises the temperature). Not a person, so not counted:
     *  - link previews and mail scanners, by user agent (WhatsApp, Facebook/iMessage, bots, Proofpoint, SafeLinks…);
     *  - anything from our own server or network (private or loopback address after Apache's remoteip): WAHA builds the
     *    WhatsApp preview itself when sending, from the VPS, with a random desktop user agent (seen 21/11/2026, VAL-000007);
     *  - browser prefetches (Sec-Purpose / Purpose: prefetch).
     * Shared by the short links (/r/*) and the old signed route. ponytail: user-agent list, extend if needed.
     */
    public static function isPreview(Request $request): bool
    {
        $ip = (string) $request->ip();
        $ownNetwork = $ip === '' || str_starts_with($ip, '127.') || $ip === '::1'
            || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE) === false;
        $prefetch = str_contains(strtolower($request->header('Sec-Purpose', '').' '.$request->header('Purpose', '').' '.$request->header('X-Purpose', '')), 'prefetch')
            || str_contains(strtolower((string) $request->header('X-Moz', '')), 'prefetch');

        return $ownNetwork || $prefetch
            || (bool) preg_match('/whatsapp|facebookexternalhit|facebot|bot|crawler|spider|preview|scanner|proofpoint|mimecast|barracuda|safelinks|curl|wget|python|go-http-client|okhttp|axios|node-fetch/i', (string) $request->userAgent());
    }

    public static function pdf(ValuationRequest $valuation, ValuationRun $run, string $disposition = 'inline'): Response
    {
        abort_if($run->pdf_path === null || ! Storage::disk(ValuationEngine::DISK)->exists($run->pdf_path), 404);

        return response((string) Storage::disk(ValuationEngine::DISK)->get($run->pdf_path), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition.'; filename="CLARTO-estimacion-'.$valuation->reference.'-'.$run->number.'.pdf"',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Summary, GoHighLevel and delivery to the client, queued (the web does not wait); pending steps are retried on every call. */
    /** «¿Quieres vender tu casa en menos de 30 días?»: name, phone, e-mail and where (App\Valuations\SellerLeads). */
    public function seller(Request $request): JsonResponse
    {
        $rules = self::rules();
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'nombre' => $rules['contacto.nombre'], 'email' => $rules['contacto.email'], 'telefono' => $rules['contacto.telefono'],
            'ubicacion' => ['required', 'string', 'max:200'],
            'consentimiento' => ['required', 'array'], 'consentimiento.version' => ['required', 'string', 'max:40'], 'consentimiento.fecha' => ['required', 'date'],
            'atribucion' => ['nullable', 'array'],
        ]);
        $existing = SellerLead::query()->where('request_id', $data['request_id'])->first();
        if ($existing !== null) {
            return response()->json(['referencia' => $existing->reference, 'estado' => 'recibida']);
        }
        if (($refusal = ClartoModules::refusal(self::MODULE)) !== null) {
            return response()->json(['message' => $refusal, 'estado' => 'desactivado'], 403);
        }
        $lead = SellerLead::query()->createOrFirst(['request_id' => $data['request_id']], [
            'team_id' => Team::query()->oldest()->value('id'),
            'name' => trim(strip_tags($data['nombre'])), 'email' => $data['email'], 'phone' => \App\WhatsApp\Phone::e164((string) $data['telefono']),
            'location' => trim(strip_tags($data['ubicacion'])), 'consent' => $data['consentimiento'], 'attribution' => $data['atribucion'] ?? null,
            'client_ip' => (string) ($request->header('X-Cliente-Ip') ?: $request->ip()),
        ]);
        if ($lead->wasRecentlyCreated) {
            $lead->forceFill(['reference' => 'VEN-'.str_pad((string) $lead->getKey(), 6, '0', STR_PAD_LEFT)])->save();
            ProcessSellerLead::dispatch($lead->getKey());
        }

        return response()->json(['referencia' => $lead->reference, 'estado' => 'recibida'], $lead->wasRecentlyCreated ? 201 : 200);
    }

    private function processLater(ValuationRequest $valuation): void
    {
        if ($valuation->current_run_id !== null && (in_array($valuation->ghl_status, ['pendiente', 'error'], true) || ValuationDelivery::pending($valuation))) {
            ProcessValuation::dispatch($valuation->getKey());
        }
    }

    /** @var (\Closure(string, int): (array<int, array<string, mixed>>|false))|null tests only: stands in for dns_get_record() */
    public static ?\Closure $dnsLookup = null;

    /**
     * Laravel's «email:dns», minus its one flaw here: a DNS that does not answer must never block a request. True only
     * when DNS answered that the domain takes no mail: no MX and no A/AAAA (RFC 5321 implicit MX), or a null MX (RFC 7505).
     */
    public static function mailDomainMissing(string $email): bool
    {
        $domain = strtolower(trim(substr((string) strrchr($email, '@'), 1), " .\t"));
        if ($domain === '') {
            return false;   // the «email» rule already refuses it
        }
        $lookup = self::$dnsLookup ?? fn (string $host, int $type): array|false => @dns_get_record($host, $type);
        $mx = $lookup($domain.'.', DNS_MX);
        if ($mx === false) {
            return false;   // timeout / SERVFAIL: accept
        }
        if ($mx !== []) {
            return ! collect($mx)->contains(fn (array $r): bool => ! in_array(trim((string) ($r['target'] ?? '')), ['', '.'], true));
        }
        $address = $lookup($domain.'.', DNS_A | DNS_AAAA);

        return $address === [];
    }

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'request_id' => ['required', 'uuid'],
            'operacion' => ['required', Rule::in(['venta'])],
            'inmueble' => ['required', 'array'],
            'inmueble.rc' => ['nullable', 'string', 'regex:/^[0-9A-Za-z]{20}$/'],
            'inmueble.direccion_confirmada' => ['required', 'string', 'max:255'],
            'inmueble.municipio' => ['required', 'string', 'max:120'],
            'inmueble.municipio_ine' => ['nullable', 'regex:/^\d{5}$/'],   // chosen from GET municipios (Municipalities)
            'inmueble.codigo_postal' => ['nullable', 'regex:/^\d{5}$/'],
            'inmueble.provincia' => ['nullable', 'string', 'max:60'],   // any province, Ceuta or Melilla (App\Valuations\Provinces)
            'inmueble.confirmado_por_usuario' => ['required', 'boolean'],
            'inmueble.tipo' => ['required', Rule::in(['piso', 'casa', 'atico', 'duplex', 'estudio', 'local', 'otro'])],
            'inmueble.superficie_util_m2' => ['nullable', 'numeric', 'min:5', 'max:5000'],
            'inmueble.superficie_construida_m2' => ['nullable', 'numeric', 'min:5', 'max:5000'],
            'inmueble.incluye_elementos_comunes' => ['nullable', 'boolean'],
            'inmueble.dormitorios' => ['nullable', 'integer', 'min:0', 'max:30'],
            'inmueble.banos' => ['nullable', 'integer', 'min:0', 'max:20'],
            'inmueble.planta' => ['nullable', 'string', 'max:10'],
            'inmueble.ascensor' => ['nullable', 'boolean'],
            'inmueble.exterior' => ['nullable', 'boolean'],
            'inmueble.terraza_m2' => ['nullable', 'numeric', 'min:0', 'max:2000'],
            'inmueble.garaje' => ['nullable', Rule::in(['incluido', 'opcional', 'no'])],
            'inmueble.trastero' => ['nullable', 'boolean'],
            'inmueble.conservacion' => ['nullable', Rule::in(['a_reformar', 'buen_estado', 'reformado', 'obra_nueva'])],
            'inmueble.ano_construccion' => ['nullable', 'integer', 'min:1700', 'max:2100'],
            'contacto' => ['required', 'array'],
            'contacto.nombre' => ['required', 'string', 'max:120'],
            'contacto.email' => ['required', 'email', 'max:190', function (string $attribute, mixed $value, \Closure $fail): void {
                if (self::mailDomainMissing((string) $value)) {
                    $fail(__('clarto.valoraciones.email_sin_dominio'));   // «gmial.con»: the report would bounce
                }
            }],
            'contacto.telefono' => ['required', 'string', 'max:30', function (string $attribute, mixed $value, \Closure $fail): void {
                // E.164 (Spain by default: 9 digits starting 6, 7, 8 or 9; other countries with «+»), needed for WhatsApp.
                $e164 = \App\WhatsApp\Phone::e164((string) $value);
                if ($e164 === null || (str_starts_with($e164, '+34') && ! preg_match('/^\+34[6789]\d{8}$/', $e164))) {
                    $fail(__('clarto.valoraciones.telefono_no_valido'));
                }
            }],
            'contacto.canal' => ['nullable', Rule::in(['email', 'telefono', 'whatsapp'])],
            'contacto.franja' => ['nullable', 'string', 'max:60'],
            'contacto.plazo_venta' => ['nullable', Rule::in(array_keys(GhlValuationSync::PLAZOS))],
            'contacto.relacion' => ['nullable', Rule::in(array_keys(GhlValuationSync::RELACIONES))],
            'contacto.comentario' => ['nullable', 'string', 'max:300'],
            'inmueble.en_venta' => ['nullable', Rule::in(['no', 'propietario', 'por_su_cuenta', 'agencia'])],
            'inmueble.ocupacion' => ['nullable', Rule::in(['propietario', 'habitual', 'vacia', 'alquilada'])],
            'consentimiento' => ['required', 'array'],
            'consentimiento.version' => ['required', 'string', 'max:40'],
            'consentimiento.fecha' => ['required', 'date'],
            'consentimiento.comercial' => ['nullable', 'array'],
            'consentimiento.comercial.email' => ['nullable', 'boolean'],
            'consentimiento.comercial.whatsapp' => ['nullable', 'boolean'],
            'consentimiento.comercial.version' => ['nullable', 'string', 'max:40'],
            'consentimiento.comercial.texto_email' => ['nullable', 'string', 'max:500'],
            'consentimiento.comercial.texto_whatsapp' => ['nullable', 'string', 'max:500'],
            'consentimiento.comercial.fecha' => ['nullable', 'date'],
            // Website form of 10/12/2026: (a) «solicitud» is mandatory when sent (the free valuation's conditions: follow-up
            // by e-mail and WhatsApp, also sent as email/whatsapp = true); (b) «general» = any other commercial information.
            // Older forms and other origins do not send them: accepted and stored as false (store()).
            'consentimiento.comercial.solicitud' => ['sometimes', 'accepted'],
            'consentimiento.comercial.general' => ['nullable', 'boolean'],
            'consentimiento.comercial.texto_solicitud' => ['nullable', 'string', 'max:500'],
            'consentimiento.comercial.texto_general' => ['nullable', 'string', 'max:500'],
            'atribucion' => ['nullable', 'array'],
        ];
    }
}
