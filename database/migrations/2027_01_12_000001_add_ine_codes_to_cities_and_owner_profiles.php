<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Municipalities in the INE's standard form (App\Support\Places, App\Valuations\Municipalities): the panel's cities and
 * the owner's fiscal and registered towns keep the INE code (5 digits) next to the official name.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('real_estate_cities', function (Blueprint $table): void {
            $table->string('ine_code', 5)->nullable()->index();
        });
        Schema::table('clarto_owner_profiles', function (Blueprint $table): void {
            $table->string('fiscal_city_ine', 5)->nullable()->after('fiscal_city');
            $table->string('registered_city_ine', 5)->nullable()->after('registered_city');
        });
    }

    public function down(): void
    {
        Schema::table('real_estate_cities', function (Blueprint $table): void {
            $table->dropIndex(['ine_code']);
            $table->dropColumn('ine_code');
        });
        Schema::table('clarto_owner_profiles', function (Blueprint $table): void {
            $table->dropColumn(['fiscal_city_ine', 'registered_city_ine']);
        });
    }
};
