<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «CASAFARI › Particulares»: the day to call again, why one was discarded and the town of each advert (owner, 24/12/2026). */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('clarto_casafari_leads', function (Blueprint $table): void {
            $table->date('volver_en')->nullable()->index();
            $table->string('motivo', 20)->nullable();
            $table->unsignedBigInteger('location_id')->nullable()->index();   // CASAFARI's, to ask for the town
            $table->string('ciudad', 120)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('clarto_casafari_leads', function (Blueprint $table): void {
            $table->dropIndex(['volver_en']);
            $table->dropIndex(['location_id']);
            $table->dropIndex(['ciudad']);
            $table->dropColumn(['volver_en', 'motivo', 'location_id', 'ciudad']);
        });
    }
};
