<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Inteligencia inmobiliaria», block 4 (#193): the history of a study. Every change says who made it, what, before and
 * after (creation, definition fields, state changes, new versions, comparables included or excluded). Rows are only
 * added, never edited.
 */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::create('clarto_ii_study_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->index();
            $table->foreignId('study_id')->constrained('clarto_ii_studies')->cascadeOnDelete();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('accion', 20);                   // creado | campo | estado | version | comparable
            $table->string('campo')->nullable();
            $table->json('antes')->nullable();
            $table->json('despues')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['study_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clarto_ii_study_changes');
    }
};
