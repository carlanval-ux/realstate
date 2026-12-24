<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** «CASAFARI»: the search goes early and its notice at ten (owner, 25/12/2026), so each daily keeps when it was sent. */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('clarto_casafari_dailies', function (Blueprint $table): void {
            $table->timestamp('enviado_en')->nullable()->index();
        });
        DB::table('clarto_casafari_dailies')->update(['enviado_en' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('clarto_casafari_dailies', function (Blueprint $table): void {
            $table->dropIndex(['enviado_en']);
            $table->dropColumn('enviado_en');
        });
    }
};
