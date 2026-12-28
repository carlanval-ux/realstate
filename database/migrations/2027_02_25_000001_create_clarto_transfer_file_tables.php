<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Traspasos»: the file of each business, its people, the documents asked for and what is sent for signature. What is
 * added to tables that already have rows has no foreign key: SQLite would build the whole table again.
 */
return new class() extends Migration
{
    /** @var array<string, list<string>> table => columns added to it, each with its index */
    private const LINKS = ['clarto_transfer_quotes' => ['transfer_id'], 'clarto_documents' => ['transfer_id', 'transfer_request_id']];

    public function up(): void
    {
        Schema::create('clarto_transfers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('referencia', 30);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('estado', 20)->default('preparacion');
            $table->string('nombre', 200);
            $table->string('razon_social', 200)->nullable();
            $table->string('nif', 20)->nullable();
            $table->string('actividad', 200)->nullable();
            $table->string('cnae', 20)->nullable();
            $table->string('direccion', 300)->nullable();
            $table->string('municipio', 120)->nullable();
            $table->string('municipio_ine', 5)->nullable();
            $table->string('provincia', 120)->nullable();
            $table->string('procedencia', 30)->nullable();
            $table->foreignId('property_id')->nullable()->constrained('real_estate_properties')->nullOnDelete();
            $table->json('precios')->nullable();
            $table->json('local')->nullable();
            // Encrypted, so not JSON for the database.
            $table->longText('economia')->nullable();
            $table->longText('laboral')->nullable();
            $table->text('notas')->nullable();
            $table->json('historial')->nullable();
            $table->timestamps();
            $table->unique(['team_id', 'referencia']);
            $table->index(['team_id', 'estado']);
            $table->index(['team_id', 'user_id']);
        });
        Schema::create('clarto_transfer_people', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('transfer_id')->constrained('clarto_transfers')->cascadeOnDelete();
            $table->foreignId('party_id')->constrained('real_estate_parties')->cascadeOnDelete();
            $table->string('rol', 30);
            $table->foreignId('representa_id')->nullable()->constrained('clarto_transfer_people')->nullOnDelete();
            $table->text('nota')->nullable();
            $table->timestamps();
            $table->unique(['transfer_id', 'party_id', 'rol']);
        });
        Schema::create('clarto_transfer_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('transfer_id')->constrained('clarto_transfers')->cascadeOnDelete();
            $table->foreignId('person_id')->nullable()->constrained('clarto_transfer_people')->nullOnDelete();
            $table->string('parte', 20);
            $table->string('categoria', 40);
            $table->string('clave', 60)->nullable();
            $table->string('nombre', 200);
            $table->string('estado', 20)->default('pendiente');
            $table->date('pedido_el')->nullable();
            $table->date('caduca_el')->nullable();
            $table->text('nota')->nullable();
            $table->foreignId('revisado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revisado_at')->nullable();
            $table->timestamps();
            $table->index(['transfer_id', 'categoria']);
            $table->unique(['transfer_id', 'clave']);
        });
        Schema::create('clarto_transfer_signatures', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('transfer_id')->nullable()->constrained('clarto_transfers')->nullOnDelete();
            $table->foreignId('quote_id')->nullable()->constrained('clarto_transfer_quotes')->nullOnDelete();
            $table->foreignId('payer_id')->nullable()->constrained('clarto_transfer_payers')->nullOnDelete();
            $table->foreignId('person_id')->nullable()->constrained('clarto_transfer_people')->nullOnDelete();
            $table->string('tipo', 40);
            $table->foreignId('signature_request_id')->unique()->constrained('clarto_signature_requests')->cascadeOnDelete();
            $table->foreignId('enviado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        // The references of the files go by their own count, in the same row as those of the quotes.
        Schema::table('clarto_transfer_counters', fn (Blueprint $table) => $table->unsignedInteger('last_transfer')->default(0));
        foreach (self::LINKS as $name => $columns) {
            Schema::table($name, function (Blueprint $table) use ($columns): void {
                foreach ($columns as $column) {
                    $table->unsignedBigInteger($column)->nullable()->index();
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::LINKS as $name => $columns) {
            Schema::table($name, function (Blueprint $table) use ($columns): void {
                foreach ($columns as $column) {
                    $table->dropIndex([$column]);
                }
                $table->dropColumn($columns);
            });
        }
        Schema::table('clarto_transfer_counters', fn (Blueprint $table) => $table->dropColumn('last_transfer'));
        foreach (['clarto_transfer_signatures', 'clarto_transfer_requests', 'clarto_transfer_people', 'clarto_transfers'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
