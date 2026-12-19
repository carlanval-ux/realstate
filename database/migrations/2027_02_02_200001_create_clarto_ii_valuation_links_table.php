<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Inteligencia inmobiliaria», block 2 (#187): each free or manual valuation linked to the property it valued, kept
 * in the new module's own table so the valuation tables stay untouched (§0.1). With the closing price
 * (clarto_ii_transactions) it measures how far the valuation was from the result. Filled by
 * App\Intelligence\History\ValuationLinks (read only on clarto_valuation_requests/_runs and clarto_market_valuations).
 */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::create('clarto_ii_valuation_links', function (Blueprint $table): void {
            $table->id();
            $table->string('clave', 40)->unique();                          // gratuita:<request id> | manual:<market valuation id>
            $table->foreignId('team_id')->index();
            $table->unsignedBigInteger('property_id')->index();
            $table->string('tipo', 10);                                     // gratuita | manual
            $table->unsignedBigInteger('valuation_request_id')->nullable(); // clarto_valuation_requests (read only)
            $table->unsignedBigInteger('market_valuation_id')->nullable();  // clarto_market_valuations (read only)
            $table->string('enlace', 25);                                   // ficha | referencia_catastral: how the property was found
            $table->decimal('valor', 14, 2);
            $table->decimal('valor_min', 14, 2)->nullable();
            $table->decimal('valor_max', 14, 2)->nullable();
            $table->date('fecha');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clarto_ii_valuation_links');
    }
};
