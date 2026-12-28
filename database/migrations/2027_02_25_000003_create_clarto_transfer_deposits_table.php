<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «Traspasos»: what was collected as a deposit, how it ended and the fixed fee that is owed when it did not end well. Amounts in cents. */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::create('clarto_transfer_deposits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('transfer_id')->constrained('clarto_transfers')->cascadeOnDelete();
            // The quote it was collected with and the one the fixed fee came from: another version may have been accepted in between.
            $table->foreignId('quote_id')->nullable()->constrained('clarto_transfer_quotes')->nullOnDelete();
            $table->foreignId('cierre_quote_id')->nullable()->constrained('clarto_transfer_quotes')->nullOnDelete();
            $table->date('cobrado_el')->nullable();
            $table->unsignedBigInteger('cobrado_cents')->nullable();
            $table->date('caida_el')->nullable();
            $table->string('desenlace', 20)->nullable();
            $table->text('motivo')->nullable();
            $table->unsignedBigInteger('fijo_cents')->nullable();
            $table->unsignedBigInteger('fijo_iva_cents')->nullable();
            $table->unsignedBigInteger('devolucion_cents')->nullable();
            $table->unsignedBigInteger('pendiente_cents')->nullable();
            $table->date('devuelto_el')->nullable();
            $table->date('pendiente_cobrado_el')->nullable();
            $table->string('estado_antes', 20)->nullable();
            $table->timestamp('anulado_at')->nullable();
            $table->text('anulado_motivo')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clarto_transfer_deposits');
    }
};
