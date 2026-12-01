<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Interesado enviado a un colaborador (propietario, 01/12/2026): «cuando tenemos interesado se avisará de forma
 * inmediata al colaborador… vincular la ficha del interesado al colaborador y decirle: este está interesado en el
 * inmueble; enviarle un mail y un WhatsApp para iniciar el proceso». Una fila por envío: qué interesado (ficha
 * «Interesados», real_estate_leads), a qué colaborador, de qué inmueble, con qué nota y con qué aviso salió.
 */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::create('clarto_interested_referrals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('team_id')->index();
            $table->unsignedBigInteger('collaborator_id')->index();
            $table->unsignedBigInteger('property_id')->index();
            $table->unsignedBigInteger('lead_id')->index();
            $table->text('note')->nullable();
            $table->unsignedBigInteger('notice_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clarto_interested_referrals');
    }
};
