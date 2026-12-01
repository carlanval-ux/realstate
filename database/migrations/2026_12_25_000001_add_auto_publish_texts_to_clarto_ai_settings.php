<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Publish AI texts without review» (on by default, owner's decision 2026-12-01): the AI writer's Castilian and its
 * translations into en, tr and va are published at once instead of waiting as drafts.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('clarto_ai_settings', 'auto_publish_texts')) {
            Schema::table('clarto_ai_settings', function (Blueprint $table): void {
                $table->boolean('auto_publish_texts')->default(true);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('clarto_ai_settings', 'auto_publish_texts')) {
            Schema::table('clarto_ai_settings', function (Blueprint $table): void {
                $table->dropColumn('auto_publish_texts');
            });
        }
    }
};
