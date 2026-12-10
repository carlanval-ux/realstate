<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The language the client chose in the form (App\Valuations\ClientLanguage: es, va, en, tr); earlier requests are Spanish. */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('clarto_valuation_requests', function (Blueprint $table): void {
            $table->string('language', 5)->default('es');
        });
    }

    public function down(): void
    {
        Schema::table('clarto_valuation_requests', fn (Blueprint $table) => $table->dropColumn('language'));
    }
};
