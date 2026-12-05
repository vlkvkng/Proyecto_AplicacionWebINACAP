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
        Schema::table('fallas', function (Blueprint $table) {
            $table->string('severidad', 20)->default('media')->after('estado');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE fallas ADD CONSTRAINT chk_fallas_severidad CHECK (severidad IN ('baja', 'media', 'alta', 'critica'))");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE fallas DROP CONSTRAINT IF EXISTS chk_fallas_severidad');
        }

        Schema::table('fallas', function (Blueprint $table) {
            $table->dropColumn('severidad');
        });
    }
};
