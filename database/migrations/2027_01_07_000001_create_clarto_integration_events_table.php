<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Idempotent inbox of inbound cross-system events (POST /api/v1/eventos): one row per (team, idempotency key). */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::create('clarto_integration_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('team_id');
            $table->string('event_id', 64);
            $table->string('idempotency_key', 191);
            $table->string('content_hash', 64);
            $table->string('type', 60);
            $table->string('result', 20)->default('recibido');
            $table->timestamps();
            $table->unique(['team_id', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clarto_integration_events');
    }
};
