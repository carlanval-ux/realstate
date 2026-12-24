<?php

declare(strict_types=1);

use App\Casafari\Models\Area;
use App\Casafari\Models\Lead;
use App\Casafari\Territory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «CASAFARI › Captación» (owner, 24/12/2026): our own commercial areas apart from what is asked of CASAFARI, its alerts,
 * what each search costs and brings, and where and what each advert is.
 */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::create('clarto_casafari_areas', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('nombre', 120);
            $table->json('municipios');   // INE codes
            $table->foreignId('responsable_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('activa')->default(true);   // false: prepared for later
            $table->timestamps();
        });

        Schema::create('clarto_casafari_feeds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('feed_id')->nullable()->index();   // CASAFARI's; null when it is stopped
            $table->string('nombre', 190);
            $table->string('operacion', 10);
            $table->json('zonas');   // ids of clarto_casafari_zones
            $table->json('eventos');
            $table->unsignedInteger('tope');   // tokens a month
            $table->unsignedInteger('recibidas')->default(0);
            $table->timestamp('ultima_en')->nullable();
            $table->string('parada_por', 20)->nullable();   // tope | limite | persona
            $table->timestamps();
        });

        Schema::create('clarto_casafari_deliveries', function (Blueprint $table): void {
            $table->string('webhook_id', 190)->primary();
            $table->timestamp('created_at')->nullable()->index();
        });

        Schema::table('clarto_casafari_zones', function (Blueprint $table): void {
            $table->unsignedTinyInteger('fallos')->default(0);
            $table->date('hueco_desde')->nullable();   // days that did not fit in the last search
            $table->date('hueco_hasta')->nullable();
        });
        Schema::table('clarto_casafari_calls', function (Blueprint $table): void {
            $table->unsignedBigInteger('zone_id')->nullable()->index();
            $table->unsignedBigInteger('feed_id')->nullable()->index();
            $table->unsignedInteger('nuevos')->nullable();
            $table->unsignedInteger('repetidos')->nullable();
        });
        Schema::table('clarto_casafari_leads', function (Blueprint $table): void {
            $table->string('ine', 5)->nullable()->index();
            $table->string('cp', 5)->nullable()->index();
            $table->decimal('precio_antes', 14, 2)->nullable();
            $table->date('precio_en')->nullable();
            $table->date('retirado_en')->nullable();
            $table->string('senales', 120)->nullable();   // «,traspaso,local,»
            $table->string('origen', 10)->default('busqueda');   // busqueda | alerta
            $table->unsignedBigInteger('duplicado_de')->nullable()->index();
        });

        // Until now it was the day of the search, which was read again; now it is the last day read whole.
        self::moveSearchedDay(-1);
        foreach (DB::table('clarto_casafari_leads')->get(['id', 'tipo', 'titulo', 'ciudad']) as $lead) {
            DB::table('clarto_casafari_leads')->where('id', $lead->id)->update(['senales' => Lead::signals($lead->tipo, $lead->titulo), 'ine' => Territory::ineOf($lead->ciudad)]);
        }
        foreach (DB::table('clarto_casafari_zones')->distinct()->pluck('team_id') as $team) {
            Area::createDefaults((int) $team);
        }
    }

    public function down(): void
    {
        self::moveSearchedDay(1);
        Schema::table('clarto_casafari_leads', function (Blueprint $table): void {
            $table->dropIndex(['ine']);
            $table->dropIndex(['cp']);
            $table->dropIndex(['duplicado_de']);
        });
        Schema::table('clarto_casafari_leads', function (Blueprint $table): void {
            $table->dropColumn(['ine', 'cp', 'precio_antes', 'precio_en', 'retirado_en', 'senales', 'origen', 'duplicado_de']);
        });
        Schema::table('clarto_casafari_calls', function (Blueprint $table): void {
            $table->dropIndex(['zone_id']);
            $table->dropIndex(['feed_id']);
        });
        Schema::table('clarto_casafari_calls', function (Blueprint $table): void {
            $table->dropColumn(['zone_id', 'feed_id', 'nuevos', 'repetidos']);
        });
        Schema::table('clarto_casafari_zones', function (Blueprint $table): void {
            $table->dropColumn(['fallos', 'hueco_desde', 'hueco_hasta']);
        });
        foreach (['deliveries', 'feeds', 'areas'] as $table) {
            Schema::dropIfExists('clarto_casafari_'.$table);
        }
    }

    private static function moveSearchedDay(int $days): void
    {
        foreach (DB::table('clarto_casafari_zones')->whereNotNull('buscado_hasta')->pluck('buscado_hasta', 'id') as $id => $day) {
            DB::table('clarto_casafari_zones')->where('id', $id)->update(['buscado_hasta' => Carbon::parse($day)->addDays($days)->toDateString()]);
        }
    }
};
