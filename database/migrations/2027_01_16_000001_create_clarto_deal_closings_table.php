<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Cierre de la operación» of a property (App\Models\DealClosing): arras, deed or rental contract, final price and the
 * fees charged to each side. One row per attempt: when the buyer forfeits the arras (sale mandate, clause 2.3) the row
 * keeps its data with forfeited_on and the refund, and the next buyer gets a new row. Nothing is ever overwritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clarto_deal_closings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('team_id')->index();
            $table->unsignedBigInteger('property_id')->index();
            $table->string('operation', 10);                       // venta | alquiler
            $table->date('deposit_on')->nullable();                // arras
            $table->date('completion_on')->nullable();             // escritura (venta) o firma del contrato (alquiler)
            $table->decimal('listed_price', 14, 2)->nullable();    // precio publicado al registrar el cierre
            $table->decimal('final_price', 14, 2)->nullable();
            $table->decimal('fee_owner', 12, 2)->nullable();       // honorarios a la propiedad, sin IVA
            $table->decimal('fee_buyer', 12, 2)->nullable();       // honorarios al comprador o al inquilino, sin IVA
            $table->date('forfeited_on')->nullable();              // arras perdidas por el comprador
            $table->decimal('owner_refund', 12, 2)->nullable();    // lo devuelto a la propiedad (50 % de lo percibido)
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clarto_deal_closings');
    }
};
