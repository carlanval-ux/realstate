<?php

declare(strict_types=1);

use App\Transfers\TransferAccess;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** «Traspasos»: the permissions of the file. Only these are given: the earlier ones may have been taken away by hand. */
return new class() extends Migration
{
    private const NEW = [TransferAccess::FINANCE, TransferAccess::REVIEW, TransferAccess::SIGN];

    public function up(): void
    {
        $permissions = config('permission.table_names.permissions', 'permissions');
        foreach (self::NEW as $name) {
            if (! DB::table($permissions)->where('name', $name)->where('guard_name', 'web')->exists()) {
                DB::table($permissions)->insert(['name' => $name, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        TransferAccess::grantToRoles(only: self::NEW);
    }

    public function down(): void
    {
        DB::table(config('permission.table_names.permissions', 'permissions'))->whereIn('name', self::NEW)->delete();
    }
};
