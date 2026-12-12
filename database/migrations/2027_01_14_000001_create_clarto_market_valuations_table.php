<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Valoraciones manuales» (valoración ajustada a mercado): the expert survey (peritaje), the AI proposal, the auditor's
 * final figures and who changed what. Optionally born from an automatic request (source_request_id), which is never
 * modified. Only adds a table.
 */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::create('clarto_market_valuations', function (Blueprint $table): void {
            $table->id();
            $table->string('reference', 20)->nullable()->unique();         // VM-000001
            $table->unsignedBigInteger('team_id')->index();
            $table->unsignedBigInteger('source_request_id')->nullable()->index();   // clarto_valuation_requests.id
            $table->string('status', 20)->default('peritaje');           // peritaje | propuesta | cerrada
            $table->string('operation', 20)->default('venta');           // venta | alquiler
            $table->json('property');                 // address, INE municipality, RC, type, floor, surfaces (same keys as the automatic one)
            $table->json('catastro')->nullable();     // Catastro answer (App\Valuations\Catastro)
            $table->json('survey')->nullable();       // peritaje: every field of the paper sheet
            $table->json('owners')->nullable();       // owners' names and DNI (personal data: never sent to the AI)
            $table->json('finances')->nullable();     // estudio financiero (personal data: never sent to the AI)
            $table->json('baseline')->nullable();     // the automatic estimate at the moment of the proposal (InHouseEstimator)
            $table->json('ai_proposal')->nullable();  // validated AI answer
            $table->string('ai_model')->nullable();
            $table->timestamp('ai_at')->nullable();
            $table->json('final')->nullable();        // auditor's figures and adjustments
            $table->json('historial')->nullable();    // who changed what: [{fecha, user_id, usuario, campo, ia, antes, despues}]
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('auditor_id')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clarto_market_valuations');
    }
};
