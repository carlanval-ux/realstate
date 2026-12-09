<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Acquisition\GhlHandoff;
use App\Modules\ClartoModules;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Inbound cross-system events (CONTRATO-EVENTOS §1–§2): `opportunity.accepted` from GHL opens the owner pre-registration
 * through GhlHandoff, for the tenant (team) that the signing kid belongs to. Off while config('eventos.kids') is empty.
 * Order: header shape and window, size cap, only then the body; HMAC in constant time; uniform 401.
 */
final class EventosController
{
    public function __invoke(Request $request): JsonResponse
    {
        $kids = (array) config('eventos.kids');
        if ($kids === []) {
            return response()->json(['message' => 'No encontrado.'], 404);
        }

        $window = (int) config('eventos.window');
        $max = (int) config('eventos.max_bytes');
        if (! preg_match('/^kid=([A-Za-z0-9._-]{1,64}),t=(\d{1,12}),v1=([0-9a-f]{64})$/', (string) $request->header('Teleco-Signature'), $m)
            || abs(time() - (int) $m[2]) > $window || (int) $request->header('Content-Length', '0') > $max) {
            return self::unauthorised();
        }
        $raw = $request->getContent();
        $envelope = json_decode($raw, true);
        $id = is_array($envelope) ? ($envelope['id'] ?? null) : null;
        if (strlen($raw) > $max || ! is_string($id) || $id === '' || strlen($id) > 64) {
            return self::unauthorised();
        }

        $entry = $kids[$m[1]] ?? null;
        $secret = is_array($entry) ? (string) ($entry['secret'] ?? '') : '';
        $expected = hash_hmac('sha256', $m[2].'.'.$id.'.'.hash('sha256', $raw), $secret !== '' ? $secret : 'sin-kid');   // same work for unknown kids
        $teamId = is_array($entry) ? (int) ($entry['team_id'] ?? 0) : 0;
        if ($secret === '' || $teamId <= 0 || ! hash_equals($expected, $m[3]) || (string) ($envelope['tenant'] ?? '') !== (string) ($entry['tenant'] ?? $teamId)) {
            return self::unauthorised();
        }

        if (($refusal = ClartoModules::refusal(ClartoModules::CAPTACION)) !== null) {
            return response()->json(['message' => $refusal, 'estado' => 'desactivado'], 403);
        }

        $key = $envelope['idempotency_key'] ?? null;
        $opportunity = $envelope['data']['opportunity_id'] ?? null;
        $hops = $envelope['hops'] ?? 0;
        if (($envelope['specversion'] ?? null) !== 'teleco.evt/1' || ($envelope['type'] ?? null) !== 'opportunity.accepted' || ($envelope['source'] ?? null) !== 'ghl'
            || ! is_int($hops) || $hops < 0 || $hops > 3 || ! is_string($key) || $key === '' || strlen($key) > 191
            || ! is_string($opportunity) || ! preg_match('/^[A-Za-z0-9_-]{6,64}$/', $opportunity)) {
            return response()->json(['message' => 'Evento no válido.'], 422);
        }

        $hash = hash('sha256', $raw);
        $existing = fn (): ?object => DB::table('clarto_integration_events')->where('team_id', $teamId)->where('idempotency_key', $key)->first();
        $repeat = fn (object $row): JsonResponse => $row->content_hash === $hash
            ? response()->json(['estado' => 'duplicado'])
            : response()->json(['message' => 'Clave de idempotencia ya usada con otro contenido.'], 409);

        if (($row = $existing()) !== null) {
            return $repeat($row);
        }
        try {
            $rowId = DB::table('clarto_integration_events')->insertGetId(['team_id' => $teamId, 'event_id' => $id, 'idempotency_key' => $key,
                'content_hash' => $hash, 'type' => 'opportunity.accepted', 'result' => 'recibido', 'created_at' => now(), 'updated_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            return $repeat($existing());
        }

        try {
            $result = GhlHandoff::process($opportunity, null, $teamId);
        } catch (Throwable $e) {
            report($e);
            DB::table('clarto_integration_events')->where('id', $rowId)->delete();   // let the sender's retry process it again

            return response()->json(['message' => 'No se ha podido procesar; se reintentará.'], 503);
        }
        DB::table('clarto_integration_events')->where('id', $rowId)->update(['result' => $result['status'], 'updated_at' => now()]);

        $h = $result['handoff'];

        return response()->json([
            'estado' => $result['status'],
            'expediente' => $h->instruction_id ? ['propietario' => $h->party_id, 'inmueble' => $h->property_id, 'encargo' => $h->instruction_id] : null,
        ]);
    }

    private static function unauthorised(): JsonResponse
    {
        return response()->json(['message' => 'No autorizado.'], 401);
    }
}
