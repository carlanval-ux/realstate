<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * «Correo entrante» → «Responsable de cada área»: a person of the team (user id) instead of a typed e-mail. An e-mail
 * that belongs to a user becomes that user; one that belongs to nobody is dropped (the area falls back to «Otros»).
 */
return new class() extends Migration
{
    public function up(): void
    {
        DB::table('clarto_inbound_mail_settings')->whereNotNull('area_owners')->get(['team_id', 'area_owners'])->each(function ($row): void {
            $owners = [];
            foreach ((array) json_decode((string) $row->area_owners, true) as $key => $value) {
                $id = is_int($value) || ctype_digit((string) $value) ? (int) $value
                    : DB::table('users')->whereRaw('lower(email) = ?', [strtolower(trim((string) $value))])->value('id');
                if ($id !== null) {
                    $owners[$key] = (int) $id;
                }
            }
            DB::table('clarto_inbound_mail_settings')->where('team_id', $row->team_id)->update(['area_owners' => json_encode($owners)]);
        });
    }

    public function down(): void
    {
        DB::table('clarto_inbound_mail_settings')->whereNotNull('area_owners')->get(['team_id', 'area_owners'])->each(function ($row): void {
            $owners = array_filter(array_map(fn ($id) => DB::table('users')->where('id', $id)->value('email'), (array) json_decode((string) $row->area_owners, true)));
            DB::table('clarto_inbound_mail_settings')->where('team_id', $row->team_id)->update(['area_owners' => json_encode($owners)]);
        });
    }
};
