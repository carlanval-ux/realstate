<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «Correo entrante» → «Eliminar»: to the «Papelera», recoverable, deleted for good after InboundMails::TRASH_DAYS. */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('clarto_inbound_mails', function (Blueprint $table): void {
            $table->timestamp('trashed_at')->nullable()->index();
            $table->foreignId('trashed_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('clarto_inbound_mails', function (Blueprint $table): void {
            $table->dropIndex(['trashed_at']);
            $table->dropColumn(['trashed_at', 'trashed_by']);
        });
    }
};
