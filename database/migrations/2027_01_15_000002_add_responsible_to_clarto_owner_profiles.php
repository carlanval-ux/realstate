<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Persona responsable» of a client (App\Owners\Responsible): the team member their notices go to (else the head of the
 * department, config clarto.responsable_venta) and who their properties and mandates count for in the statistics.
 * No FK, like real_estate_properties.agent_id: users sit behind a swappable model.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clarto_owner_profiles', function (Blueprint $table): void {
            $table->unsignedBigInteger('responsible_user_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('clarto_owner_profiles', function (Blueprint $table): void {
            $table->dropIndex(['responsible_user_id']);
            $table->dropColumn('responsible_user_id');
        });
    }
};
