<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «CASAFARI › Particulares»: the day to call again and why a private seller was discarded (owner, 24/12/2026). */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('clarto_casafari_leads', function (Blueprint $table): void {
            $table->date('volver_en')->nullable()->index();
            $table->string('motivo', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('clarto_casafari_leads', function (Blueprint $table): void {
            $table->dropIndex(['volver_en']);
            $table->dropColumn(['volver_en', 'motivo']);
        });
    }
};
