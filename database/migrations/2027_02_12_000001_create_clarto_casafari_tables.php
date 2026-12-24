<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «CASAFARI» (App\Casafari): calls and tokens, watched zones, private sellers, objections and reports. */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::create('clarto_casafari_calls', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('operacion', 40);
            $table->unsignedInteger('tokens')->default(0);
            $table->unsignedInteger('saldo')->nullable();   // tokens left in the account after the call
            $table->string('resultado', 60);   // «ok», the platform's error code or «sin_respuesta»
            $table->timestamp('created_at')->nullable()->index();
        });

        Schema::create('clarto_casafari_zones', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('location_id');
            $table->string('nombre', 190);
            $table->string('operacion', 10)->nullable();   // sale | rent | null = both
            $table->boolean('diaria')->default(false);   // spends every day: an administrator turns it on
            $table->unsignedSmallInteger('dias_atras')->default(7);   // how far back the first search goes
            $table->date('buscado_hasta')->nullable();     // everything first seen up to this day is in
            $table->timestamp('buscado_en')->nullable();   // last attempt
            $table->string('ultimo_resultado', 500)->nullable();
            $table->timestamps();
            $table->unique(['team_id', 'location_id', 'operacion']);
        });

        Schema::create('clarto_casafari_leads', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('zone_id')->nullable()->constrained('clarto_casafari_zones')->nullOnDelete();
            $table->string('psl_id', 120);
            $table->text('url');
            $table->string('portal', 120)->nullable();
            $table->date('visto_en')->index();
            $table->string('operacion', 10);
            $table->string('tipo', 40)->nullable();
            $table->decimal('precio', 14, 2)->nullable();
            $table->decimal('superficie', 10, 2)->nullable();
            $table->unsignedSmallInteger('dormitorios')->nullable();
            $table->unsignedSmallInteger('banos')->nullable();
            $table->decimal('lat', 9, 6)->nullable();
            $table->decimal('lng', 9, 6)->nullable();
            $table->string('titulo', 500)->nullable();
            $table->text('nombre')->nullable();     // encrypted, as the phone and the email
            $table->text('telefono')->nullable();
            $table->text('email')->nullable();
            $table->string('telefono_hash', 64)->nullable()->index();
            $table->string('estado', 20)->default('nuevo')->index();
            $table->foreignId('asignado_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('nota')->nullable();
            $table->timestamp('contactado_en')->nullable();
            $table->foreignId('contactado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('informado_en')->nullable();   // told where the data comes from and that they may object
            $table->date('borrar_en')->index();
            $table->timestamps();
            $table->unique(['team_id', 'psl_id']);
        });

        Schema::create('clarto_casafari_objections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('hash', 64);   // keyed hash of the phone, email or listing: the data itself is deleted
            $table->timestamp('created_at')->nullable();
            $table->unique(['team_id', 'hash']);
        });

        Schema::create('clarto_casafari_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('tipo', 20);   // anuncio | cartera | zona
            $table->string('titulo', 300);
            $table->json('datos');
            $table->unsignedInteger('tokens')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['reports', 'objections', 'leads', 'zones', 'calls'] as $table) {
            Schema::dropIfExists('clarto_casafari_'.$table);
        }
    }
};
