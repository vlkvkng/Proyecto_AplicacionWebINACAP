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
        foreach (['marcas', 'areas_proveedor', 'unidades_medida'] as $tabla) {
            Schema::create($tabla, function (Blueprint $table) use ($tabla) {
                $table->id();
                $table->string('nombre');
                $table->string('clave')->unique();
                $table->boolean('activo')->default(true);
                if ($tabla === 'unidades_medida') {
                    $table->string('abreviatura', 20);
                    $table->boolean('permite_decimales')->default(false);
                }
                $table->timestamps();
            });
        }

        Schema::create('modelos_equipo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('marca_id')->constrained('marcas')->restrictOnDelete();
            $table->string('nombre');
            $table->string('clave');
            $table->boolean('activo')->default(true);
            $table->unsignedInteger('reserva_clases')->default(0);
            $table->unique(['marca_id', 'clave']);
            $table->timestamps();
        });

        Schema::create('area_proveedor', function (Blueprint $table) {
            $table->foreignId('area_id')->constrained('areas_proveedor')->restrictOnDelete();
            $table->foreignId('proveedor_id')->constrained('proveedores')->cascadeOnDelete();
            $table->primary(['area_id', 'proveedor_id']);
            $table->timestamps();
        });

        Schema::table('insumos', function (Blueprint $table) {
            $table->decimal('stock_minimo_clases', 10, 2)->default(0)->change();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE modelos_equipo ADD CONSTRAINT chk_modelos_reserva CHECK (reserva_clases >= 0)');
        }

        $ahora = now();
        foreach (['Informática', 'Robótica', 'Electrónica', 'Redes'] as $nombre) {
            DB::table('areas_proveedor')->insert(['nombre' => $nombre, 'clave' => mb_strtolower($nombre), 'activo' => true, 'created_at' => $ahora, 'updated_at' => $ahora]);
        }

        $unidades = [
            'unidad' => ['un', false], 'metro' => ['m', true], 'litro' => ['L', true],
            'kilogramo' => ['kg', true], 'gramo' => ['g', true], 'caja' => ['caja', false],
            'par' => ['par', false], 'kit' => ['kit', false], 'rollo' => ['rollo', false],
        ];
        foreach (DB::table('insumos')->distinct()->pluck('unidad') as $unidad) {
            $nombre = trim($unidad);
            if ($nombre !== '' && ! isset($unidades[$nombre])) {
                $unidades[$nombre] = [mb_substr($nombre, 0, 20), true];
            }
        }
        foreach ($unidades as $nombre => [$abreviatura, $decimales]) {
            DB::table('unidades_medida')->insertOrIgnore([
                'nombre' => $nombre, 'clave' => mb_strtolower($nombre), 'abreviatura' => $abreviatura,
                'permite_decimales' => $decimales, 'activo' => true, 'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
        }

        $reservaAnterior = max(0, (int) (DB::table('parametros_sistema')->where('clave', 'stock_minimo_clases_default')->value('valor') ?? 1));
        foreach (DB::table('equipos')->select('marca', 'modelo')->distinct()->get() as $equipo) {
            $marca = trim($equipo->marca);
            $modelo = trim($equipo->modelo);
            if ($marca === '' || $modelo === '') {
                continue;
            }
            DB::table('marcas')->insertOrIgnore(['nombre' => $marca, 'clave' => mb_strtolower($marca), 'activo' => true, 'created_at' => $ahora, 'updated_at' => $ahora]);
            $marcaId = DB::table('marcas')->where('clave', mb_strtolower($marca))->value('id');
            DB::table('modelos_equipo')->insertOrIgnore([
                'marca_id' => $marcaId, 'nombre' => $modelo, 'clave' => mb_strtolower($modelo),
                'activo' => true, 'reserva_clases' => $reservaAnterior, 'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('insumos')->whereRaw('stock_minimo_clases <> ROUND(stock_minimo_clases, 0)')->exists()) {
            throw new RuntimeException('No se puede revertir: existen reservas con decimales.');
        }
        Schema::table('insumos', function (Blueprint $table) {
            $table->integer('stock_minimo_clases')->default(2)->change();
        });
        Schema::dropIfExists('area_proveedor');
        Schema::dropIfExists('modelos_equipo');
        Schema::dropIfExists('unidades_medida');
        Schema::dropIfExists('areas_proveedor');
        Schema::dropIfExists('marcas');
    }
};
