<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Data of a property for its owner's mandate, kept out of the properties module and of the public catalogue:
 * cadastral reference and «Renta del alquiler» (fixed monthly rent, or CLARTO negotiates it between a minimum and a
 * maximum). One row per property: an owner with several flats has one rent per flat.
 */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::create('clarto_property_terms', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('property_id')->unique();
            $table->foreignId('team_id')->nullable()->index();
            $table->string('cadastral_reference', 20)->nullable()->index();
            $table->string('rent_mode', 20)->nullable();   // fija | negociable
            $table->decimal('rent_fixed', 10, 2)->nullable();
            $table->decimal('rent_min', 10, 2)->nullable();
            $table->decimal('rent_max', 10, 2)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clarto_property_terms');
    }
};
