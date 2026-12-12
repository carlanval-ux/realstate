<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The owner form (/alta/{codigo}) for a rental mandate («alquiler», as before) or a sale («venta»): the sale one only asks
 * for the owner, the property's location and the bank account; the agency fills in the rest and prepares the contract.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clarto_owner_intakes', function (Blueprint $table): void {
            $table->string('operation', 10)->default('alquiler')->after('instruction_id');
        });
    }

    public function down(): void
    {
        Schema::table('clarto_owner_intakes', function (Blueprint $table): void {
            $table->dropColumn('operation');
        });
    }
};
