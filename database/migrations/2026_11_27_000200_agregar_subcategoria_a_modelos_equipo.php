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
            $table->foreignId('subcategoria_id')->nullable()->after('categoria_id')->constrained('subcategorias')->nullOnDelete();
            $table->index('subcategoria_id', 'modelos_equipo_subcategoria_id_index');
        });

        DB::table('modelos_equipo')->whereNull('subcategoria_id')->chunkById(100, function ($modelos) {
            foreach ($modelos as $modelo) {
                $marca = DB::table('marcas')->where('id', $modelo->marca_id)->value('nombre');
                if (! $marca) {
                    continue;
                }
                $consulta = DB::table('equipos')
                    ->whereNotNull('subcategoria_id')
                    ->whereRaw('LOWER(TRIM(marca)) = ?', [mb_strtolower(trim($marca))])
                    ->whereRaw('LOWER(TRIM(modelo)) = ?', [mb_strtolower(trim($modelo->nombre))]);
                if ($modelo->categoria_id) {
                    $consulta->where('categoria_id', $modelo->categoria_id);
                }
                $subcategoriaId = $consulta->orderByDesc('id')->value('subcategoria_id');
                if ($subcategoriaId) {
                    DB::table('modelos_equipo')->where('id', $modelo->id)->update(['subcategoria_id' => $subcategoriaId]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('modelos_equipo', function (Blueprint $table) {
            $table->dropIndex('modelos_equipo_subcategoria_id_index');
            $table->dropConstrainedForeignId('subcategoria_id');
        });
    }
};
