<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Configuración acuerdo de venta» of a property for sale (the sale mandate): exclusive or not, duration in months,
 * renewal (automatic unless notice / only in writing), the seller's commission (%) and the sale price. The commission
 * amount is not stored: it is the percentage of the price, for information.
 */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('clarto_property_terms', function (Blueprint $table): void {
            $table->string('sale_mandate', 20)->nullable();   // exclusiva | sin_exclusiva
            $table->unsignedSmallInteger('sale_months')->nullable();
            $table->string('sale_renewal', 20)->nullable();   // automatica | escrita
            $table->decimal('sale_commission_pct', 5, 2)->nullable();
            $table->decimal('sale_price', 12, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('clarto_property_terms', function (Blueprint $table): void {
            $table->dropColumn(['sale_mandate', 'sale_months', 'sale_renewal', 'sale_commission_pct', 'sale_price']);
        });
    }
};
