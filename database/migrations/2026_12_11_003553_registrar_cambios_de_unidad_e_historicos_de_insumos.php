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
        foreach (['detalle_solicitud', 'compra_detalles', 'movimientos_inventario'] as $tabla) {
            Schema::table($tabla, function (Blueprint $table) {
                $table->string('unidad')->nullable();
            });
            DB::table($tabla)->whereNotNull('insumo_id')->update([
                'unidad' => DB::raw('(SELECT insumos.unidad FROM insumos WHERE insumos.id = '.$tabla.'.insumo_id)'),
            ]);
        }

        Schema::create('cambios_unidad_insumo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('insumo_id')->constrained('insumos')->restrictOnDelete();
            $table->foreignId('usuario_id')->constrained('usuarios')->restrictOnDelete();
            $table->string('unidad_anterior');
            $table->string('unidad_nueva');
            foreach (['stock_anterior', 'stock_nuevo', 'minimo_anterior', 'minimo_nuevo', 'reserva_anterior', 'reserva_nueva'] as $campo) {
                $table->decimal($campo, 10, 2);
            }
            $table->text('justificacion');
            $table->timestamp('fecha');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('cambios_unidad_insumo')->exists()) {
            throw new RuntimeException('No se puede revertir: existen cambios de unidad con historial que debe conservarse.');
        }
        Schema::dropIfExists('cambios_unidad_insumo');
        foreach (['detalle_solicitud', 'compra_detalles', 'movimientos_inventario'] as $tabla) {
            Schema::table($tabla, function (Blueprint $table) {
                $table->dropColumn('unidad');
            });
        }
    }
};
