<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Informe semanal» by WhatsApp (docs/clarto/informe-semanal-whatsapp-agente.md, phase 1): two switches per company,
 * off by default, and the conversation state of each partner's update of the week.
 */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('clarto_weekly_settings', function (Blueprint $table): void {
            $table->boolean('whatsapp_agent')->default(false);   // partners fill the five steps by WhatsApp
            $table->boolean('whatsapp_ai')->default(false);      // the panel's free AI polishes and splits their text
            $table->json('whatsapp_only')->nullable();           // trial: only these partners (user ids); empty = all
        });
        Schema::table('clarto_weekly_updates', function (Blueprint $table): void {
            $table->json('chat')->nullable();                    // App\WeeklyReport\WeeklyChat state
        });
    }

    public function down(): void
    {
        Schema::table('clarto_weekly_updates', fn (Blueprint $table) => $table->dropColumn('chat'));
        Schema::table('clarto_weekly_settings', fn (Blueprint $table) => $table->dropColumn(['whatsapp_agent', 'whatsapp_ai', 'whatsapp_only']));
    }
};
