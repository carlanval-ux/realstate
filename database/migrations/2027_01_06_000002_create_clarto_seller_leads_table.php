<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «¿Quieres vender tu casa en menos de 30 días?» on the website: the person's request, its consent and where it went in GHL. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clarto_seller_leads', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->nullable()->index();
            $table->uuid('request_id')->unique();
            $table->string('reference', 20)->nullable();
            $table->string('name', 120);
            $table->string('email', 190);
            $table->string('phone', 30);
            $table->string('location', 200);
            $table->json('consent');
            $table->json('attribution')->nullable();
            $table->string('client_ip', 45)->nullable();
            $table->string('ghl_status', 20)->default('pendiente');
            $table->string('ghl_contact_id', 64)->nullable();
            $table->string('ghl_opportunity_id', 64)->nullable();
            $table->string('ghl_error', 300)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clarto_seller_leads');
    }
};
