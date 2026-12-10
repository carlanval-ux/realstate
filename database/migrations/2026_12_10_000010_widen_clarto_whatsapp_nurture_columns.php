<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Nutrición sin valoración (WF-14): branches «revision_templada» (17) and the «inicio» event (6) do not fit the original
 * rama (10) and evento (4) columns of the WhatsApp nurture.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clarto_whatsapp_nurture_plans', function (Blueprint $table): void {
            $table->string('rama', 20)->change();
        });
        Schema::table('clarto_whatsapp_nurture_slots', function (Blueprint $table): void {
            $table->string('evento', 10)->change();
        });
    }

    public function down(): void
    {
        // Widening only: nothing to undo safely once revision plans exist.
    }
};
