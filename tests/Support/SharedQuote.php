<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Transfers\Fees\Calculator;
use App\Transfers\Models\Payer;
use App\Transfers\Models\Quote;

/** A quote whose fees were shared out when that could still be chosen: written straight to the tables, App\Transfers\Quotes no longer makes one. */
final class SharedQuote
{
    /**
     * @param  array<string, mixed>  $reparto
     * @param  array<string, string>  $names  by the key of the payer
     */
    public static function make(Quote $quote, array $reparto = ['tipo' => 'mitades'], array $names = ['vendedor' => 'Vendedora Ficticia', 'comprador' => 'Comprador Ficticio']): Quote
    {
        $result = Calculator::redistribute($quote->resultado, $reparto);
        $entrada = [...$quote->entrada, 'reparto' => $reparto];
        if ($result['revision'] !== null) {
            $entrada['revision']['contrata'] = $result['revision']['contrata'];
        }
        Quote::query()->whereKey($quote->getKey())->update(['entrada' => json_encode(Calculator::clean($entrada)), 'resultado' => json_encode($result)]);
        Payer::query()->where('quote_id', $quote->getKey())->delete();
        foreach ($result['pagadores'] as $order => $payer) {
            Payer::query()->create(['quote_id' => $quote->getKey(), 'clave' => $payer['clave'], 'rol' => $payer['rol'], 'orden' => $order, 'porcentaje' => $payer['porcentaje'],
                'servicio_cents' => $payer['servicio'], 'revision_cents' => $payer['revision'], 'base_cents' => $payer['base'], 'iva_cents' => $payer['iva'], 'total_cents' => $payer['total'],
                'cliente' => isset($names[$payer['clave']]) ? ['nombre' => $names[$payer['clave']]] : null]);
        }

        return $quote->fresh();
    }
}
