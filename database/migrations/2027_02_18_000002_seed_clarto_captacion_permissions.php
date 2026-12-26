<?php

declare(strict_types=1);

use App\Capture\CaptureAccess;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** «Captación automatizada»: its permissions, given to the roles every company already has. Editable from «Roles». */
return new class() extends Migration
{
    public function up(): void
    {
        $permissions = config('permission.table_names.permissions', 'permissions');
        foreach (CaptureAccess::PERMISSIONS as $name) {
            if (! DB::table($permissions)->where('name', $name)->where('guard_name', 'web')->exists()) {
                DB::table($permissions)->insert(['name' => $name, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        CaptureAccess::grantToRoles();
    }

    public function down(): void
    {
        DB::table(config('permission.table_names.permissions', 'permissions'))->whereIn('name', CaptureAccess::PERMISSIONS)->delete();
    }
};
