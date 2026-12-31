<?php

declare(strict_types=1);

namespace App\Capture;

use App\Acquisition\GhlWhatsApp;
use App\Capture\Models\Event;
use App\Capture\Models\Opportunity;
use App\Capture\Models\Settings;
use App\Casafari\PrivateSellers;
use App\Models\Communication;
use App\Models\User;
use App\Signing\SignatureRequest;
use App\WhatsApp\Phone;
use Illuminate\Support\Facades\DB;

/**
 * The way from advert to mandate. Every change goes through move(), which refuses what makes no sense, writes down why
 * and does what follows from it. Being eligible and being allowed to be written to are two things: nobody is «autorizado»
 * except through grant(), with what allows it. And nobody is «captado» except by signing (mandateSigned).
 */
final class Funnel
{
    public const BOARD = ['detectado', 'clasificado', 'elegible', 'pendiente_permiso', 'autorizado', 'contactado', 'conversacion', 'cualificado', 'cita', 'cita_pendiente', 'negociacion', 'encargo', 'captado'];

    /** Out of the board: one that did not go on, a home that is not for us, and an owner who wants no more from us. */
    public const ASIDE = ['cita_cancelada', 'perdido', 'descartado', 'baja'];

    public const STATES = [...self::BOARD, ...self::ASIDE];

    /** Before anybody has spoken to the owner: the rules may still change their mind. */
    public const EARLY = ['detectado', 'clasificado', 'elegible', 'pendiente_permiso'];

    /** Somebody is already dealing with that owner: no second sequence. */
    public const BUSY = ['contactado', 'conversacion', 'cualificado', 'cita', 'cita_pendiente', 'cita_cancelada', 'negociacion', 'encargo'];

    /** @var array<string, list<string>> what a person can do by hand */
    public const BY_HAND = [
        'detectado' => ['descartado', 'baja'],
        'clasificado' => ['elegible', 'descartado', 'baja'],
        'elegible' => ['pendiente_permiso', 'descartado', 'baja'],
        'pendiente_permiso' => ['conversacion', 'perdido', 'descartado', 'baja'],
        'autorizado' => ['conversacion', 'perdido', 'descartado', 'baja'],
        'contactado' => ['conversacion', 'cualificado', 'perdido', 'descartado', 'baja'],
        'conversacion' => ['cualificado', 'negociacion', 'encargo', 'perdido', 'descartado', 'baja'],
        'cualificado' => ['conversacion', 'negociacion', 'encargo', 'perdido', 'descartado', 'baja'],
        'cita' => ['cita_cancelada', 'negociacion', 'encargo', 'perdido', 'descartado', 'baja'],
        'cita_pendiente' => ['cita_cancelada', 'negociacion', 'encargo', 'perdido', 'descartado', 'baja'],
        'cita_cancelada' => ['cualificado', 'negociacion', 'encargo', 'perdido', 'descartado', 'baja'],
        'negociacion' => ['encargo', 'perdido', 'descartado', 'baja'],
        'encargo' => ['negociacion', 'perdido', 'descartado', 'baja'],
        'captado' => [],
        'perdido' => ['conversacion', 'descartado', 'baja'],
        'descartado' => ['clasificado', 'baja'],
        'baja' => [],
    ];

    /**
     * What the list of private sellers is told of the same owner. The calls to that list are another way of working and go on
     * by themselves: only an appointment, a mandate or the owner saying no counts for both.
     *
     * @return ?array{estado: string, motivo: ?string}
     */
    private static function forTheList(Opportunity $on, string $to, string $why): ?array
    {
        return match (true) {
            in_array($to, ['cita', 'captado'], true) => ['estado' => $to, 'motivo' => null],
            $to === 'perdido' && $why === 'sin_interes' => ['estado' => 'descartado', 'motivo' => 'no_quiere'],
            $to === 'conversacion' && $on->lead?->estado === 'descartado' => ['estado' => 'contactado', 'motivo' => null],   // they write again
            default => null,
        };
    }

    /** @return list<string> */
    public static function options(Opportunity $on): array
    {
        $states = [...self::BY_HAND[$on->estado] ?? [], ...($on->estado === 'perdido' && $on->motivo === 'agencia' ? ['clasificado'] : [])];   // the rules may have got it wrong

        // Whoever asked agencies to stay away does not get in by hand: only by asking for it themselves (grant()).
        return $on->perfil === Profiles::OPPOSED && $on->permiso_en === null ? array_values(array_intersect($states, ['descartado', 'baja', 'clasificado'])) : $states;
    }

