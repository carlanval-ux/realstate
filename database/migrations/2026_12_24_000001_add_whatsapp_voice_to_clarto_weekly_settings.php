<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Informe semanal» by WhatsApp, phase 2 (docs/clarto/informe-semanal-whatsapp-agente.md §3.3): voice notes turned into
 * text by the internal «voz» service. Off by default, per company.
 */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('clarto_weekly_settings', function (Blueprint $table): void {
            $table->boolean('whatsapp_voice')->default(false);   // App\WeeklyReport\VoiceNotes
        });
    }

    public function down(): void
    {
        Schema::table('clarto_weekly_settings', fn (Blueprint $table) => $table->dropColumn('whatsapp_voice'));
    }
};
