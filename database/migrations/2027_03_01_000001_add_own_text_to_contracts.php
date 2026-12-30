<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What somebody changes in the text of one contract before it is sent to be signed (App\Signing\TemplateEditor::own). */
return new class() extends Migration
{
    private const COLUMNS = ['clarto_owner_intakes' => 'contract_text', 'clarto_transfer_payers' => 'textos', 'clarto_transfer_people' => 'textos'];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $column) {
            Schema::table($table, fn (Blueprint $of) => $of->text($column)->nullable());
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $table => $column) {
            Schema::table($table, fn (Blueprint $of) => $of->dropColumn($column));
        }
    }
};
