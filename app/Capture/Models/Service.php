<?php

declare(strict_types=1);

namespace App\Capture\Models;

use App\Capture\CaptureException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;

/**
 * What the company offers the seller, written by the company from the panel. Only those in use are offered. Its fee and its
 * months are where the talk starts: with each owner anything can be agreed, down to nothing.
 *
 * @property string $nombre
 * @property ?float $comision per cent, to the seller; the usual one
 * @property ?float $comision_max up to where it usually goes
 * @property ?int $meses_min the usual ones
 * @property ?int $meses_max
 * @property bool $exclusiva
 * @property string $prorroga one of PropertyTerms::SALE_RENEWALS
 * @property ?float $penalizacion per cent of the price for leaving the exclusive early; null for none
 */
final class Service extends Model
{
    protected $table = 'clarto_captacion_services';

    protected $guarded = ['id'];

    /** The longest mandate that can be agreed. */
    public const MONTHS = 60;

    protected function casts(): array
    {
        return ['comision' => 'float', 'comision_max' => 'float', 'penalizacion' => 'float', 'meses_min' => 'integer', 'meses_max' => 'integer', 'exclusiva' => 'boolean', 'activo' => 'boolean'];
    }

    /** @return Builder<self> those in use whose terms the company has set */
    public static function agreeable(int $teamId): Builder
    {
        return self::query()->where('team_id', $teamId)->where('activo', true)->whereNotNull('comision')->whereNotNull('meses_min');
    }

    /**
     * What was agreed on the call. Without months there is nothing to be exclusive for, nor to leave early.
     *
     * @param  array<string, mixed>  $data  servicio_id, comision, meses, precio and, if known, email
     * @return array{0: self, 1: array<string, mixed>} the service and its terms as they are kept
     *
     * @throws CaptureException
     */
    public static function agreed(int $teamId, array $data): array
    {
        $service = self::agreeable($teamId)->find($data['servicio_id'] ?? null);
        $valid = Validator::make($data, ['comision' => ['required', 'numeric', 'between:0,100'], 'meses' => ['required', 'integer', 'between:0,'.self::MONTHS], 'precio' => ['required', 'numeric', 'min:1000', 'max:99999999'], 'email' => ['nullable', 'email']]);
        if ($service === null || $valid->fails()) {
            throw new CaptureException('condiciones_fuera');
        }
        $exclusive = $service->exclusiva && (int) $data['meses'] > 0;

        return [$service, ['servicio' => $service->nombre, 'alcance' => $service->alcance, 'comision' => (float) $data['comision'], 'meses' => (int) $data['meses'], 'precio' => (float) $data['precio'],
            'exclusiva' => $exclusive, 'prorroga' => $service->prorroga, 'penalizacion' => $exclusive ? $service->penalizacion : null]];
    }
}
