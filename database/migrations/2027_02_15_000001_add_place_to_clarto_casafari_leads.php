<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «CASAFARI › Particulares»: the neighbourhood or village of each advert, next to its town (owner, 24/12/2026). */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('clarto_casafari_leads', function (Blueprint $table): void {
            $table->string('lugar', 160)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('clarto_casafari_leads', function (Blueprint $table): void {
            $table->dropColumn('lugar');
        });
    }
};
