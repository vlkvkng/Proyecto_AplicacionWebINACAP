<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('modelos_equipo', function (Blueprint $table) {
            $table->foreignId('categoria_id')->nullable()->after('marca_id')->constrained('categorias')->nullOnDelete();
            $table->index('categoria_id', 'modelos_equipo_categoria_id_index');
        });

        DB::table('modelos_equipo')->whereNull('categoria_id')->chunkById(100, function ($modelos) {
            foreach ($modelos as $modelo) {
                $marca = DB::table('marcas')->where('id', $modelo->marca_id)->value('nombre');
                if (! $marca) {
                    continue;
                }
                $categoriaId = DB::table('equipos')
                    ->whereNotNull('categoria_id')
                    ->whereRaw('LOWER(TRIM(marca)) = ?', [mb_strtolower(trim($marca))])
                    ->whereRaw('LOWER(TRIM(modelo)) = ?', [mb_strtolower(trim($modelo->nombre))])
                    ->orderByDesc('id')
                    ->value('categoria_id');
                if ($categoriaId) {
                    DB::table('modelos_equipo')->where('id', $modelo->id)->update(['categoria_id' => $categoriaId]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('modelos_equipo', function (Blueprint $table) {
            $table->dropIndex('modelos_equipo_categoria_id_index');
            $table->dropConstrainedForeignId('categoria_id');
        });
    }
};
