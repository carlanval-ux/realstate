<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A collaborator's own correspondences for the labels the common dictionary does not understand (list of {etiqueta, campo}). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('clarto_collaborator_imports', 'detail_mapping')) {
            Schema::table('clarto_collaborator_imports', function (Blueprint $table): void {
                $table->json('detail_mapping')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('clarto_collaborator_imports', 'detail_mapping')) {
            Schema::table('clarto_collaborator_imports', function (Blueprint $table): void {
                $table->dropColumn('detail_mapping');
            });
        }
    }
};
