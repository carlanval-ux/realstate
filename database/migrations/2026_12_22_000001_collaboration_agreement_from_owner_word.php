<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Acuerdo de colaboración v2: the owner's own Word document (identidad v2.0) instead of the plain text of v1. The
 * templates (resources/firma/plantillas, built by generar.php from CLARTO_Acuerdo_colaboracion_inmobiliaria_v1.docx)
 * are copied to the private signing disk; v2 keeps v1's fields and status, and v1 is withdrawn.
 */
return new class extends Migration
{
    public function up(): void
    {
        $disk = Storage::disk(config('firma.disk'));
        foreach (['fisica', 'juridica'] as $suffix) {
            $key = 'acuerdo-colaboracion-inmobiliaria-persona-'.$suffix;
            $v1 = DB::table('clarto_form_templates')->where('key', $key)->orderByDesc('version')->first();
            if ($v1 === null || DB::table('clarto_form_templates')->where('key', $key)->where('source', 'docx')->exists()) {
                continue;
            }
            $bytes = (string) file_get_contents(resource_path("firma/plantillas/{$key}.docx"));
            $path = "firma/plantillas/{$key}-v".($v1->version + 1).'.docx';
            $disk->put($path, $bytes);

            DB::table('clarto_form_templates')->insert([
                'key' => $key,
                'version' => $v1->version + 1,
                'name' => $v1->name,
                'status' => $v1->status,
                'signature_level' => $v1->signature_level,
                'source' => 'docx',
                'docuseal_template_ids' => $v1->docuseal_template_ids,
                'pdf_path' => $path,
                'pdf_sha256' => hash('sha256', $bytes),
                'body' => null,
                'roles' => $v1->roles,
                'fields' => $v1->fields,
                'notes' => 'Tu documento de Word (CLARTO_Acuerdo_colaboracion_inmobiliaria_v1, identidad v2.0) con los [CAMPOS] rellenados desde la ficha y config/clarto.php.',
                'fictitious' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('clarto_form_templates')->where('id', $v1->id)->update(['status' => 'retirado', 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        foreach (['fisica', 'juridica'] as $suffix) {
            $key = 'acuerdo-colaboracion-inmobiliaria-persona-'.$suffix;
            $v2 = DB::table('clarto_form_templates')->where('key', $key)->where('source', 'docx')->whereNull('used_at')->first();
            if ($v2 !== null) {
                DB::table('clarto_form_templates')->where('id', $v2->id)->delete();
                DB::table('clarto_form_templates')->where('key', $key)->where('version', $v2->version - 1)->update(['status' => $v2->status]);
            }
        }
    }
};
