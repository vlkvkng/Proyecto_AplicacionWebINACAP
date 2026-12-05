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
        Schema::table('solicitudes_cotizacion', function (Blueprint $table) {
            $table->string('tipo', 20)->default('insumos')->after('creada_por');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE solicitudes_cotizacion ADD CONSTRAINT chk_solicitudes_cotizacion_tipo CHECK (tipo IN ('insumos', 'equipos', 'mantenimiento'))");
        }

        Schema::table('cotizaciones', function (Blueprint $table) {
            $table->unsignedSmallInteger('plazo_entrega_dias')->nullable()->after('fecha_recepcion');
            $table->unsignedSmallInteger('garantia_meses')->nullable()->after('plazo_entrega_dias');
            $table->text('observaciones')->nullable()->after('garantia_meses');
        });

        Schema::create('mantenimiento_solicitud_cotizacion', function (Blueprint $table) {
            $table->foreignId('solicitud_cotizacion_id')->constrained('solicitudes_cotizacion')->cascadeOnDelete();
            $table->foreignId('mantenimiento_id')->constrained('mantenimientos')->cascadeOnDelete();
            $table->primary(['solicitud_cotizacion_id', 'mantenimiento_id'], 'mant_sol_cotiz_pk');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('mantenimiento_solicitud_cotizacion');

        Schema::table('cotizaciones', function (Blueprint $table) {
            $table->dropColumn(['plazo_entrega_dias', 'garantia_meses', 'observaciones']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE solicitudes_cotizacion DROP CONSTRAINT IF EXISTS chk_solicitudes_cotizacion_tipo');
        }

        Schema::table('solicitudes_cotizacion', function (Blueprint $table) {
            $table->dropColumn('tipo');
        });
    }
};
