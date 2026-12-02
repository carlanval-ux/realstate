<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional text about the area of a listing, per language, shown on the website under «Ubicación: municipio,
 * comunidad» (partner's request, 02/12/2026). The details themselves need no column: they live in the package's
 * `characteristics` JSON (App\Support\PropertyDetails).
 */
return new class() extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('clarto_property_texts', 'zone_text')) {
            Schema::table('clarto_property_texts', function (Blueprint $table): void {
                $table->text('zone_text')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('clarto_property_texts', 'zone_text')) {
            Schema::table('clarto_property_texts', function (Blueprint $table): void {
                $table->dropColumn('zone_text');
            });
        }
    }
};
