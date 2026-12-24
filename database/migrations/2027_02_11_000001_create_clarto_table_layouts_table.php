<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Columns each person chose for a list of the panel, and their order (App\Filament\Concerns\RemembersTableColumns). */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::create('clarto_table_layouts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('list', 190);   // class of the list page
            $table->json('layout');        // {reordered: bool, columns: {name: shown}} in order
            $table->timestamp('updated_at')->nullable();
            $table->unique(['user_id', 'list']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clarto_table_layouts');
    }
};
