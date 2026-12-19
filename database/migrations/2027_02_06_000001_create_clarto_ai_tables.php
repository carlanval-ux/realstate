<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI layer of «Inteligencia inmobiliaria» (docs/clarto/inteligencia-inmobiliaria.md §2.3, issue #197): versioned
 * instructions per flow, an audit row per call and the monthly cost limits. Only the module's own flows: the manual
 * valuation's and the other modules' instructions stay in their code (§0.1). clarto_ai_settings is not touched.
 */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::create('clarto_ai_prompts', function (Blueprint $table): void {
            $table->id();
            $table->string('flujo', 60);
            $table->unsignedInteger('version');
            $table->longText('instrucciones');
            $table->string('modelo')->nullable();           // empty = the task's model in «Inteligencia artificial»
            $table->string('nota')->nullable();             // what changed
            $table->boolean('activa')->default(false);
            $table->unsignedBigInteger('autor_id')->nullable();
            $table->timestamps();
            $table->unique(['flujo', 'version']);
            $table->index(['flujo', 'activa']);
        });

        // No prompt text and no answer: who, what, which version and model, tokens, cost, time and outcome (§12).
        Schema::create('clarto_ai_runs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('team_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('flujo', 60)->index();
            $table->unsignedInteger('prompt_version')->default(0);   // 0 = the default instructions in the code
            $table->string('proveedor', 40)->nullable();
            $table->string('modelo')->nullable();
            $table->unsignedInteger('tokens_entrada')->nullable();
            $table->unsignedInteger('tokens_salida')->nullable();
            $table->decimal('coste', 12, 6)->nullable();             // USD as the provider reports it; null = not reported
            $table->unsignedInteger('duracion_ms')->nullable();
            $table->string('resultado', 12);                         // ok | plantilla | rechazado | error | limite | sin_clave
            $table->string('detalle', 500)->nullable();              // error or why the answer was set aside
            $table->timestamp('created_at')->nullable()->index();
        });

        Schema::create('clarto_ai_limits', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('team_id')->unique();
            $table->decimal('limite_equipo', 10, 2)->nullable();    // per month; null = no limit
            $table->decimal('limite_usuario', 10, 2)->nullable();   // per user and month
            $table->unsignedTinyInteger('aviso_pct')->default(80);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clarto_ai_limits');
        Schema::dropIfExists('clarto_ai_runs');
        Schema::dropIfExists('clarto_ai_prompts');
    }
};
