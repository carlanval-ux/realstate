<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * «WhatsApp por vincular» is gone (the owner's decision: inbound WhatsApp is handled in GoHighLevel). The messages
 * still waiting in it, or dismissed from it, become ordinary received messages without contact.
 */
return new class() extends Migration
{
    public function up(): void
    {
        DB::table('clarto_communications')->whereIn('status', ['sin_vincular', 'descartado'])
            ->update(['status' => 'recibido', 'candidates' => null]);
    }

    public function down(): void
    {
        // Nothing to restore: the queue no longer exists.
    }
};
