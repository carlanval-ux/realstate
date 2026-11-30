<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * «Documentación de la empresa» (petición del propietario, 30/11/2026):
 *  - expedientes: «Enlace» (`link`, http/https, optional). An expediente needs a file, a text or a link (no file required).
 *  - folders: «Los expedientes de esta carpeta caducan» (`asks_expiry`, true by default = what there was). Off, the form
 *    does not ask for the expiry date and its expedientes keep none.
 * Data, idempotent: brand folders (Marca, Identidad / Imagen corporativa, any spelling) get it off, and every
 * expediente in a folder without expiry loses its date (the owner's brand identity marked «Caducado»). Nothing is deleted.
 */
return new class() extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('clarto_company_documents', 'link')) {
            Schema::table('clarto_company_documents', function (Blueprint $table): void {
                $table->string('link', 2048)->nullable()->after('explanation');
            });
        }
        if (! Schema::hasColumn('clarto_company_document_folders', 'asks_expiry')) {
            Schema::table('clarto_company_document_folders', function (Blueprint $table): void {
                $table->boolean('asks_expiry')->default(true)->after('name');
            });
        }

        $brand = DB::table('clarto_company_document_folders')->get(['id', 'name'])
            ->filter(fn (object $folder): bool => self::isBrandFolder((string) $folder->name))->pluck('id');
        if ($brand->isNotEmpty()) {
            DB::table('clarto_company_document_folders')->whereIn('id', $brand)->update(['asks_expiry' => false]);
        }
        DB::table('clarto_company_documents')->whereNotNull('expires_at')
            ->whereIn('folder_id', DB::table('clarto_company_document_folders')->where('asks_expiry', false)->select('id'))
            ->update(['expires_at' => null, 'expiry_notified_at' => null]);
    }

    public function down(): void
    {
        Schema::table('clarto_company_documents', function (Blueprint $table): void {
            $table->dropColumn('link');
        });
        Schema::table('clarto_company_document_folders', function (Blueprint $table): void {
            $table->dropColumn('asks_expiry');
        });
    }

    /** «Marca», «Marcas», «Identidad corporativa» / «coorporativa», «Imagen corporativa», with or without accents or capitals. */
    public static function isBrandFolder(string $name): bool
    {
        return preg_match('/\bmarcas?\b|identidad\s+co+rporativa|imagen\s+co+rporativa/', Str::lower(Str::ascii($name))) === 1;
    }
};
