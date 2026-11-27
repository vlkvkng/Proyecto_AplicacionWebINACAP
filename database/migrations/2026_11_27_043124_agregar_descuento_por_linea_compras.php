<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('compra_detalles', function (Blueprint $table) {
            $table->decimal('descuento_porcentaje', 5, 2)->default(0);
            $table->decimal('descuento_monto', 14, 2)->default(0);
        });

        DB::table('compra_detalles')->update([
            'descuento_porcentaje' => 0,
            'descuento_monto' => 0,
        ]);

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE compra_detalles ADD CONSTRAINT chk_compra_detalle_descuento CHECK (descuento_porcentaje >= 0 AND descuento_porcentaje <= 100 AND descuento_monto >= 0)');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE compra_detalles DROP CONSTRAINT IF EXISTS chk_compra_detalle_descuento');
        }

        Schema::table('compra_detalles', fn (Blueprint $table) => $table->dropColumn(['descuento_porcentaje', 'descuento_monto']));
    }
};
