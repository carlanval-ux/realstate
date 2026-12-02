<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «Correo entrante» → «Archivar»: set aside by a person (out of the pending trays until «Desarchivar»). */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('clarto_inbound_mails', function (Blueprint $table): void {
            $table->timestamp('archived_at')->nullable()->index();
            $table->foreignId('archived_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('clarto_inbound_mails', function (Blueprint $table): void {
            $table->dropIndex(['archived_at']);
            $table->dropColumn(['archived_at', 'archived_by']);
        });
    }
};
