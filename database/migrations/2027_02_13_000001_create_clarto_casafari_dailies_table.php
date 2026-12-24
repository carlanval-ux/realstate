<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «CASAFARI»: what each daily search brought, as a task of whoever has to call (App\Casafari\DailyReport). */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::create('clarto_casafari_dailies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();   // who has to call
            $table->unsignedInteger('nuevos');
            $table->json('zonas');   // [[place, what its search brought]]
            $table->timestamp('hecha_en')->nullable()->index();
            $table->timestamps();
        });
        Schema::table('clarto_casafari_leads', function (Blueprint $table): void {
            $table->foreignId('daily_id')->nullable()->constrained('clarto_casafari_dailies')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('clarto_casafari_leads', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('daily_id');
        });
        Schema::dropIfExists('clarto_casafari_dailies');
    }
};
