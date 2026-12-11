<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Formulario del propietario»: a short link (https://panel…/alta/{code}, 8 characters) where an owner registers or fills in their own data and
 * those of the property, accepts the privacy policy and, on sending, their file is updated and the owner contract goes
 * out for signature. Only the code's SHA-256 is stored; the link expires and works once.
 */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::create('clarto_owner_intakes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->index();
            $table->foreignId('party_id')->nullable()->index();   // null: «Link de registro», the file is created on sending
            $table->foreignId('property_id')->nullable();
            $table->foreignId('instruction_id')->nullable();
            $table->string('code_hash', 64)->unique();
            $table->string('channel', 20)->nullable();
            $table->foreignId('sent_by')->nullable();
            $table->timestamp('expires_at');
            $table->unsignedInteger('failed_attempts')->default(0);
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('used_at')->nullable();
            $table->json('answers')->nullable();            // what the owner sent (evidence)
            $table->json('changed_fields')->nullable();     // which data of the file / property changed
            $table->timestamp('privacy_accepted_at')->nullable();
            $table->string('privacy_version', 20)->nullable();
            $table->timestamp('withdrawal_informed_at')->nullable();
            $table->boolean('early_start_requested')->nullable();   // TRLGDCU arts. 97 and 98.8: start before the 14 days
            $table->string('outcome', 30)->nullable();      // firma_enviada | sin_plantilla | error_firma
            $table->text('outcome_detail')->nullable();
            $table->foreignId('signature_request_id')->nullable();
            $table->timestamps();
        });

        Schema::table('clarto_property_terms', function (Blueprint $table): void {
            $table->string('expenses_included', 500)->nullable();   // «Gastos incluidos en la renta»
        });
    }

    public function down(): void
    {
        Schema::table('clarto_property_terms', function (Blueprint $table): void {
            $table->dropColumn('expenses_included');
        });
        Schema::dropIfExists('clarto_owner_intakes');
    }
};
