<?php

use App\Models\Compra;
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
        $esNumero = DB::getDriverName() === 'pgsql' ? "TRIM(numero_documento) ~ '^[0-9]+$'" : "TRIM(numero_documento) <> '' AND TRIM(numero_documento) NOT GLOB '*[^0-9]*'";
        $folio = "CASE WHEN {$esNumero} THEN COALESCE(NULLIF(LTRIM(TRIM(numero_documento), '0'), ''), '0') ELSE UPPER(TRIM(numero_documento)) END";
        if (DB::table('compras')->selectRaw('proveedor_id, '.$folio.' as folio, COUNT(*) total')->groupBy('proveedor_id')->groupByRaw($folio)->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Existen folios equivalentes del mismo proveedor. Deben revisarse antes de habilitar las recepciones.');
        }
        foreach (['equipos' => 'LOWER(TRIM(numero_serie))', 'documentos' => 'hash_sha256'] as $tabla => $expresion) {
            $duplicados = DB::table($tabla)->selectRaw($expresion.' as valor, COUNT(*) as total')
                ->when($tabla === 'equipos', fn ($q) => $q->whereRaw("TRIM(numero_serie) <> ''"))
                ->when($tabla === 'documentos', fn ($q) => $q->where('documentable_type', Compra::class)->whereNotNull('hash_sha256')->where('hash_sha256', '<>', ''))
                ->groupByRaw($expresion)->havingRaw('COUNT(*) > 1')->exists();
            if ($duplicados) {
                throw new RuntimeException("Existen identificadores duplicados en {$tabla}. Deben corregirse antes de habilitar las recepciones.");
            }
        }
        Schema::table('compras', function (Blueprint $table) {
            $table->decimal('monto_neto', 14, 2)->default(0);
            $table->decimal('monto_iva', 14, 2)->default(0);
            $table->decimal('descuento', 14, 2)->default(0);
        });
        Schema::table('compra_detalles', function (Blueprint $table) {
            $table->string('tipo_item', 20)->default('insumo');
            $table->string('codigo_proveedor', 100)->nullable();
            $table->decimal('cantidad_recibida', 10, 2)->default(0);
            $table->foreignId('modelo_equipo_id')->nullable()->constrained('modelos_equipo')->restrictOnDelete();
            $table->json('ficha_equipo')->nullable();
        });
        Schema::create('recepciones_compra', function (Blueprint $table) {
            $table->id();
            $table->foreignId('compra_id')->constrained('compras')->restrictOnDelete();
            $table->foreignId('recibida_por')->constrained('usuarios')->restrictOnDelete();
            $table->uuid('clave')->unique();
            $table->string('hash_solicitud', 64);
            $table->timestamp('fecha');
            $table->timestamps();
        });
        Schema::create('recepcion_compra_detalles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recepcion_compra_id')->constrained('recepciones_compra')->restrictOnDelete();
            $table->foreignId('compra_detalle_id')->constrained('compra_detalles')->restrictOnDelete();
            $table->decimal('cantidad', 10, 2);
            $table->unique(['recepcion_compra_id', 'compra_detalle_id']);
            $table->timestamps();
        });
        Schema::table('equipos', function (Blueprint $table) {
            $table->foreignId('compra_detalle_id')->nullable()->constrained('compra_detalles')->restrictOnDelete();
            $table->foreignId('recepcion_compra_id')->nullable()->constrained('recepciones_compra')->restrictOnDelete();
        });
        Schema::table('movimientos_inventario', function (Blueprint $table) {
            $table->foreignId('recepcion_compra_id')->nullable()->constrained('recepciones_compra')->restrictOnDelete();
        });
        DB::table('compra_detalles')->whereNull('insumo_id')->update(['tipo_item' => 'otro']);
        foreach (DB::table('compras')->orderBy('id')->lazyById() as $compra) {
            $lineas = DB::table('compra_detalles')->where('compra_id', $compra->id)->get();
            $iva = (float) $lineas->sum('impuesto');
            DB::table('compras')->where('id', $compra->id)->update(['monto_neto' => max(0, (float) $compra->monto_total - $iva), 'monto_iva' => $iva]);
            if ($compra->estado === 'ingresada_inventario') {
                DB::table('compra_detalles')->where('compra_id', $compra->id)->update(['cantidad_recibida' => DB::raw('cantidad')]);
            }
        }
        DB::statement("CREATE UNIQUE INDEX equipos_serie_normalizada_unique ON equipos (LOWER(TRIM(numero_serie))) WHERE TRIM(numero_serie) <> ''");
        DB::statement('CREATE UNIQUE INDEX compras_folio_normalizado_unique ON compras (proveedor_id, ('.$folio.'))');
        DB::statement("CREATE UNIQUE INDEX documentos_compra_hash_unique ON documentos (hash_sha256) WHERE documentable_type = '".Compra::class."' AND hash_sha256 <> ''");
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE compra_detalles ADD CONSTRAINT chk_compra_recibida CHECK (cantidad_recibida >= 0 AND cantidad_recibida <= cantidad)');
            DB::statement('ALTER TABLE recepcion_compra_detalles ADD CONSTRAINT chk_recepcion_cantidad CHECK (cantidad > 0)');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE compra_detalles DROP CONSTRAINT IF EXISTS chk_compra_recibida');
        }
        DB::statement('DROP INDEX IF EXISTS documentos_compra_hash_unique');
        DB::statement('DROP INDEX IF EXISTS equipos_serie_normalizada_unique');
        DB::statement('DROP INDEX IF EXISTS compras_folio_normalizado_unique');
        Schema::table('equipos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('compra_detalle_id');
            $table->dropConstrainedForeignId('recepcion_compra_id');
        });
        Schema::table('movimientos_inventario', fn (Blueprint $table) => $table->dropConstrainedForeignId('recepcion_compra_id'));
        Schema::dropIfExists('recepcion_compra_detalles');
        Schema::dropIfExists('recepciones_compra');
        Schema::table('compra_detalles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('modelo_equipo_id');
            $table->dropColumn(['tipo_item', 'codigo_proveedor', 'cantidad_recibida', 'ficha_equipo']);
        });
        Schema::table('compras', fn (Blueprint $table) => $table->dropColumn(['monto_neto', 'monto_iva', 'descuento']));
    }
};
