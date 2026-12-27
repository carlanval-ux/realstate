<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * organizations-teams added this column to a migration that existing databases
 * have already run. Nullable, because existing invitations have no token.
 */
return new class() extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('team_invitations', 'token')) {
            return;
        }

        Schema::table('team_invitations', function (Blueprint $table): void {
            $table->string('token', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        // The column belongs to the module table, which drops it.
    }
};
