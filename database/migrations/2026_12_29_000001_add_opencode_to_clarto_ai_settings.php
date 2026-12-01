<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** OpenCode as alternative AI provider (owner's request 2026-12-02): its API key (encrypted) and the model to use. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clarto_ai_settings', function (Blueprint $table): void {
            if (! Schema::hasColumn('clarto_ai_settings', 'opencode_api_key')) {
                $table->text('opencode_api_key')->nullable();
            }
            if (! Schema::hasColumn('clarto_ai_settings', 'opencode_model')) {
                $table->string('opencode_model', 191)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('clarto_ai_settings', function (Blueprint $table): void {
            $table->dropColumn(array_values(array_filter(['opencode_api_key', 'opencode_model'], fn (string $c): bool => Schema::hasColumn('clarto_ai_settings', $c))));
        });
    }
};
