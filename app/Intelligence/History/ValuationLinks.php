<?php

declare(strict_types=1);

namespace App\Intelligence\History;

use App\Intelligence\Data\Models\Study;
use App\Intelligence\Data\Models\Transaction;
use App\Valuations\MarketValuation;
use App\Valuations\ValuationRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Every valuation linked to the property it valued (#187), from the new module's own table clarto_ii_valuation_links:
 * the free valuation (clarto_valuation_requests + its current run) and the manual one (clarto_market_valuations) are
 * only read, never written. A valuation finds its property by the request's property_id (set when the opportunity is
 * won), else by the cadastral reference of the dwelling in clarto_property_terms of the same company.
 *
 * deviations() puts each valuation — free, manual, or a validated study of type «valoracion» — next to the closing
 * price of the property (clarto_ii_transactions, origen clarto): the calibration starts from CLARTO's first sale.
 */
final class ValuationLinks
{
    /** Study states whose figure was validated by the team. */
    public const VALIDATED_STUDIES = ['validado', 'compartido'];

    /** @return array{gratuitas: int, manuales: int} links written for a team (or all teams); stale ones are removed */
    public static function sync(?int $teamId = null): array
    {
        $seen = [];
        $counts = ['gratuitas' => 0, 'manuales' => 0];
        ValuationRequest::query()->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))->with('currentRun')->orderBy('id')
            ->each(function (ValuationRequest $r) use (&$seen, &$counts): void {
                $result = (array) ($r->currentRun?->result ?? []);
                [$propertyId, $how] = self::property((int) $r->team_id, $r->property_id, $r->catastro['rc'] ?? $r->property['rc'] ?? null);
                if ($propertyId !== null && ! ($r->currentRun?->simulated ?? true) && is_numeric($result['precio_central'] ?? null)) {   // a simulated run never calibrates
                    $seen[] = self::put("gratuita:{$r->getKey()}", (int) $r->team_id, $propertyId, $how, 'gratuita', ['valuation_request_id' => $r->getKey()],
                        (float) $result['precio_central'], $result['intervalo']['min'] ?? null, $result['intervalo']['max'] ?? null, $r->currentRun->created_at);
                    $counts['gratuitas']++;
                }
            });
        MarketValuation::query()->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))->with('sourceRequest')->orderBy('id')
            ->each(function (MarketValuation $v) use (&$seen, &$counts): void {
                $final = (array) $v->final;
                [$propertyId, $how] = self::property((int) $v->team_id, $v->sourceRequest?->property_id, $v->catastro['rc'] ?? $v->property['rc'] ?? null);
                if ($propertyId !== null && is_numeric($final['precio'] ?? null)) {
                    $seen[] = self::put("manual:{$v->getKey()}", (int) $v->team_id, $propertyId, $how, 'manual', ['market_valuation_id' => $v->getKey()],
                        (float) $final['precio'], $final['minimo'] ?? null, $final['maximo'] ?? null, $v->closed_at ?? $v->updated_at);
                    $counts['manuales']++;
                }
            });
        DB::table('clarto_ii_valuation_links')->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))->whereNotIn('clave', $seen)->delete();

        return $counts;
    }

    /**
     * Each valuation of a sold or let property next to its closing price: deviation = (final − valuation) / valuation.
     *
     * @return list<array{property_id: int, transaction_id: int, tipo: string, referencia: int, valor: float, fecha_valoracion: string, precio_final: float, fecha_cierre: string, desviacion: float}>
     */
    public static function deviations(int $teamId): array
    {
        $out = [];
        $closings = Transaction::query()->where('team_id', $teamId)->where('origen', 'clarto')->whereNotNull('property_id')->orderBy('fecha_cierre')->get();
        foreach ($closings as $t) {
            $valuations = DB::table('clarto_ii_valuation_links')->where('property_id', $t->property_id)->get()
                ->map(fn ($l): array => ['tipo' => $l->tipo, 'referencia' => (int) ($l->valuation_request_id ?? $l->market_valuation_id), 'valor' => (float) $l->valor, 'fecha' => (string) $l->fecha])
                ->merge(Study::query()->where('team_id', $teamId)->where('property_id', $t->property_id)->where('tipo', 'valoracion')->whereIn('estado', self::VALIDATED_STUDIES)->get()
                    ->filter(fn (Study $s): bool => is_numeric($s->resultado['valor'] ?? $s->resultado['precio_central'] ?? null))
                    ->map(fn (Study $s): array => ['tipo' => 'estudio', 'referencia' => (int) $s->getKey(), 'valor' => (float) ($s->resultado['valor'] ?? $s->resultado['precio_central']), 'fecha' => (string) ($s->validado_en ?? $s->updated_at)->toDateString()]));
            foreach ($valuations as $v) {
                if ($v['valor'] > 0 && $v['fecha'] <= $t->fecha_cierre->toDateString()) {
                    $out[] = ['property_id' => (int) $t->property_id, 'transaction_id' => (int) $t->getKey(), 'tipo' => $v['tipo'], 'referencia' => $v['referencia'], 'valor' => $v['valor'],
                        'fecha_valoracion' => $v['fecha'], 'precio_final' => (float) $t->precio, 'fecha_cierre' => $t->fecha_cierre->toDateString(),
                        'desviacion' => round(((float) $t->precio - $v['valor']) / $v['valor'], 4)];
                }
            }
        }

        return $out;
    }

    /** @return array{0: ?int, 1: ?string} property id and how it was found */
    private static function property(int $teamId, mixed $propertyId, mixed $rc): array
    {
        if (is_numeric($propertyId) && DB::table('real_estate_properties')->where('id', $propertyId)->where('team_id', $teamId)->exists()) {
            return [(int) $propertyId, 'ficha'];
        }
        $rc = strtoupper((string) preg_replace('/\s+/', '', (string) $rc));
        if (strlen($rc) !== 20) {
            return [null, null];
        }
        $found = DB::table('clarto_property_terms as t')->join('real_estate_properties as p', 'p.id', '=', 't.property_id')
            ->where('p.team_id', $teamId)->where('t.cadastral_reference', $rc)->orderBy('p.id')->value('p.id');

        return $found === null ? [null, null] : [(int) $found, 'referencia_catastral'];
    }

    /** @param array<string, int> $reference */
    private static function put(string $key, int $teamId, int $propertyId, string $how, string $type, array $reference, float $value, mixed $min, mixed $max, mixed $date): string
    {
        DB::table('clarto_ii_valuation_links')->updateOrInsert(['clave' => $key], [
            'team_id' => $teamId, 'property_id' => $propertyId, 'tipo' => $type, 'enlace' => $how,
            'valuation_request_id' => $reference['valuation_request_id'] ?? null, 'market_valuation_id' => $reference['market_valuation_id'] ?? null,
            'valor' => $value, 'valor_min' => is_numeric($min) ? (float) $min : null, 'valor_max' => is_numeric($max) ? (float) $max : null,
            'fecha' => CarbonImmutable::parse($date ?? now())->toDateString(), 'updated_at' => now(),
        ]);

        return $key;
    }
}
