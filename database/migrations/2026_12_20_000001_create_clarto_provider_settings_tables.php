<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Proveedores de servicios»: values saved in the panel (encrypted, they override the server's .env) and the log of
 * who changed or tested what (never the key itself).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clarto_provider_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('key')->unique();          // config path, e.g. firma.docuseal.api_key_prod
            $table->text('value')->nullable();         // encrypted with APP_KEY
            $table->string('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('clarto_provider_setting_events', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 30)->index();
            $table->string('action', 20);              // cambio | restablecer | prueba
            $table->string('field')->nullable();
            $table->text('detail')->nullable();        // old → new for plain values; never a key
            $table->boolean('ok')->nullable();         // result of a connection test
            $table->string('user')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clarto_provider_setting_events');
        Schema::dropIfExists('clarto_provider_settings');
    }
};
