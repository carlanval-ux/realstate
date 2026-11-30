<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «Correo entrante»: who on the team a message is assigned to (they see it, are told, and can reply); reply signatures. */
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

        // «Pie de correo» of each staff member per company (replies from «Correo entrante»).
        Schema::create('clarto_mail_signatures', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id');
            $table->foreignId('user_id');
            $table->text('html');
            $table->timestamps();
            $table->unique(['team_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clarto_mail_signatures');
        Schema::table('clarto_inbound_mails', function (Blueprint $table): void {
            $table->dropIndex(['assigned_to']);
            $table->dropColumn(['assigned_to', 'assigned_by', 'assigned_at', 'assignment_note']);
        });
    }
};