    /**
     * @param  bool  $byHand  a person asks for it: only what BY_HAND allows
     * @return bool false when it was already there
     *
     * @throws CaptureException
     */
    public static function move(Opportunity $on, string $to, string $why, bool $byHand = false): bool
    {
        // An opt-out is kept whole (the state, the phone blocked, the data gone) or not at all: whoever told it tells it again.
        return $to === 'baja' ? DB::transaction(fn (): bool => self::change($on, $to, $why, $byHand)) : self::change($on, $to, $why, $byHand);
    }

    /** @throws CaptureException */
    private static function change(Opportunity $on, string $to, string $why, bool $byHand): bool
    {
        $from = null;
        $moved = DB::transaction(function () use ($on, $to, $why, $byHand, &$from): bool {
            $on->setRawAttributes(Opportunity::query()->lockForUpdate()->findOrFail($on->getKey())->getAttributes(), true);
            $from = $on->estado;
            if ($from === $to) {
                return false;
            }
            if ($from === 'baja' || ! in_array($to, self::STATES, true) || ($byHand && ! in_array($to, self::options($on), true))) {
                throw new CaptureException('cambio_imposible');
            }
            if (trim($why) === '') {
                throw new CaptureException('falta_motivo');
            }
            if ($byHand && ($from === 'descartado' || $to === 'clasificado')) {
                $on->analisis = [...($on->analisis ?? []), 'veredicto' => 'particular'];   // a person says the rules got it wrong
            }
            if (isset($on->analisis['propuesta_pendiente'])) {
                $on->analisis = array_diff_key($on->analisis, ['propuesta_pendiente' => 1]);
            }
            $on->forceFill(['estado' => $to, 'motivo' => mb_strimwidth($why, 0, 290, '…'), 'estado_en' => now(), 'revision' => $byHand ? false : $on->revision, 'seguir_en' => in_array($to, ['captado', 'encargo', ...self::ASIDE], true) ? null : $on->seguir_en])->save();
            Event::log($on->team_id, 'estado', $why, $on, $from, $to);
            if (in_array($to, ['captado', 'cita_pendiente', 'negociacion', 'encargo', ...self::ASIDE], true)) {
                self::cancelMessages($on, 'fin_de_secuencia');
            }
            $told = self::forTheList($on, $to, $why);
            if ($on->lead !== null && $told !== null && $on->lead->estado !== $told['estado']) {
                $on->lead->forceFill([...$told, 'contactado_en' => $on->lead->contactado_en ?? now(), 'contactado_por' => $on->lead->contactado_por ?? auth()->id()])->save();
            }

            return true;
        });
        if ($moved) {
            Agenda::follow($on, $to, $byHand);
        }
        if ($moved && (($from === 'encargo' && $to !== 'captado') || $to === 'baja')) {
            Mandates::drop($on);
        }
        if ($moved && $to === 'baja') {
            self::suppress($on);
        }
        if ($moved) {
            Ghl::soon($on);
        }

        return $moved;
    }

    /**
     * Writes first to whoever meets the criteria, as the company's lawyers have validated: nobody has to ask anybody for
     * anything. It is kept as that criterion, never as a permission the owner gave. Whoever had one taken away stays out.
     */
    public static function underCriterion(Settings $settings): int
    {
        $criterion = (string) $settings->get('criterio_contacto');
        $waiting = blank($criterion) ? [] : Opportunity::query()->where('team_id', $settings->team_id)->where('estado', 'pendiente_permiso')->where('origen', 'casafari')
            ->whereNull('permiso_en')->whereDoesntHave('events', fn ($q) => $q->where('tipo', 'permiso'))->with('lead')->lazyById(200);
        $n = 0;
        foreach ($waiting as $on) {
            try {
                self::grant($on, Opportunity::CRITERION, $criterion);
                $n++;
            } catch (CaptureException) {
                // An opt-out, an advert that is gone, somebody who wants no agencies: it stays where it is.
            }
        }

        return $n;
    }

