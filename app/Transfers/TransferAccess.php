<?php

declare(strict_types=1);

namespace App\Transfers;

use App\Intelligence\IntelligenceAccess;
use App\Modules\ClartoModules;
use App\Transfers\Models\Quote;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Who does what in «Traspasos», on the roles each company already has. Permissions are looked up as those of
 * «Inteligencia inmobiliaria» are: through a role in that company; its administration always passes. The fee schedule is
 * confidential: calculating a quote does not let anybody see it.
 */
final class TransferAccess
{
    public const MODULE = 'traspasos';

    /** The calculator and their own quotes. */
    public const CALCULATE = 'traspasos.calcular';

    /** The fee schedule and its versions, and the formula behind a quote. */
    public const RATES = 'traspasos.tarifas_ver';

    /** New versions of the fee schedule and approving them. */
    public const EDIT_RATES = 'traspasos.tarifas_editar';

    /** Every quote of the company, and prices raised or set by hand. */
    public const ADJUST = 'traspasos.ajustar';

    /** Discounts, their own or those somebody asks for. */
    public const DISCOUNT = 'traspasos.descuentos';

    public const PERMISSIONS = [self::CALCULATE, self::RATES, self::EDIT_RATES, self::ADJUST, self::DISCOUNT];

    /** @var array<string, list<string>> «analista» has none on purpose */
    public const ROLE_PERMISSIONS = [
        IntelligenceAccess::SALES => [self::CALCULATE],
        IntelligenceAccess::MANAGER => [self::CALCULATE, self::RATES, self::ADJUST, self::DISCOUNT],
        'admin' => self::PERMISSIONS,
    ];

    /** The module is on and the person holds any of the permissions in that company. */
    public static function allows(?object $user, int|string|null $teamId, string ...$permissions): bool
    {
        if (! ClartoModules::switchedOn(self::MODULE)) {
            return false;
        }
        foreach ($permissions as $permission) {
            if (IntelligenceAccess::allows($user, $teamId, $permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What that person may see: every quote of the company, or only the ones they carry.
     *
     * @param  Builder<Quote>  $query
     * @return Builder<Quote>
     */
    public static function limit(Builder $query, ?object $user, int|string|null $teamId): Builder
    {
        $query->where('team_id', $teamId);

        return self::allows($user, $teamId, self::ADJUST) ? $query : $query->where('user_id', $user?->getKey() ?? 0);
    }

    /** Gives each role its set, in one company or in all. A role that does not exist is not created. */
    public static function grantToRoles(int|string|null $teamId = null): void
    {
        $ids = DB::table(config('permission.table_names.permissions', 'permissions'))->whereIn('name', self::PERMISSIONS)->where('guard_name', 'web')->pluck('id', 'name');
        foreach (self::ROLE_PERMISSIONS as $role => $permissions) {
            $roles = DB::table(config('permission.table_names.roles', 'roles'))->where('name', $role)->where('guard_name', 'web')
                ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))->pluck('id');
            foreach ($roles as $roleId) {
                IntelligenceAccess::grant($roleId, $ids->only($permissions)->values()->all());
            }
        }
        rescue(fn () => app(PermissionRegistrar::class)->forgetCachedPermissions(), report: false);
    }
}
