<?php

declare(strict_types=1);

namespace App\Transfers;

use App\Models\User;
use App\Transfers\Fees\Calculator;
use App\Transfers\Models\Lead;
use App\Transfers\Models\Transfer;
use Illuminate\Support\Facades\DB;

/**
 * Other services of CLARTO for those who take part in a transfer: the only way its screen writes them. It is only a record:
 * it tells nobody, signs nobody up and sends nothing outside. Nobody is passed on without having agreed to it. As in
 * App\Transfers\Transfers, each step checks the company and the permission by itself, with the row of the transfer locked,
 * and leaves a line in its history.
 */
final class Leads
{
    /**
     * Adds one, or changes how it stands. For whom and which service do not change: that is another one.
     *
     * @param  array<string, mixed>  $datos  party_id and servicio (only when added), estado, consentimiento, consentimiento_el, nota and motivo; when changed, only what is given
     * @param  ?string  $mark  Lead::mark() of what was on screen
     *
     * @throws TransferException
     */
    public static function save(Transfer $transfer, User $by, array $datos, ?Lead $lead = null, ?string $mark = null): Lead
    {
        return DB::transaction(function () use ($transfer, $by, $datos, $lead, $mark): Lead {
            Transfers::lock($transfer, $by);
            $lead = $lead === null ? self::blank($transfer, $by, $datos) : self::row($transfer, $lead, $mark);
            $datos += $lead->only(['estado', 'consentimiento', 'consentimiento_el', 'nota', 'motivo']);

            $lead->estado = Transfers::value(Lead::STATES, $datos['estado']) ?? throw new TransferException('datos_no_validos');
            $lead->nota = Calculator::text($datos['nota'], 1000);
            $lead->motivo = $lead->estado === 'perdida' ? Calculator::text($datos['motivo'], 500) ?? throw self::no('sin_motivo') : null;
            self::agree($lead, $datos['consentimiento'], $datos['consentimiento_el']);
            if ($lead->consentimiento === null && $lead->isDirty('estado') && in_array($lead->estado, Lead::AGREED, true)) {
                throw self::no('sin_consentimiento');
            }
            if ($lead->estado === 'derivada' && $lead->isDirty('estado') && ! self::takesPart($transfer, $lead->party_id)) {
                throw self::no('no_participa');
            }
            if ($lead->estado !== 'perdida' && $transfer->leads()->whereKeyNot($lead->getKey() ?? 0)->where('party_id', $lead->party_id)->where('servicio', $lead->servicio)->where('estado', '!=', 'perdida')->lockForUpdate()->exists()) {
                throw self::no('repetida', ['cual' => $lead->label()]);
            }

            if ($lead->isDirty()) {
                $agreed = $lead->consentimiento !== null && $lead->isDirty(['consentimiento', 'consentimiento_el']);
                $what = $lead->exists ? 'servicio_cambiado' : 'servicio_anadido';
                $lead->save();
                self::log($transfer, $by, $what, $lead, __('traspasos_servicios.estados.'.$lead->estado));
                if ($agreed) {
                    self::log($transfer, $by, 'servicio_consentimiento', $lead, __('traspasos_servicios.formas.'.$lead->consentimiento).', '.$lead->consentimiento_el?->format('d/m/Y'));
                }
            }

            return $lead;
        });
    }

    /** They no longer agree. What had been passed on goes back; what they had already taken on stays, with nothing else to be passed on. */
    public static function withdraw(Transfer $transfer, User $by, Lead $lead, ?string $mark = null): Lead
    {
        return DB::transaction(function () use ($transfer, $by, $lead, $mark): Lead {
            Transfers::lock($transfer, $by);
            $lead = self::row($transfer, $lead, $mark);
            if ($lead->consentimiento === null) {
                throw self::no('ha_cambiado');
            }
            $lead->forceFill(['consentimiento' => null, 'consentimiento_el' => null, 'estado' => $lead->estado === 'derivada' ? 'interesado' : $lead->estado]);
            self::log($transfer, $by, 'servicio_retirado', $lead, __('traspasos_servicios.estados.'.$lead->estado));
            $lead->save();

            return $lead;
        });
    }

    /** @param  array<string, mixed>  $datos */
    private static function blank(Transfer $transfer, User $by, array $datos): Lead
    {
        $party = filter_var($datos['party_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
        if (! self::takesPart($transfer, $party)) {
            throw self::no('participante');
        }

        return new Lead(['transfer_id' => $transfer->getKey(), 'party_id' => $party, 'user_id' => $by->getKey(),
            'servicio' => Transfers::value(Lead::SERVICES, $datos['servicio'] ?? null) ?? throw new TransferException('datos_no_validos')]);
    }

    private static function takesPart(Transfer $transfer, int $party): bool
    {
        return $transfer->people()->where('party_id', $party)->whereHas('party')->exists();
    }

    private static function row(Transfer $transfer, Lead $lead, ?string $mark): Lead
    {
        $row = $transfer->leads()->whereKey($lead->getKey())->lockForUpdate()->first() ?? throw self::no('ha_cambiado');

        return $mark === null || $mark === $row->mark() ? $row : throw self::no('ha_cambiado');
    }

    /** How and when they agreed, both or neither. It is not emptied here: taking it back is a step of its own. */
    private static function agree(Lead $lead, mixed $way, mixed $date): void
    {
        $way = Transfers::value(Lead::WAYS, $way);
        $date = $date instanceof \DateTimeInterface ? $date->format('Y-m-d') : Transfers::value('fecha', $date);
        if ($way === null && $lead->consentimiento !== null) {
            throw self::no('retirar_aparte');
        }
        if (($way === null) !== ($date === null) || ($date !== null && $date > now('Europe/Madrid')->toDateString())) {
            throw self::no('consentimiento_incompleto');
        }
        $lead->forceFill(['consentimiento' => $way, 'consentimiento_el' => $date]);
    }

    private static function log(Transfer $transfer, User $by, string $que, Lead $lead, string $detail): void
    {
        $transfer->log($que, $by, ['lead_id' => $lead->getKey(), 'nota' => $lead->label().' · '.$detail, 'motivo' => $lead->motivo]);
        $transfer->save();
    }

    /** @param  array<string, string>  $replace */
    private static function no(string $reason, array $replace = []): TransferException
    {
        return new TransferException('traspasos_servicios.motivos.'.$reason, $replace);
    }
}
