<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Web labels of a listing (owner, 02/12/2026): «Especial inversores» as a catalog filter, and «Destacado», shown first
 * in the website listing. Tags are the keys of config catalogo.etiquetas, comma-separated.
 */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('real_estate_properties', function (Blueprint $table): void {
            if (! Schema::hasColumn('real_estate_properties', 'clarto_featured')) {
                $table->boolean('clarto_featured')->default(false);
            }
            if (! Schema::hasColumn('real_estate_properties', 'clarto_tags')) {
                $table->string('clarto_tags', 255)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('real_estate_properties', function (Blueprint $table): void {
            $table->dropColumn(array_values(array_filter(['clarto_featured', 'clarto_tags'], fn (string $c): bool => Schema::hasColumn('real_estate_properties', $c))));
        });
    }
};
