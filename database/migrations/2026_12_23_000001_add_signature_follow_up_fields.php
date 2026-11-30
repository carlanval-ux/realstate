<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Firma desde el panel sin entrar en DocuSeal: fecha de caducidad de cada envío, el envío al que corrige uno nuevo y el
 * motivo de rechazo de cada firmante (lo trae DocuSeal al conciliar).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clarto_signature_requests', function (Blueprint $table): void {
            $table->timestamp('expires_at')->nullable();
            $table->unsignedBigInteger('replaces_id')->nullable()->index();
        });
        Schema::table('clarto_signature_signers', function (Blueprint $table): void {
            $table->text('decline_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('clarto_signature_requests', function (Blueprint $table): void {
            $table->dropIndex(['replaces_id']);
            $table->dropColumn(['expires_at', 'replaces_id']);
        });
        Schema::table('clarto_signature_signers', function (Blueprint $table): void {
            $table->dropColumn('decline_reason');
        });
    }
};
