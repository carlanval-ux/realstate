<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Traspasos»: versions of the fee schedule, quotes and who pays each one. The schedule itself is confidential and never
 * in the repository: it is loaded from «Tarifas».
 */
return new class() extends Migration
{
    private const TABLES = ['tariffs', 'counters', 'quotes', 'payers'];

    public function up(): void
    {
        Schema::create('clarto_transfer_tariffs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('estado', 20)->default('borrador');
            $table->date('vigente_desde')->nullable();
            $table->json('valores');
            $table->foreignId('anterior_id')->nullable()->constrained('clarto_transfer_tariffs')->nullOnDelete();
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('aprobado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('aprobado_at')->nullable();
            $table->timestamps();
            $table->unique(['team_id', 'version']);
            $table->index(['team_id', 'estado', 'vigente_desde']);
        });
        // Correlative reference per company and year, as in clarto_search_request_counters.
        Schema::create('clarto_transfer_counters', function (Blueprint $table): void {
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('last')->default(0);
            $table->primary(['team_id', 'year']);
        });
        Schema::create('clarto_transfer_quotes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('referencia', 30);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('titulo', 160)->nullable();
            $table->string('estado', 20)->default('simulacion');
            $table->json('entrada');
            $table->json('resultado')->nullable();
            $table->json('negocio')->nullable();
            $table->foreignId('tariff_id')->nullable()->constrained('clarto_transfer_tariffs')->nullOnDelete();
            $table->foreignId('replaces_id')->nullable()->constrained('clarto_transfer_quotes')->nullOnDelete();
            $table->text('motivo_cambio')->nullable();
            $table->bigInteger('total_cents')->default(0);
            $table->json('conflicto')->nullable();
            $table->json('aprobacion')->nullable();
            $table->date('valido_hasta')->nullable();
            $table->timestamp('emitido_at')->nullable();
            $table->timestamp('aceptado_at')->nullable();
            $table->json('historial')->nullable();
            $table->timestamps();
            $table->unique(['team_id', 'referencia']);
            $table->index(['team_id', 'estado']);
            $table->index(['team_id', 'user_id']);
            $table->index('replaces_id');
        });
        Schema::create('clarto_transfer_payers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('quote_id')->constrained('clarto_transfer_quotes')->cascadeOnDelete();
            $table->string('clave', 40);
            $table->string('rol', 20);
            $table->unsignedSmallInteger('orden')->default(0);
            $table->foreignId('party_id')->nullable()->constrained('real_estate_parties')->nullOnDelete();
            $table->json('cliente')->nullable();
            $table->string('porcentaje', 40)->nullable();
            $table->bigInteger('servicio_cents')->default(0);
            $table->bigInteger('revision_cents')->default(0);
            $table->bigInteger('base_cents')->default(0);
            $table->bigInteger('iva_cents')->default(0);
            $table->bigInteger('total_cents')->default(0);
            $table->timestamp('aceptado_at')->nullable();
            $table->foreignId('aceptado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->text('aceptacion_nota')->nullable();
            $table->timestamps();
            $table->unique(['quote_id', 'clave']);
        });
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists('clarto_transfer_'.$table);
        }
    }
};
