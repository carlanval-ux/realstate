<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Informe semanal de socios» (docs/clarto/informe-semanal.md): Monday reminder, each partner's update, Tuesday's
 * consolidated report and Thursday's agreements. A week is identified by its Monday (Europe/Madrid).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Per company: who the partners are (user, area, WhatsApp), who coordinates, when the reminder goes out.
        Schema::create('clarto_weekly_settings', function (Blueprint $table): void {
            $table->foreignId('team_id')->primary();
            $table->boolean('enabled')->default(false);          // automatic Monday reminder
            $table->unsignedTinyInteger('reminder_day')->default(1);   // ISO: 1 = Monday
            $table->string('reminder_time', 5)->default('09:00');
            $table->string('deadline_time', 5)->default('14:00');
            $table->foreignId('coordinator_id')->nullable();
            $table->json('partners')->nullable();                // [{user_id, area, whatsapp}]
            $table->date('last_reminder_week')->nullable();      // the automatic reminder goes out once a week
            $table->timestamps();
        });

        Schema::create('clarto_weekly_updates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id');
            $table->date('week');
            $table->foreignId('user_id');
            $table->string('area', 120)->nullable();
            $table->string('status', 20)->default('pendiente');  // pendiente | borrador | enviado
            $table->json('content')->nullable();
            $table->json('clarifications')->nullable();          // [{point, question, asked_by, asked_at, answer, answered_at}]
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamps();
            $table->unique(['team_id', 'week', 'user_id']);
        });

        Schema::create('clarto_weekly_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id');
            $table->date('week');
            $table->text('summary')->nullable();
            $table->longText('body')->nullable();
            $table->string('status', 20)->default('borrador');   // borrador | enviado
            $table->foreignId('created_by')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['team_id', 'week']);
        });

        // Thursday meeting agreements; they show up by themselves in the next week's report.
        Schema::create('clarto_weekly_agreements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id');
            $table->date('week');
            $table->string('what', 500);
            $table->foreignId('user_id')->nullable();
            $table->date('due_on')->nullable();
            $table->string('status', 20)->default('pendiente');  // pendiente | en_curso | hecho
            $table->timestamps();
            $table->index(['team_id', 'week']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clarto_weekly_agreements');
        Schema::dropIfExists('clarto_weekly_reports');
        Schema::dropIfExists('clarto_weekly_updates');
        Schema::dropIfExists('clarto_weekly_settings');
    }
};
