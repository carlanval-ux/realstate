<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner file → «Renta del alquiler»: fixed monthly rent, or CLARTO may negotiate it between a minimum and a maximum. */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('clarto_owner_profiles', function (Blueprint $table): void {
            $table->string('rent_mode', 20)->nullable();   // fija | negociable
            $table->decimal('rent_fixed', 10, 2)->nullable();
            $table->decimal('rent_min', 10, 2)->nullable();
            $table->decimal('rent_max', 10, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('clarto_owner_profiles', function (Blueprint $table): void {
            $table->dropColumn(['rent_mode', 'rent_fixed', 'rent_min', 'rent_max']);
        });
    }
};
