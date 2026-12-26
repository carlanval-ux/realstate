<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «Captación automatizada» (docs/clarto/captacion-automatizada.md). Only its own tables: CASAFARI's are read, never changed. */
return new class() extends Migration
{
    private const TABLES = ['settings', 'services', 'campaigns', 'texts', 'lines', 'closers', 'opportunities', 'messages', 'appointments', 'events'];

    public function up(): void
    {
        Schema::create('clarto_captacion_settings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->unique()->constrained()->cascadeOnDelete();
            $table->json('valores')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('desde')->nullable();
            $table->timestamp('parada_en')->nullable();
            $table->string('parada_motivo', 300)->nullable();
            $table->timestamps();
        });
        Schema::create('clarto_captacion_services', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('nombre', 120);
            $table->decimal('comision', 5, 2)->nullable();
            $table->string('impuestos', 160)->nullable();
            $table->text('alcance')->nullable();
            $table->text('condiciones')->nullable();
            $table->text('argumentario')->nullable();
            $table->boolean('activo')->default(false);
            $table->timestamps();
        });
        Schema::create('clarto_captacion_campaigns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('nombre', 120);
            $table->string('estado', 20)->default('borrador');
            $table->json('perfiles');
            $table->json('zonas')->nullable();
            $table->string('idioma', 5)->default('es');
            $table->json('dias');
            $table->json('ventanas');
            $table->unsignedTinyInteger('seguimiento_dias')->nullable();
            $table->timestamp('activada_en')->nullable();
            $table->foreignId('activada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::create('clarto_captacion_texts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained('clarto_captacion_campaigns')->cascadeOnDelete();
            $table->string('perfil', 30)->nullable();
            $table->string('etapa', 20);
            $table->string('objecion', 60)->nullable();
            $table->string('idioma', 5)->default('es');
            $table->text('cuerpo');
            $table->unsignedInteger('version')->default(1);
            $table->string('estado', 20)->default('borrador');
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('aprobado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('aprobado_en')->nullable();
            $table->timestamps();
            $table->index(['team_id', 'etapa', 'estado']);
        });
        Schema::create('clarto_captacion_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('session', 60)->unique();
            $table->string('status', 30)->default('SIN_CREAR');
            $table->string('phone', 20)->nullable();
            $table->string('push_name', 120)->nullable();
            $table->timestamp('status_at')->nullable();
            $table->unsignedTinyInteger('fallos')->default(0);
            $table->timestamp('suspendida_en')->nullable();
            $table->string('suspendida_motivo', 300)->nullable();
            $table->timestamps();
        });
        Schema::create('clarto_captacion_closers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('papel', 20)->default('principal');
            $table->json('zonas')->nullable();
            $table->unsignedSmallInteger('capacidad')->default(30);
            $table->json('turnos')->nullable();
            $table->date('ausente_hasta')->nullable();
            $table->boolean('activo')->default(true);
            $table->string('ghl_user_id', 64)->nullable();
            $table->string('calendario_llamada', 64)->nullable();
            $table->string('calendario_video', 64)->nullable();
            $table->timestamps();
            $table->unique(['team_id', 'user_id']);
        });
        Schema::create('clarto_captacion_opportunities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained('clarto_casafari_leads')->nullOnDelete();
            $table->string('origen', 20)->default('casafari');
            $table->boolean('prueba')->default(false);
            // Only for whoever did not come from an advert: the others' data stays in their advert.
            $table->text('nombre')->nullable();
            $table->text('telefono')->nullable();
            $table->string('telefono_hash', 64)->nullable();
            $table->string('ciudad', 120)->nullable();
            $table->string('ine', 5)->nullable();
            $table->string('estado', 30)->default('detectado');
            $table->string('motivo', 300)->nullable();
            $table->timestamp('estado_en')->nullable();
            $table->string('perfil', 30)->nullable();
            $table->json('perfiles')->nullable();
            $table->json('analisis')->nullable();
            $table->boolean('revision')->default(false);
            $table->timestamp('clasificado_en')->nullable();
            $table->unsignedInteger('config_version')->default(0);
            $table->foreignId('servicio_id')->nullable()->constrained('clarto_captacion_services')->nullOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained('clarto_captacion_campaigns')->nullOnDelete();
            $table->foreignId('responsable_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('permiso_origen', 20)->nullable();
            $table->text('permiso_prueba')->nullable();
            $table->timestamp('permiso_en')->nullable();
            $table->foreignId('permiso_por')->nullable()->constrained('users')->nullOnDelete();
            $table->date('permiso_caduca')->nullable();
            $table->decimal('honorarios', 12, 2)->nullable();
            $table->text('nota')->nullable();
            $table->timestamp('ultima_interaccion')->nullable();
            $table->string('ghl_contact_id', 64)->nullable();
            $table->string('ghl_opportunity_id', 64)->nullable();
            $table->string('ghl_huella', 64)->nullable();
            $table->boolean('ghl_baja_pendiente')->default(false);
            $table->boolean('ghl_agente')->default(false);
            $table->unsignedInteger('ghl_intentos')->default(0);
            $table->date('borrar_en')->nullable();
            $table->timestamps();
            $table->unique(['team_id', 'lead_id']);
            $table->index(['team_id', 'estado']);
            $table->index(['team_id', 'telefono_hash']);
            $table->index('ghl_contact_id');
            // SQLite does not make one for each foreign key.
            $table->index('lead_id');
            $table->index('responsable_id');
        });
        Schema::create('clarto_captacion_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('opportunity_id')->constrained('clarto_captacion_opportunities')->cascadeOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained('clarto_captacion_campaigns')->nullOnDelete();
            $table->foreignId('text_id')->nullable()->constrained('clarto_captacion_texts')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('direccion', 3)->default('out');
            $table->string('etapa', 20);
            $table->text('cuerpo')->nullable();
            $table->string('estado', 20)->default('pendiente');
            $table->string('motivo', 300)->nullable();
            $table->string('clave', 191)->unique();
            $table->string('provider_id', 191)->nullable()->index();
            $table->timestamp('enviar_en')->nullable();
            $table->timestamp('enviado_en')->nullable();
            $table->timestamps();
            $table->index(['team_id', 'estado', 'enviar_en']);
            $table->index(['opportunity_id', 'etapa']);
            $table->index('campaign_id');
        });
        Schema::create('clarto_captacion_appointments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('opportunity_id')->constrained('clarto_captacion_opportunities')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('modalidad', 20)->default('llamada');
            $table->timestamp('empieza_en');
            $table->timestamp('termina_en');
            $table->string('estado', 20)->default('confirmada');
            $table->string('motivo', 300)->nullable();
            $table->string('enlace', 500)->nullable();
            $table->string('ghl_event_id', 64)->nullable()->unique();
            $table->timestamps();
            $table->index(['team_id', 'user_id', 'empieza_en']);
            $table->index('opportunity_id');
        });
        Schema::create('clarto_captacion_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('opportunity_id')->nullable()->constrained('clarto_captacion_opportunities')->cascadeOnDelete();
            $table->string('tipo', 20);
            $table->string('de', 30)->nullable();
            $table->string('a', 30)->nullable();
            $table->string('motivo', 500)->nullable();
            $table->unsignedInteger('config_version')->default(0);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->index(['team_id', 'tipo', 'created_at']);
            $table->index(['opportunity_id', 'tipo', 'a']);
        });
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists('clarto_captacion_'.$table);
        }
    }
};
