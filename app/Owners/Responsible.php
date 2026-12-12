<?php

declare(strict_types=1);

namespace App\Owners;

use App\Communications\Communications;
use App\InboundMail\InboundMailAccess;
use App\Models\User;
use App\Modules\ClartoModules;
use App\WeeklyReport\WeeklySettings;
use Illuminate\Database\Eloquent\Model;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Instructions\Models\Instruction;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * «Persona responsable»: who on the team handles a client, gets their notices and counts their properties and mandates.
 *
 *  - Client: clarto_owner_profiles.responsible_user_id (owner file → Resumen / Editar).
 *  - Property: its own «Agente» (real_estate_properties.agent_id); without one, the responsible of its owner (the party of
 *    its latest mandate). A mandate (Instruction) follows its property, else its party.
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

    /** The property's own agent, else its owner's responsible, else the head of the department. */
    public static function forProperty(Property $property): ?User
    {
        $owner = Party::query()->find(Instruction::query()->where('property_id', $property->getKey())->latest('id')->value('party_id'));

        return User::query()->find($property->agent_id) ?? self::assigned($owner) ?? self::fallback($property->team_id);
    }

    /**
     * SQL of the effective responsible's user id of each row of real_estate_properties (for list columns, filters and
     * statistics): agent, else the owner's responsible, else the head of the department.
     */
    public static function propertySql(int|string|null $teamId): string
    {
        $fallback = (int) (self::fallback($teamId)?->getKey() ?? 0);

        return 'coalesce(real_estate_properties.agent_id, (select op.responsible_user_id from clarto_owner_profiles op where op.party_id = '
            .'(select i.party_id from real_estate_instructions i where i.property_id = real_estate_properties.id order by i.id desc limit 1)), '.($fallback ?: 'null').')';
    }

    /**
     * A WhatsApp to a team member, the same way as the panel's other internal notices: their number in «Informe
     * semanal → Socios», through Comunicaciones (company line, one send per key). Never throws.
     *
     * @return ?string why it was not sent (null: sent)
     */
    public static function whatsApp(int|string $teamId, ?User $user, string $body, string $key, ?Model $related = null): ?string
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
        $sent = rescue(fn () => Communications::send($teamId, null, 'whatsapp', (string) $whatsapp, $body, ['key' => $key, 'source' => 'propietarios', 'related' => $related]), null, report: true);

        return $sent?->status === 'enviado' ? null : __('propietarios.responsable.whatsapp_error', ['name' => $user->name, 'error' => (string) ($sent?->error ?? '—')]);
    }
}
