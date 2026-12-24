<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «CASAFARI»: what each daily search brought, as a task of whoever has to call (App\Casafari\DailyReport), and the zones
 * as towns of the INE's list. Sagunto and València come chosen (owner, 24/12/2026), with the daily search off.
 */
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
        Schema::table('clarto_casafari_zones', function (Blueprint $table): void {
            $table->unsignedBigInteger('location_id')->nullable()->change();   // CASAFARI's id, asked for the first time it is needed
            $table->string('ine', 5)->nullable();
            $table->date('buscado_desde')->nullable();   // the adverts we have reach back to this day
        });
        foreach (DB::table('teams')->pluck('id') as $team) {
            foreach (['46220' => 'Sagunt/Sagunto', '46250' => 'València'] as $ine => $name) {
                DB::table('clarto_casafari_zones')->insert(['team_id' => $team, 'ine' => $ine, 'nombre' => $name, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('clarto_casafari_zones', function (Blueprint $table): void {
            $table->dropColumn(['ine', 'buscado_desde']);
        });
        Schema::table('clarto_casafari_leads', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('daily_id');
        });
        Schema::dropIfExists('clarto_casafari_dailies');
    }
};
