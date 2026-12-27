<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «Captación automatizada» up to the signed mandate: what was agreed, with whom, for which home and which document. */
return new class() extends Migration
{
    private const COLUMNS = [
        'clarto_captacion_opportunities' => ['email', 'party_id', 'property_id', 'intake_id', 'signature_request_id', 'encargo', 'encargo_estado', 'encargo_en', 'seguir_en', 'ghl_agente_en'],
        'clarto_captacion_services' => ['comision_max', 'meses_min', 'meses_max', 'exclusiva', 'prorroga', 'penalizacion'],
        'clarto_captacion_appointments' => ['resultado', 'resultado_en'],
        'clarto_captacion_messages' => ['canal'],
        'clarto_captacion_texts' => ['variante', 'elemento'],
        'clarto_captacion_closers' => ['enlace_video'],
        'clarto_property_terms' => ['sale_penalty_pct'],
    ];

    public function up(): void
    {
        Schema::table('clarto_captacion_opportunities', function (Blueprint $table): void {
            $table->text('email')->nullable();   // encrypted
            $table->unsignedBigInteger('party_id')->nullable()->index();
            $table->unsignedBigInteger('property_id')->nullable()->index();
            $table->unsignedBigInteger('intake_id')->nullable()->index();
            $table->unsignedBigInteger('signature_request_id')->nullable()->index();
            $table->text('encargo')->nullable();   // encrypted: the terms agreed on the call
            $table->string('encargo_estado', 20)->nullable();
            $table->timestamp('encargo_en')->nullable();
            $table->timestamp('seguir_en')->nullable()->index();   // the day the owner asked to be called back
            $table->timestamp('ghl_agente_en')->nullable();
        });
        Schema::table('clarto_captacion_services', function (Blueprint $table): void {
            $table->decimal('comision_max', 5, 2)->nullable();   // null: «comision» is not negotiated
            $table->unsignedTinyInteger('meses_min')->nullable();
            $table->unsignedTinyInteger('meses_max')->nullable();
            $table->boolean('exclusiva')->default(true);
            $table->string('prorroga', 12)->default('escrita');
            $table->decimal('penalizacion', 5, 2)->nullable();   // per cent of the price for leaving the exclusive early
        });
        Schema::table('clarto_captacion_appointments', function (Blueprint $table): void {
            $table->string('resultado', 20)->nullable();
            $table->timestamp('resultado_en')->nullable();
        });
        Schema::table('clarto_captacion_messages', fn (Blueprint $table) => $table->string('canal', 10)->default('whatsapp'));
        Schema::table('clarto_captacion_texts', function (Blueprint $table): void {
            $table->string('variante', 2)->nullable();   // null: the control
            $table->string('elemento', 20)->nullable();   // the only thing the variant changes
        });
        Schema::table('clarto_captacion_closers', fn (Blueprint $table) => $table->string('enlace_video', 500)->nullable());
        Schema::table('clarto_property_terms', fn (Blueprint $table) => $table->decimal('sale_penalty_pct', 5, 2)->nullable());
    }

    public function down(): void
    {
        Schema::table('clarto_captacion_opportunities', function (Blueprint $table): void {
            foreach (['party_id', 'property_id', 'intake_id', 'signature_request_id', 'seguir_en'] as $column) {
                $table->dropIndex([$column]);
            }
        });
        foreach (self::COLUMNS as $name => $columns) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn($columns));
        }
    }
};
