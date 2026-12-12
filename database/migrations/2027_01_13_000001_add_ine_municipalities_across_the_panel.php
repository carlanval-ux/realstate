<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * INE municipalities across the panel (App\Filament\MunicipalityField): the owner's postal town, the search request's
 * municipality and the collaborator's address in parts (street, postcode, municipality + INE code). The collaborator's
 * «address» line stays: it is composed from the parts when they are filled, and kept as it was otherwise.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clarto_owner_profiles', function (Blueprint $table): void {
            $table->string('postal_city_ine', 5)->nullable()->after('postal_city');
        });
        Schema::table('clarto_search_requests', function (Blueprint $table): void {
            $table->string('municipality_ine', 5)->nullable()->after('municipality');
        });
        Schema::table('clarto_collaborators', function (Blueprint $table): void {
            $table->string('address_street')->nullable()->after('address');
            $table->string('address_postal_code', 5)->nullable()->after('address_street');
            $table->string('address_city', 120)->nullable()->after('address_postal_code');
            $table->string('address_city_ine', 5)->nullable()->after('address_city');
        });
    }

    public function down(): void
    {
        Schema::table('clarto_owner_profiles', fn (Blueprint $table) => $table->dropColumn('postal_city_ine'));
        Schema::table('clarto_search_requests', fn (Blueprint $table) => $table->dropColumn('municipality_ine'));
        Schema::table('clarto_collaborators', fn (Blueprint $table) => $table->dropColumn(['address_street', 'address_postal_code', 'address_city', 'address_city_ine']));
    }
};
