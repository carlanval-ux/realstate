<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Inteligencia inmobiliaria», block 5 (#196): the documents generated from a validated study and their public links,
 * with the same scheme as clarto_valuation_report_links (only the SHA-256 of a 128-bit code, expiry, revocation,
 * opens), in a table of its own: the valuation's table is not touched. A row without code_hash is a document waiting
 * for the professional review; approving it issues the code and archives copies in the property's and owner's files.
 */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::create('clarto_ii_document_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->index();
            $table->foreignId('study_id')->constrained('clarto_ii_studies')->cascadeOnDelete();
            $table->unsignedInteger('study_version');
            $table->string('documento', 30);                 // estudio_mercado | informe_valoracion | dosier_propietario
            $table->string('idioma', 2);                     // es | va | en | tr
            $table->string('pdf_path');                      // private disk
            $table->string('pdf_sha256', 64);
            $table->string('huella', 64);                    // fingerprint of the study data the PDF shows
            $table->string('code_hash', 64)->nullable()->unique(); // null = waiting for review
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('revoked_by')->nullable();
            $table->unsignedSmallInteger('comparables_retirados')->default(0); // left out for clients (inteligencia.documentos.procedencias_no_cliente)
            $table->unsignedInteger('opens')->default(0);
            $table->timestamp('last_opened_at')->nullable();
            $table->unsignedBigInteger('property_document_id')->nullable(); // clarto_documents copy on the property
            $table->unsignedBigInteger('party_document_id')->nullable();    // clarto_documents copy on the owner
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('revisado_por')->nullable();         // the professional who reviewed and approved it
            $table->timestamp('revisado_en')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clarto_ii_document_links');
    }
};
