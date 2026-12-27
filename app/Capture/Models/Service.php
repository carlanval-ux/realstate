<?php

declare(strict_types=1);

namespace App\Capture\Models;

use App\Capture\CaptureException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;

/**
 * What the company offers the seller, written by the company from the panel. Only those in use are offered.
 *
 * @property string $nombre
 * @property ?float $comision per cent, to the seller
 * @property ?float $comision_max up to where it can be agreed; null when it is not negotiated
 * @property ?int $meses_min
 * @property ?int $meses_max
 * @property bool $exclusiva
 * @property string $prorroga one of PropertyTerms::SALE_RENEWALS
 * @property ?float $penalizacion per cent of the price for leaving the exclusive early; null for none
 */
final class Service extends Model
{
    protected $table = 'clarto_captacion_services';

    protected $guarded = ['id'];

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
     * What was agreed on the call, within the limits the company has set. Outside them nothing goes out to the owner.
     *
     * @param  array<string, mixed>  $data  servicio_id, comision, meses, precio and, if known, email
     * @return array{0: self, 1: array<string, mixed>} the service and its terms as they are kept
     *
     * @throws CaptureException
     */
    public static function agreed(int $teamId, array $data): array
    {
        $service = self::agreeable($teamId)->find($data['servicio_id'] ?? null);
        $valid = Validator::make($data, ['comision' => ['required', 'numeric'], 'meses' => ['required', 'integer'], 'precio' => ['required', 'numeric', 'min:1000', 'max:99999999'], 'email' => ['nullable', 'email']]);
        if ($service === null || $valid->fails() || ! $service->allows((float) $data['comision'], (int) $data['meses'])) {
            throw new CaptureException('condiciones_fuera');
        }

        return [$service, ['servicio' => $service->nombre, 'alcance' => $service->alcance, 'comision' => (float) $data['comision'], 'meses' => (int) $data['meses'], 'precio' => (float) $data['precio'],
            'exclusiva' => $service->exclusiva, 'prorroga' => $service->prorroga, 'penalizacion' => $service->exclusiva ? $service->penalizacion : null]];
    }

    /** Whether whoever closes may agree on that: the company sets the limits, not the call. */
    public function allows(float $commission, int $months): bool
    {
        return $this->comision !== null && $this->meses_min !== null
            && $commission >= $this->comision && $commission <= ($this->comision_max ?? $this->comision)
            && $months >= $this->meses_min && $months <= ($this->meses_max ?? $this->meses_min);
    }
}
