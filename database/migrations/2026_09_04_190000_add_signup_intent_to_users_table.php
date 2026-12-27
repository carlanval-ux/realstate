<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Written by the identity-core-api registration endpoint. Keeps the name the
 * migration had inside the profiles module, so migrated databases skip it.
 */
return new class() extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'signup_intent')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->string('signup_intent', 20)->nullable()->after('locale');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('signup_intent');
        });
    }
};
