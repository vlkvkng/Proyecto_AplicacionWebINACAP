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
            $table->time('hora_termino')->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE solicitudes_material ADD CONSTRAINT chk_solicitudes_material_horario CHECK (hora_termino IS NULL OR (hora_requerida IS NOT NULL AND hora_termino > hora_requerida))');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE solicitudes_material DROP CONSTRAINT IF EXISTS chk_solicitudes_material_horario');
        }

        Schema::table('solicitudes_material', function (Blueprint $table) {
            $table->dropColumn('hora_termino');
        });
    }
};