    /**
     * They may be written to on WhatsApp about this. It keeps what allows it, and who says so.
     *
     * @param  bool  $reversed  whoever asked agencies to stay away has asked for information afterwards
     *
     * @throws CaptureException
     */
    public static function grant(Opportunity $on, string $source, string $proof, ?string $until = null, bool $reversed = false): void
    {
        if (! in_array($source, [...Opportunity::CONSENTS, Opportunity::CRITERION], true) || mb_strlen(trim($proof)) < 10) {
            throw new CaptureException('falta_prueba');
        }
        if ($on->perfil === Profiles::OPPOSED && ! ($reversed && in_array($source, ['solicitud', 'escrito'], true))) {
            throw new CaptureException('oposicion_agencias');
        }
        $on->forceFill(['permiso_origen' => $source, 'permiso_prueba' => trim($proof), 'permiso_en' => now(), 'permiso_por' => $source === Opportunity::CRITERION ? null : auth()->id(), 'permiso_caduca' => $until]);
        if (($refusal = $on->refusal()) !== null) {
            throw new CaptureException($refusal);
        }
        DB::transaction(function () use ($on, $source): void {
            $on->save();
            Event::log($on->team_id, 'permiso', 'permiso_'.$source, $on);
            if (in_array($on->estado, self::EARLY, true)) {
                self::move($on, 'autorizado', 'permiso_'.$source);
            }
        });
    }

    /** Everybody has signed a sale mandate (Signing::afterSigned): the home it was made for is won, and no other of that owner. */
    public static function mandateSigned(SignatureRequest $request): void
    {
        $on = Mandates::of($request);
        if ($on !== null) {
            Mandates::signed($on, $request);
        }
    }

    /**
     * How to reach them, when the advert did not say or they have told us. The phone goes to the advert's own row: from
     * there on it is sorted like any other.
     *
     * @throws CaptureException
     */
    public static function reach(Opportunity $on, ?string $phone, ?string $email): void
    {
        if (filled($phone) && $on->phone() === null) {
            $phone = Phone::e164($phone) ?? throw new CaptureException('sin_telefono');
            if (GhlWhatsApp::optedOut($on->team_id, $phone) || PrivateSellers::objected($on->team_id, $phone)) {
                throw new CaptureException('baja');
            }
            $found = ['telefono' => $phone, 'telefono_hash' => PrivateSellers::phoneHash($phone)];
            $on->lead !== null ? $on->lead->forceFill($found)->save() : $on->forceFill([...$found, 'borrar_en' => $on->borrar_en ?? now()->addYear()->toDateString()]);
            $on->telefono_hash = $found['telefono_hash'];
        }
        $on->forceFill(['email' => filled($email) ? mb_strtolower(trim($email)) : null])->save();
    }

    /** The permission is over, but the owner has not asked for more than that. */
    public static function withdraw(Opportunity $on, string $why): void
    {
        $on->forceFill(['permiso_origen' => null, 'permiso_prueba' => null, 'permiso_en' => null, 'permiso_por' => null, 'permiso_caduca' => null])->save();
        Event::log($on->team_id, 'permiso', $why, $on);
        self::cancelMessages($on, 'sin_permiso');
        if ($on->estado === 'autorizado') {
            self::move($on, 'pendiente_permiso', $why);
        }
    }

    public static function cancelMessages(Opportunity $on, string $why): int
    {
        return $on->messages()->where('estado', 'pendiente')->update(['estado' => 'cancelado', 'motivo' => $why, 'updated_at' => now()]);
    }

    /**
     * «No me contactéis»: at once and in every place. No WhatsApp of ours writes to that phone again, CASAFARI's row and
     * every other advert of theirs go, with only a keyed hash left so that no search brings them back, and GoHighLevel is told.
     */
    private static function suppress(Opportunity $on): void
    {
        $lead = $on->lead;
        $why = $on->motivo === 'supresion_pedida' ? 'supresion_pedida' : 'baja_del_propietario';
        DB::transaction(function () use ($on, $lead, $why): void {
            $same = Opportunity::query()->where('team_id', $on->team_id)->where('estado', '!=', 'captado')
                ->where(fn ($q) => $q->whereKey($on->getKey())->when($on->telefono_hash, fn ($q, $hash) => $q->orWhere('telefono_hash', $hash)))->get();
            $phone = $same->map(fn (Opportunity $one): ?string => $one->phone())->filter()->first();
            if ($phone !== null) {
                self::block($on->team_id, $phone);
            }
            if ($lead !== null) {
                PrivateSellers::object($lead);
            }
            foreach ($same as $other) {
                if ($other->estado !== 'baja') {
                    Event::log($other->team_id, 'estado', $why, $other, $other->estado, 'baja');
                }
                $other->appointments()->where('estado', 'confirmada')->update(['estado' => 'cancelada', 'motivo' => 'baja']);
                Mandates::drop($other);
                $other->forceFill(['estado' => 'baja', 'motivo' => $why, 'estado_en' => $other->estado_en ?? now(), 'ghl_baja_pendiente' => $other->ghl_contact_id !== null, 'ghl_intentos' => 0]);
                self::forget($other);
            }
        });
        $on->refresh();
    }

