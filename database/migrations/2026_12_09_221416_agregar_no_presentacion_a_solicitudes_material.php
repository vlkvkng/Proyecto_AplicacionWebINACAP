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
        Schema::table('solicitudes_material', function (Blueprint $table) {
            $table->foreignId('no_presentacion_por')->nullable()->constrained('usuarios')->restrictOnDelete();
            $table->timestamp('no_presentacion_en')->nullable();
            $table->text('observaciones_no_presentacion')->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE solicitudes_material DROP CONSTRAINT IF EXISTS solicitudes_material_estado_check');
            DB::statement("ALTER TABLE solicitudes_material ADD CONSTRAINT solicitudes_material_estado_check CHECK (estado IN ('pendiente', 'aprobada', 'rechazada', 'sin_disponibilidad', 'entregada_abierta', 'cerrada', 'cancelada', 'no_se_presento'))");
            DB::statement("ALTER TABLE solicitudes_material ADD CONSTRAINT chk_solicitudes_no_presentacion CHECK (estado <> 'no_se_presento' OR (no_presentacion_por IS NOT NULL AND no_presentacion_en IS NOT NULL))");
        } else {
            Schema::table('solicitudes_material', function (Blueprint $table) {
                $table->enum('estado', ['pendiente', 'aprobada', 'rechazada', 'sin_disponibilidad', 'entregada_abierta', 'cerrada', 'cancelada', 'no_se_presento'])->default('pendiente')->change();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('solicitudes_material')->where('estado', 'no_se_presento')->exists()) {
            throw new RuntimeException('No se puede revertir: existen solicitudes con una no presentación registrada.');
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE solicitudes_material DROP CONSTRAINT IF EXISTS chk_solicitudes_no_presentacion');
            DB::statement('ALTER TABLE solicitudes_material DROP CONSTRAINT IF EXISTS solicitudes_material_estado_check');
            DB::statement("ALTER TABLE solicitudes_material ADD CONSTRAINT solicitudes_material_estado_check CHECK (estado IN ('pendiente', 'aprobada', 'rechazada', 'sin_disponibilidad', 'entregada_abierta', 'cerrada', 'cancelada'))");
        } else {
            Schema::table('solicitudes_material', function (Blueprint $table) {
                $table->enum('estado', ['pendiente', 'aprobada', 'rechazada', 'sin_disponibilidad', 'entregada_abierta', 'cerrada', 'cancelada'])->default('pendiente')->change();
            });
        }

        Schema::table('solicitudes_material', function (Blueprint $table) {
            $table->dropConstrainedForeignId('no_presentacion_por');
            $table->dropColumn(['no_presentacion_en', 'observaciones_no_presentacion']);
        });
    }
};
