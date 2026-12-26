<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('clarto_captacion_opportunities', function (Blueprint $table): void {
            $table->string('ghl_fase', 20)->nullable();   // the state both sides last agreed on
            $table->timestamp('ghl_leido_en')->nullable();
            $table->text('ghl_resumen')->nullable();   // encrypted: what its agent found out, for whoever closes
        });
    }

    public function down(): void
    {
        Schema::table('clarto_captacion_opportunities', fn (Blueprint $table) => $table->dropColumn(['ghl_fase', 'ghl_leido_en', 'ghl_resumen']));
    }
};
