<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('clarto_owner_profiles', function (Blueprint $table): void {
            $table->string('holder_type', 20)->nullable();
            $table->decimal('ownership_pct', 5, 2)->nullable();
            $table->text('co_owners')->nullable();
        });
        Schema::table('clarto_captacion_opportunities', function (Blueprint $table): void {
            $table->text('borrador')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('clarto_owner_profiles', function (Blueprint $table): void {
            $table->dropColumn(['holder_type', 'ownership_pct', 'co_owners']);
        });
        Schema::table('clarto_captacion_opportunities', function (Blueprint $table): void {
            $table->dropColumn('borrador');
        });
    }
};
