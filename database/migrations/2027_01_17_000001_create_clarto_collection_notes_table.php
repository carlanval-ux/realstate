<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Notas» de cobro (App\Albaranes\CollectionNote): the expected charge of a signed mandate, before the albarán.
 * prevista → convertida (albaran_id) | perdida (lost_on, lost_reason). Never deleted. One note per signed document
 * (unique signature_request_id): a repeated webhook does not create a second one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clarto_collection_notes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('team_id')->index();
            $table->string('number', 30)->unique();                          // NOTA-2026-00001
            $table->unsignedBigInteger('party_id')->index();                 // cliente
            $table->unsignedBigInteger('property_id')->nullable()->index();
            $table->unsignedBigInteger('instruction_id')->nullable()->index();
            $table->unsignedBigInteger('signature_request_id')->nullable()->unique();   // encargo firmado; null = nota manual
            $table->string('origin', 20);                                    // alquiler | venta | manual
            $table->string('payer', 20)->default('propiedad');               // propiedad | comprador | inquilino
            $table->string('concept', 500);
            $table->decimal('base_amount', 12, 2)->nullable();               // sin IVA; null = no se pudo calcular
            $table->decimal('vat_pct', 5, 2)->default(21);
            $table->string('amount_warning', 500)->nullable();               // por qué falta el importe
            $table->date('issued_on');
            $table->string('status', 20)->default('prevista')->index();      // prevista | convertida | perdida
            $table->unsignedBigInteger('albaran_id')->nullable()->index();
            $table->timestamp('converted_at')->nullable();
            $table->date('lost_on')->nullable();
            $table->text('lost_reason')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clarto_collection_notes');
    }
};
