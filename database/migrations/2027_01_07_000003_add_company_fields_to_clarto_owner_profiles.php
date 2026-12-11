<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner that is a company (person_type «juridica»): legal form, incorporation date, registered office, commercial
 * registry entry, governing body and up to two representatives (the second one when the directors act jointly), each
 * with their name in parts, id document, position, capacity (director or attorney) and, for an attorney, the power of
 * attorney. The existing representative_name / representative_tax_id are kept: the name is split into its parts
 * (first word, second word, rest) without deleting anything. The ultimate beneficial owner is not recorded yet.
 */
return new class() extends Migration
{
    private const PREFIXES = ['representative', 'representative2'];

    public function up(): void
    {
        Schema::table('clarto_owner_profiles', function (Blueprint $table): void {
            $table->string('legal_form', 30)->nullable();             // sl | slu | sa | sau | cooperativa | cb | sc | asociacion | otra
            $table->date('incorporation_date')->nullable();
            $table->boolean('registered_same_as_fiscal')->default(true);
            $table->string('registered_address')->nullable();
            $table->string('registered_postal_code', 10)->nullable();
            $table->string('registered_city')->nullable();
            $table->string('registered_province')->nullable();
            $table->string('registered_country', 2)->nullable();
            $table->string('registry_name', 150)->nullable();        // «Registro Mercantil de Valencia»
            $table->string('registry_volume', 20)->nullable();      // tomo
            $table->string('registry_folio', 20)->nullable();
            $table->string('registry_sheet', 30)->nullable();       // hoja
            $table->string('registry_entry', 20)->nullable();       // inscripción
            $table->string('board_type', 20)->nullable();           // unico | solidarios | mancomunados | consejo
            foreach (self::PREFIXES as $p) {
                if ($p === 'representative2') {
                    $table->string($p.'_name', 200)->nullable();
                    $table->string($p.'_tax_id', 40)->nullable();
                }
                $table->string($p.'_first_name', 200)->nullable();
                $table->string($p.'_last_name', 200)->nullable();
                $table->string($p.'_second_last_name', 200)->nullable();
                $table->string($p.'_tax_id_type', 10)->nullable();  // nif | nie | passport
                $table->string($p.'_position', 100)->nullable();    // cargo: «administrador único», «consejero delegado»…
                $table->string($p.'_capacity', 20)->nullable();     // administrador | apoderado
                $table->date($p.'_appointed_at')->nullable();       // nombramiento o poder
                $table->string($p.'_notary', 150)->nullable();
                $table->string($p.'_power_protocol', 30)->nullable();
                $table->date($p.'_power_valid_until')->nullable();
                $table->string($p.'_email')->nullable();
                $table->string($p.'_phone', 50)->nullable();
            }
        });

        // representative_name «Ana García López» → first «Ana», last «García», second «López» (the original stays).
        DB::table('clarto_owner_profiles')->whereNotNull('representative_name')->where('representative_name', '!=', '')->orderBy('id')
            ->each(function (object $row): void {
                $parts = preg_split('/\s+/u', trim((string) $row->representative_name)) ?: [];
                DB::table('clarto_owner_profiles')->where('id', $row->id)->update([
                    'representative_first_name' => $parts[0] ?? null,
                    'representative_last_name' => $parts[1] ?? null,
                    'representative_second_last_name' => count($parts) > 2 ? implode(' ', array_slice($parts, 2)) : null,
                ]);
            });
    }

    public function down(): void
    {
        Schema::table('clarto_owner_profiles', function (Blueprint $table): void {
            $columns = ['legal_form', 'incorporation_date', 'registered_same_as_fiscal', 'registered_address', 'registered_postal_code', 'registered_city',
                'registered_province', 'registered_country', 'registry_name', 'registry_volume', 'registry_folio', 'registry_sheet', 'registry_entry', 'board_type',
                'representative2_name', 'representative2_tax_id'];
            foreach (self::PREFIXES as $p) {
                foreach (['first_name', 'last_name', 'second_last_name', 'tax_id_type', 'position', 'capacity', 'appointed_at', 'notary', 'power_protocol',
                    'power_valid_until', 'email', 'phone'] as $c) {
                    $columns[] = $p.'_'.$c;
                }
            }
            $table->dropColumn($columns);
        });
    }
};
