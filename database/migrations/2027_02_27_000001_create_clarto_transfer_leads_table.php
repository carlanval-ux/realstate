<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «Traspasos»: other services of CLARTO that whoever takes part in a transfer may want, and whether they agreed to be passed on. */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::create('clarto_transfer_leads', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('transfer_id')->constrained('clarto_transfers')->cascadeOnDelete();
            $table->foreignId('party_id')->constrained('real_estate_parties')->cascadeOnDelete();
            $table->string('servicio', 30);
            $table->string('estado', 20)->default('propuesta');
            $table->string('consentimiento', 20)->nullable();
            $table->date('consentimiento_el')->nullable();
            $table->text('nota')->nullable();
            $table->text('motivo')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clarto_transfer_leads');
    }
};
