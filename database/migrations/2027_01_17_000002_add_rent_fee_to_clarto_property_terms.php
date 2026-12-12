<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Honorarios del encargo de alquiler» (PropertyTerms::rentFee()): empty = one month of the fixed rent, worked out
 * when needed (never a stale copy of the rent); filled = the amount agreed for this mandate when it differs.
 */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('clarto_property_terms', function (Blueprint $table): void {
            $table->decimal('rent_fee', 12, 2)->nullable();   // sin IVA
        });
    }

    public function down(): void
    {
        Schema::table('clarto_property_terms', function (Blueprint $table): void {
            $table->dropColumn('rent_fee');
        });
    }
};
