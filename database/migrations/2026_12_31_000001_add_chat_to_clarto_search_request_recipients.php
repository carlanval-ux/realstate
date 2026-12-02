<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The WhatsApp assistant that walks an external collaborator through a request (SearchRequestChat): where the
 * conversation stands (question asked, committed deadline, last weekly follow-up), per recipient.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clarto_search_request_recipients', function (Blueprint $table): void {
            $table->json('chat')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('clarto_search_request_recipients', fn (Blueprint $table) => $table->dropColumn('chat'));
    }
};
