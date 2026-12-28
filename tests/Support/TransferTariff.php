<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Transfers\TransferException;
use Closure;

/** An invented fee schedule: none of its figures is, or looks like, a real one. This repository is public. */
final class TransferTariff
{
    /** @return array<string, mixed> */
    public static function values(): array
    {
        return [
            'iva' => '21', 'vigencia_dias' => 30,
            'A' => ['tramos' => [
                ['hasta' => '1000', 'fijo' => '100', 'porcentaje' => null, 'sobre' => null, 'minimo' => null],
                ['hasta' => '2000', 'fijo' => '100', 'porcentaje' => '10', 'sobre' => 'exceso', 'minimo' => null],
                ['hasta' => '20000', 'fijo' => null, 'porcentaje' => '11', 'sobre' => 'total', 'minimo' => '250'],
                ['hasta' => '90000', 'fijo' => '2200', 'porcentaje' => '7', 'sobre' => 'exceso', 'minimo' => null],
                ['hasta' => null, 'fijo' => '7100', 'porcentaje' => '3', 'sobre' => 'exceso', 'minimo' => null],
            ]],
            'B' => ['tramos' => [
                ['hasta' => '1000', 'desde' => '120'],
                ['hasta' => '20000', 'desde' => '310.01'],
                ['hasta' => null, 'desde' => '777.77'],
            ]],
            'C' => ['niveles' => [
                ['clave' => 'focalizada', 'nombre' => 'Revisión focalizada', 'desde' => '1111'],
                ['clave' => 'multidisciplinar', 'nombre' => 'Revisión multidisciplinar', 'desde' => '2222.22'],
                ['clave' => 'especializada', 'nombre' => 'Operación especializada', 'desde' => null],
            ]],
            'suplementos' => [
                ['clave' => 'urgencia', 'nombre' => 'Urgencia', 'tipo' => 'fijo', 'valor' => '33.33', 'modalidades' => ['A', 'B', 'C']],
                ['clave' => 'idioma', 'nombre' => 'Otro idioma', 'tipo' => 'porcentaje', 'valor' => '7.5', 'modalidades' => ['A', 'B']],
            ],
            'hitos' => [
                'A' => [['nombre' => 'Hito inventado A1', 'porcentaje' => '20'], ['nombre' => 'Hito inventado A2', 'porcentaje' => '80']],
                'B' => [['nombre' => 'Hito inventado B1', 'porcentaje' => '45'], ['nombre' => 'Hito inventado B2', 'porcentaje' => '55']],
                'C' => [['nombre' => 'Hito inventado C1', 'porcentaje' => '12.5'], ['nombre' => 'Hito inventado C2', 'porcentaje' => '87.5']],
            ],
            'servicios' => [
                'A' => ['vendedor' => ['Servicio inventado A vendedor'], 'comprador' => ['Servicio inventado A comprador']],
                'B' => ['vendedor' => ['Servicio inventado B vendedor'], 'comprador' => ['Servicio inventado B comprador']],
                'C' => ['Servicio inventado C'],
            ],
            'exclusiones' => ['A' => ['Exclusión inventada A'], 'B' => ['Exclusión inventada B'], 'C' => ['Exclusión inventada C']],
        ];
    }

    /** The reason it is refused for (lang traspasos_motivos), or null when it goes through. */
    public static function refusal(Closure $do): ?string
    {
        try {
            $do();
        } catch (TransferException $e) {
            return $e->reason;
        }

        return null;
    }
}
