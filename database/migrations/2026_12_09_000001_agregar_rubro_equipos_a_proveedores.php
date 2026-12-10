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
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE proveedores DROP CONSTRAINT IF EXISTS proveedores_tipo_check');
            DB::statement("ALTER TABLE proveedores ADD CONSTRAINT chk_proveedores_tipo CHECK (tipo IN ('insumos', 'equipos', 'mantenimiento', 'ambos'))");

            return;
        }

        Schema::table('proveedores', function (Blueprint $table) {
            $table->enum('tipo', ['insumos', 'equipos', 'mantenimiento', 'ambos'])->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('proveedores')->where('tipo', 'equipos')->update(['tipo' => 'ambos']);

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE proveedores DROP CONSTRAINT IF EXISTS chk_proveedores_tipo');
            DB::statement("ALTER TABLE proveedores ADD CONSTRAINT proveedores_tipo_check CHECK (tipo IN ('insumos', 'mantenimiento', 'ambos'))");

            return;
        }

        Schema::table('proveedores', function (Blueprint $table) {
            $table->enum('tipo', ['insumos', 'mantenimiento', 'ambos'])->change();
        });
    }
};