    /**
     * They ask for their data to be deleted, which is more than wanting no more messages: somebody has to answer them within
     * a month. What was signed is kept for as long as the law says, and that is part of the answer.
     */
    public static function erasureAsked(int $teamId, ?string $phoneHash, ?Opportunity $on): void
    {
        $signed = $phoneHash !== null && self::signedBy($teamId, $phoneHash) !== null;
        Notices::toOperators($teamId, __('captacion.avisos.supresion'), implode(' · ', array_filter([$on?->reference(), __('captacion.avisos.supresion_'.($signed ? 'con' : 'sin').'_contrato')])));
    }

    /** The home that owner has signed for, or whose mandate is under way. */
    public static function signedBy(int $teamId, string $phoneHash): ?Opportunity
    {
        return Opportunity::query()->where('team_id', $teamId)->where('telefono_hash', $phoneHash)
            ->where(fn ($q) => $q->whereIn('estado', ['captado', 'encargo'])->orWhereHas('firma', fn ($q) => $q->where('status', 'completada')))
            ->orderByRaw("estado = 'captado' desc")->latest('id')->first();
    }

    /** Nobody writes to that phone again and no search brings it back. Of a client only the first: their file stays. */
    public static function block(int $teamId, string $phone): void
    {
        DB::table('clarto_whatsapp_optouts')->insertOrIgnore(['team_id' => $teamId, 'phone' => $phone, 'source' => 'captacion', 'created_at' => now()]);
        if (! Opportunity::query()->where('team_id', $teamId)->where('telefono_hash', PrivateSellers::phoneHash($phone))->where('estado', 'captado')->exists()) {
            PrivateSellers::objectPhone($teamId, $phone);
        }
    }

    /** Nothing that says who they are stays; the figures do. */
    public static function forget(Opportunity $on): void
    {
        self::cancelMessages($on, 'datos_retirados');
        $on->messages()->whereNotNull('cuerpo')->update(['cuerpo' => null]);
        // What went out through «Comunicaciones» about this home: e-mails to the owner and notices to whoever carries it.
        Communication::query()->where('related_type', $on->getMorphClass())->where('related_id', (string) $on->getKey())->delete();
        Drafts::forget($on);
        $on->forceFill(['lead_id' => null, 'nombre' => null, 'telefono' => null, 'email' => null, 'nota' => null, 'ghl_resumen' => null, 'motivacion' => null, 'encargo' => null, 'propuesta' => null, 'seguir_en' => null, 'permiso_prueba' => null, 'permiso_en' => null, 'permiso_origen' => null])->save();
    }

    /**
     * Someone who did not come from an advert: they asked for information, or are one of us testing.
     *
     * @param  array{nombre?: ?string, telefono: string, ciudad?: ?string, ine?: ?string, perfil?: ?string, prueba?: bool}  $data
     *
     * @throws CaptureException
     */
    public static function add(int $teamId, array $data, ?User $user, string $origin = 'manual'): Opportunity
    {
        $phone = Phone::e164($data['telefono']);
        if ($phone === null) {
            throw new CaptureException('sin_telefono');
        }
        if ($origin === 'manual' && (GhlWhatsApp::optedOut($teamId, $phone) || PrivateSellers::objected($teamId, $phone))) {   // whoever writes to us first does get in
            throw new CaptureException('baja');
        }
        $hash = PrivateSellers::phoneHash($phone);
        if (Opportunity::query()->where('team_id', $teamId)->where('telefono_hash', $hash)->whereNotIn('estado', ['captado', 'perdido', 'descartado', 'baja'])->exists()) {
            throw new CaptureException('ya_existe');
        }
        $on = Opportunity::query()->create(['team_id' => $teamId, 'origen' => $origin, 'nombre' => $data['nombre'] ?? null, 'telefono' => $phone, 'telefono_hash' => $hash,
            'ciudad' => $data['ciudad'] ?? null, 'ine' => $data['ine'] ?? null, 'perfil' => $data['perfil'] ?? 'nuevo', 'prueba' => $data['prueba'] ?? false,
            'estado' => 'elegible', 'estado_en' => now(), 'responsable_id' => $user?->getKey(), 'borrar_en' => now()->addYear()->toDateString()]);
        Event::log($teamId, 'estado', 'alta_'.$origin, $on, null, 'elegible');

        return $on;
    }
}
