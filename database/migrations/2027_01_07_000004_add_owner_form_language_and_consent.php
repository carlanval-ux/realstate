<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Proof of consent that stands on its own (RGPD art. 7.1): the owner form keeps, per sending, the language it was shown
 * in, who the link went to (masked) and the full consent record (texts shown and their SHA-256, link, IP, browser).
 * The owner file's «Prueba del consentimiento» becomes text: each acceptance is added below, never replaced.
 * A form can carry courtesy translations (EN, TR: Word documents with the same {{keys}}), e-mailed with the contract
 * to an owner who used the form in that language; only the Spanish document is signed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clarto_owner_intakes', function (Blueprint $table): void {
            $table->string('locale', 5)->nullable()->after('channel');
            $table->string('sent_to')->nullable()->after('locale');   // masked: «m•••@example.com», «+34 ••• ••• 103»
            $table->json('consent')->nullable()->after('privacy_version');
        });
        Schema::table('clarto_owner_profiles', function (Blueprint $table): void {
            $table->text('consent_evidence')->nullable()->change();
        });
        Schema::table('clarto_form_templates', function (Blueprint $table): void {
            $table->json('translations')->nullable();   // {"en": "firma/plantillas/….docx", "tr": …}
        });
    }

    public function down(): void
    {
        Schema::table('clarto_owner_intakes', function (Blueprint $table): void {
            $table->dropColumn(['locale', 'sent_to', 'consent']);
        });
        Schema::table('clarto_owner_profiles', function (Blueprint $table): void {
            $table->string('consent_evidence', 2000)->nullable()->change();
        });
        Schema::table('clarto_form_templates', function (Blueprint $table): void {
            $table->dropColumn('translations');
        });
    }
};
