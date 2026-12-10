<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cierre automático de leads de valoración (orquestacion/cierre-automatico-leads.md §7.4): one row per GHL opportunity
 * (property) with its closing date, the clock and the reply. GHL keeps the visible copy (cierre_fecha, cierre_respuesta,
 * cierre_rondas); a date changed by hand in GHL wins over this one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clarto_lead_closings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->index();
            $table->string('opportunity_id', 64)->unique();
            $table->string('contact_id', 64)->index();
            $table->foreignId('valuation_request_id')->nullable();   // the latest request on this property
            $table->string('phone', 20)->nullable()->index();
            $table->date('solicitud_at');                 // the clock starts at the request, never at an interaction (§2)
            $table->string('plazo', 40)->nullable();      // plazo_venta as in GHL («Menos de 3 meses»…)
            $table->string('variante', 1);                // u | m | l | v
            $table->date('fecha');                        // closing date (GHL cierre_fecha)
            $table->date('fecha_ghl')->nullable();        // last date written to GHL: a different one there = changed by hand
            $table->string('estado', 20)->default('programado');   // programado|aplazado|enviado|recordado|esperando_urgente|sin_clasificar|cerrado
            $table->unsignedTinyInteger('rondas')->default(0);
            $table->string('canal', 10)->nullable();      // whatsapp | correo (how the last closing went out)
            $table->timestamp('iniciado_at')->nullable(); // closing started (daily cap of new closings)
            $table->timestamp('send_after')->nullable();  // WhatsApp planned in the 17:30–18:30 window
            $table->timestamp('window_end')->nullable();
            $table->timestamp('enviado_at')->nullable();  // last closing message (WhatsApp or e-mail)
            $table->timestamp('vence_at')->nullable();    // e-mail reminder (3 working days) or «Sin respuesta» (7 days)
            $table->string('etapa', 64)->nullable();      // stage when waiting (urgent «2», cierre-revisar)
            $table->date('revisar_at')->nullable();       // cierre-revisar asked (stages 5–7, other language, cap)
            $table->string('respuesta', 30)->nullable();
            $table->timestamp('respondido_at')->nullable();
            $table->boolean('pregunta_ab')->default(false);   // «1» with unknown situation: A/B asked
            $table->string('motivo', 255)->nullable();    // last decision, for the team
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clarto_lead_closings');
    }
};
