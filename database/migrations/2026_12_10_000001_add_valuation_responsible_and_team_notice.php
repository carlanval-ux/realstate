<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Responsable de valoraciones» (ajustes): who receives every valuation notice; and when the team was told about a
 * request (ValuationTeamNotice: once per request, so retries never repeat it).
 */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('clarto_valuation_settings', function (Blueprint $table): void {
            $table->unsignedBigInteger('responsible_user_id')->nullable();
        });
        Schema::table('clarto_valuation_requests', function (Blueprint $table): void {
            $table->timestamp('team_notified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('clarto_valuation_settings', fn (Blueprint $table) => $table->dropColumn('responsible_user_id'));
        Schema::table('clarto_valuation_requests', fn (Blueprint $table) => $table->dropColumn('team_notified_at'));
    }
};
