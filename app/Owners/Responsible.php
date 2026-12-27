<?php

declare(strict_types=1);

namespace App\Owners;

use App\Capture\Clock;
use App\Communications\Communications;
use App\InboundMail\InboundMailAccess;
use App\Models\User;
use App\Modules\ClartoModules;
use App\WeeklyReport\WeeklySettings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Instructions\Models\Instruction;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * «Persona responsable»: who on the team handles a client, gets their notices and counts their properties and mandates.
 *
 *  - Client: clarto_owner_profiles.responsible_user_id (owner file → Resumen / Editar).
 *  - Property: its own «Agente» (real_estate_properties.agent_id); without one, the team member its contributing
 *    collaborator belongs to; else the responsible of its owner (the party of its latest mandate). A mandate (Instruction) follows its property, else its party.
 *  - Nobody assigned: the head of the department, config clarto.responsable_venta (Susel), else the team's owner.
 */
final class Responsible
{
    /** @return array<int, string> id => name of the team's staff (the same list as «Correo entrante» assignments) */
    public static function options(int|string|null $teamId): array
    {
        return $teamId === null ? [] : InboundMailAccess::assignableUsers($teamId);
    }

    /** The head of the department: the user configured by id or e-mail, else the team's owner. */
    public static function fallback(int|string|null $teamId): ?User
    {
        $who = config('clarto.responsable_venta');
        $user = blank($who) ? null : User::query()->where(is_numeric($who) ? 'id' : 'email', $who)->first();

        return $user ?? User::query()->find(Team::query()->find($teamId)?->user_id);
    }

    /** Who is assigned to this client, if anyone. */
    public static function assigned(?Party $party): ?User
    {
        $id = $party === null ? null : OwnerProfile::query()->where('party_id', $party->getKey())->value('responsible_user_id');

        return $id === null ? null : User::query()->find($id);
    }

    public static function forParty(?Party $party, int|string|null $teamId = null): ?User
    {
        return self::assigned($party) ?? self::fallback($party?->team_id ?? $teamId);
    }

    /** The property's own agent, else its collaborator's team member, else its owner's responsible, else the head of the department. */
    public static function forProperty(Property $property): ?User
    {
        $owner = Party::query()->find(Instruction::query()->where('property_id', $property->getKey())->latest('id')->value('party_id'));
        $collaboratorOwner = DB::selectOne('select '.self::collaboratorOwnerSql('?').' as id', [$property->getKey(), $property->getKey()])?->id;

        return User::query()->find($property->agent_id) ?? User::query()->find($collaboratorOwner) ?? self::assigned($owner) ?? self::fallback($property->team_id);
    }

    /**
     * SQL of the effective responsible's user id of each row of real_estate_properties (for list columns, filters and
     * statistics): agent, else the team member the contributing collaborator belongs to (clarto_collaborators.owner_id:
     * whatever a collaborator brings in is theirs), else the owner's responsible, else the head of the department.
     */
    public static function propertySql(int|string|null $teamId): string
    {
        $fallback = (int) (self::fallback($teamId)?->getKey() ?? 0);

        return 'coalesce(real_estate_properties.agent_id, '.self::collaboratorOwnerSql('real_estate_properties.id').', '
            .'(select op.responsible_user_id from clarto_owner_profiles op where op.party_id = '
            .'(select i.party_id from real_estate_instructions i where i.property_id = real_estate_properties.id order by i.id desc limit 1)), '.($fallback ?: 'null').')';
    }

    /**
     * SQL of the team member (clarto_collaborators.owner_id) of the collaborator who contributed a property: its live
     * «aportado» link first (else the latest), else the collaborator it was imported from. $propertyId is used twice.
     */
    private static function collaboratorOwnerSql(string $propertyId): string
    {
        return '(select c.owner_id from clarto_collaborators c where c.id = coalesce('
            ."(select cp.collaborator_id from clarto_collaborator_properties cp where cp.property_id = {$propertyId} and cp.relation = 'aportado' order by cp.revoked_at is not null, cp.id desc limit 1), "
            ."(select ip.collaborator_id from clarto_imported_properties ip where ip.property_id = {$propertyId} order by ip.id desc limit 1)))";
    }

    /**
     * A WhatsApp to a team member, the same way as the panel's other internal notices: their number in «Informe
     * semanal → Socios», through Comunicaciones (company line, one send per key). Never throws. Nobody is written to at
     * night, on a weekend or on a holiday: it waits for the next working day to start.
     *
     * @param  bool  $anytime  its hour was chosen in the panel
     * @return ?string why it was not sent (null: sent, or waiting for working hours)
     */
    public static function whatsApp(int|string $teamId, ?User $user, string $body, string $key, ?Model $related = null, bool $anytime = false): ?string
    {
        if ($user === null) {
            return __('propietarios.responsable.sin_responsable');
        }
        $whatsapp = WeeklySettings::forTeam($teamId)->partner((int) $user->getKey())['whatsapp'] ?? null;
        if (blank($whatsapp)) {
            return __('propietarios.responsable.sin_whatsapp', ['name' => $user->name]);
        }
        if (($refusal = ClartoModules::refusal(ClartoModules::WHATSAPP)) !== null) {
            return $refusal;
        }
        if (! $anytime && ! Clock::open(now(), ...Clock::TEAM)) {
            dispatch(fn () => self::whatsApp($teamId, $user, $body, $key, $related, true))->afterCommit()->delay(Clock::next(now(), ...Clock::TEAM));

            return null;
        }
        $sent = rescue(fn () => Communications::send($teamId, null, 'whatsapp', (string) $whatsapp, $body, ['key' => $key, 'source' => 'propietarios', 'related' => $related]), null, report: true);

        return $sent?->status === 'enviado' ? null : __('propietarios.responsable.whatsapp_error', ['name' => $user->name, 'error' => (string) ($sent?->error ?? '—')]);
    }
}
