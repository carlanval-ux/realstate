<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «Traspasos»: the independent review of a business with what it finds and the papers handed over, and what is to be billed and has been collected. Amounts in cents. */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::create('clarto_transfer_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('transfer_id')->constrained('clarto_transfers')->cascadeOnDelete();
            $table->foreignId('quote_id')->nullable()->constrained('clarto_transfer_quotes')->nullOnDelete();
            $table->string('para', 20);
            $table->string('estado', 20);
            $table->foreignId('encargado_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('plazo_el')->nullable();
            $table->text('conclusiones')->nullable();
            $table->text('motivo')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::create('clarto_transfer_findings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('review_id')->constrained('clarto_transfer_reviews')->cascadeOnDelete();
            $table->foreignId('request_id')->nullable()->constrained('clarto_transfer_requests')->nullOnDelete();
            $table->string('categoria', 20);
            $table->text('descripcion');
            $table->text('evidencia')->nullable();
            $table->string('riesgo', 20)->default('sin_verificar');
            $table->unsignedBigInteger('impacto_cents')->nullable();
            $table->foreignId('responsable_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('recomendacion')->nullable();
            $table->date('limite_el')->nullable();
            $table->string('estado', 20)->default('abierto');
            $table->text('motivo')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::create('clarto_transfer_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('review_id')->constrained('clarto_transfer_reviews')->cascadeOnDelete();
            $table->string('tipo', 30);
            $table->unsignedSmallInteger('version');
            $table->string('path');
            $table->char('sha256', 64);
            $table->date('entregado_el');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['review_id', 'tipo', 'version']);
        });
        Schema::create('clarto_transfer_charges', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('transfer_id')->constrained('clarto_transfers')->cascadeOnDelete();
            $table->foreignId('quote_id')->nullable()->constrained('clarto_transfer_quotes')->nullOnDelete();
            $table->foreignId('deposit_id')->nullable()->constrained('clarto_transfer_deposits')->nullOnDelete();
            $table->string('concepto', 20);
            $table->string('rol', 20);
            $table->unsignedSmallInteger('orden')->default(0);
            $table->string('hito', 500);
            // Negative when the fees went down after charging: it is given back.
            $table->bigInteger('base_cents');
            $table->bigInteger('iva_cents');
            $table->date('alcanzado_el');
            $table->foreignId('albaran_id')->nullable()->constrained('clarto_albaranes')->nullOnDelete();
            $table->timestamp('anulado_at')->nullable();
            $table->text('anulado_motivo')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::create('clarto_transfer_payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('transfer_id')->constrained('clarto_transfers')->cascadeOnDelete();
            // Which engagement it is for.
            $table->foreignId('quote_id')->nullable()->constrained('clarto_transfer_quotes')->nullOnDelete();
            $table->string('concepto', 20);
            $table->string('rol', 20);
            // VAT included; negative when it was given back.
            $table->bigInteger('cents');
            $table->date('fecha');
            $table->text('nota')->nullable();
            $table->timestamp('anulado_at')->nullable();
            $table->text('anulado_motivo')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['payments', 'charges', 'reports', 'findings', 'reviews'] as $table) {
            Schema::dropIfExists('clarto_transfer_'.$table);
        }
    }
};
