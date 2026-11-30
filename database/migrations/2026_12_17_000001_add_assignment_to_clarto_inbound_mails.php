<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «Correo entrante»: who on the team a message is assigned to (they see it, are told, and can reply). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clarto_inbound_mails', function (Blueprint $table): void {
            $table->foreignId('assigned_to')->nullable()->index();
            $table->foreignId('assigned_by')->nullable();
            $table->timestamp('assigned_at')->nullable();
            $table->string('assignment_note', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('clarto_inbound_mails', function (Blueprint $table): void {
            $table->dropIndex(['assigned_to']);
            $table->dropColumn(['assigned_to', 'assigned_by', 'assigned_at', 'assignment_note']);
        });
    }
};
