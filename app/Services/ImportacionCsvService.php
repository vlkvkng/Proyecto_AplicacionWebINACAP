<?php

namespace App\Services;

use App\Models\AreaProveedor;
use App\Models\Carrera;
use App\Models\Categoria;
use App\Models\Marca;
use App\Models\ModeloEquipo;
use App\Models\Proveedor;
use App\Models\Subcategoria;
use App\Models\Ubicacion;
use App\Models\UnidadMedida;
use App\Support\ArchivoSeguro;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class ImportacionCsvService
{
    public function __construct(private CsvService $csv, private ReferenciasCsvService $referencias) {}

    public function previsualizar(string $modulo, string $ruta, string $duplicados): array
    {
        $filas = $this->preparar($modulo, $ruta, $duplicados);
        $resumen = ['crear' => 0, 'actualizar' => 0, 'saltar' => 0, 'error' => 0];
        $vista = [];
        $versiones = [];
        $claves = [];
        DB::beginTransaction();
        try {
            foreach ($filas as $fila) {
                $linea = $fila['linea'];
                $clave = '';
                try {
                    $clave = $this->identidad($modulo, $fila['datos']);
                    $claveInterna = $this->identidad($modulo, $fila['datos'], true);
                    if (isset($claves[$claveInterna])) {
                        throw ValidationException::withMessages(['duplicado' => 'La misma clave ya aparece en la fila '.$claves[$claveInterna].'. Deje un único registro por clave en el archivo.']);
                    }
                    $claves[$claveInterna] = $linea;
                    $resultado = DB::transaction(fn () => $this->procesar($modulo, $fila['datos'], $duplicados));
                    $versiones[$linea] = $resultado['version'];
                    $accion = $resultado['accion'];
                    $errores = [];
                } catch (ValidationException|AuthorizationException|InvalidArgumentException|QueryException $e) {
                    $accion = 'error';
                    $errores = $this->errores($e);
                }
                $resumen[$accion]++;
                $datos = array_map(fn ($valor) => Str::limit($valor, 200), $fila['datos']);
                $vista[] = compact('linea', 'clave', 'accion', 'errores', 'datos');
            }
        } finally {
            DB::rollBack();
            $this->referencias->reiniciar();
        }
        $token = null;
        if ($resumen['error'] === 0) {
            $token = (string) Str::uuid();
            Cache::put('csv-vista:'.$token, [
                'usuario' => Auth::id(), 'modulo' => $modulo, 'duplicados' => $duplicados,
                'hash' => hash_file('sha256', $ruta), 'versiones' => $versiones,
            ], now()->addMinutes(15));
        }

        return ['filas' => $vista, 'resumen' => $resumen, 'token' => $token];
    }

    public function confirmar(string $modulo, string $ruta, string $duplicados, ?string $token): array
    {
        $filas = $this->preparar($modulo, $ruta, $duplicados);
        if (! $token || ! Str::isUuid($token)) {
            throw ValidationException::withMessages(['archivo' => 'Previsualice el archivo antes de importar.']);
        }
        $resultado = Cache::lock('csv-confirmacion:'.$token, 300)->get(function () use ($modulo, $ruta, $duplicados, $token, $filas) {
            $vista = Cache::get('csv-vista:'.$token);
            if (! $vista || $vista['usuario'] !== Auth::id() || $vista['modulo'] !== $modulo || $vista['duplicados'] !== $duplicados || ! hash_equals($vista['hash'], hash_file('sha256', $ruta))) {
                throw ValidationException::withMessages(['archivo' => 'La vista previa venció, cambió o ya se utilizó. Vuelva a previsualizar el archivo.']);
            }
            Cache::forget('csv-vista:'.$token);
            $this->referencias->reiniciar();
            try {
                return DB::transaction(function () use ($modulo, $duplicados, $filas, $vista) {
                    $resumen = ['crear' => 0, 'actualizar' => 0, 'saltar' => 0];
                    foreach ($filas as $fila) {
                        try {
                            $resultado = $this->procesar($modulo, $fila['datos'], $duplicados, $vista['versiones'][$fila['linea']], true);
                        } catch (ValidationException|AuthorizationException|InvalidArgumentException|QueryException $e) {
                            throw ValidationException::withMessages(['archivo' => 'Fila '.$fila['linea'].': '.implode(' ', $this->errores($e)).' No se guardó ningún registro del archivo.']);
                        }
                        $resumen[$resultado['accion']]++;
                    }

                    return $resumen;
                });
            } finally {
                $this->referencias->reiniciar();
            }
        });
        if ($resultado === false) {
            throw ValidationException::withMessages(['archivo' => 'Esta importación ya se está procesando.']);
        }

        return $resultado;
    }

    public function descartar(?string $token): void
    {
        $vista = $token && Str::isUuid($token) ? Cache::get('csv-vista:'.$token) : null;
        if ($vista && $vista['usuario'] === Auth::id()) {
            Cache::forget('csv-vista:'.$token);
        }
    }

    private function preparar(string $modulo, string $ruta, string $duplicados): array
    {
        ArchivoSeguro::validarRuta($ruta, ['csv'], ArchivoSeguro::LIMITE_CSV_KB, 'archivo');
        EsquemaCsv::comprobar($modulo);
        Gate::authorize('datos.importar', $modulo);
        Validator::make(['duplicados' => $duplicados], ['duplicados' => ['required', Rule::in(['rechazar', 'actualizar', 'saltar'])]])->validate();
        $this->referencias->reiniciar();
        $filas = $this->csv->leer($ruta, $modulo);
        if ($modulo === 'ubicaciones') {
            usort($filas, fn ($a, $b) => substr_count($a['datos']['ubicacion_ruta'], '>') <=> substr_count($b['datos']['ubicacion_ruta'], '>'));
        }

        return $filas;
    }

    private function identidad(string $modulo, array $datos, bool $interna = false): string
    {
        $campos = match ($modulo) {
            'equipos', 'insumos' => ['codigo_barras'], 'carreras' => ['codigo'], 'proveedores' => ['rut'],
            'modelos' => ['marca', 'modelo'], 'ubicaciones' => ['carrera_codigo', 'ubicacion_ruta'], default => ['nombre'],
        };
        $valores = [];
        foreach ($campos as $campo) {
            $valor = trim($datos[$campo]);
            if (mb_strlen($valor) > ($campo === 'ubicacion_ruta' ? 2048 : 255)) {
                throw ValidationException::withMessages([$campo => "El campo {$campo} es demasiado largo."]);
            }
            if ($valor === '') {
                throw ValidationException::withMessages([$campo => "El campo {$campo} es obligatorio para identificar el registro."]);
            }
            if ($campo === 'rut') {
                $valor = FormatoHelper::formatearRut($valor) ?? $valor;
            } elseif ($campo === 'ubicacion_ruta') {
                $valor = $this->referencias->normalizarRuta($valor);
            }
            $valores[] = mb_strtolower($valor);
        }

        return $interna ? json_encode($valores, JSON_THROW_ON_ERROR) : implode(' / ', $valores);
    }

    private function buscar(string $modulo, array $datos): ?Model
    {
        if ($modulo === 'ubicaciones') {
            $registro = $this->referencias->ubicacion($datos['carrera_codigo'], $datos['ubicacion_ruta'], false);

            return $registro ? Ubicacion::whereKey($registro->id)->lockForUpdate()->first() : null;
        }
        $clase = EsquemaCsv::MODELOS[$modulo];
        if ($modulo === 'modelos') {
            $marca = $this->porClave(Marca::class, $datos['marca'], 'marca');

            return ModeloEquipo::where('marca_id', $marca->id)->where('clave', mb_strtolower(trim($datos['modelo'])))->lockForUpdate()->first();
        }
        if (in_array($modulo, ['marcas', 'unidades', 'areas'], true)) {
            return $clase::where('clave', mb_strtolower(trim($datos['nombre'])))->lockForUpdate()->first();
        }
        if ($modulo === 'proveedores') {
            return Proveedor::where('rut', FormatoHelper::formatearRut($datos['rut']) ?? trim($datos['rut']))->lockForUpdate()->first();
        }
        $campo = $modulo === 'carreras' ? 'codigo' : 'codigo_barras';
        $registros = $clase::whereRaw('LOWER(TRIM('.$campo.')) = ?', [mb_strtolower(trim($datos[$campo]))])->lockForUpdate()->get();
        if ($registros->count() > 1) {
            throw ValidationException::withMessages([$campo => 'Hay más de un registro con esta clave; corrija la ambigüedad antes de importar.']);
        }

        return $registros->first();
    }

    private function version(?Model $registro): ?string
    {
        if (! $registro) {
            return null;
        }
        $datos = $registro->getAttributes();
        ksort($datos);
        if ($registro instanceof Proveedor) {
            $datos['carreras'] = $registro->carreras()->orderBy('carreras.id')->pluck('carreras.id')->all();
            $datos['areas'] = $registro->areas()->orderBy('areas_proveedor.id')->pluck('areas_proveedor.id')->all();
        }

        return hash('sha256', json_encode($datos, JSON_THROW_ON_ERROR));
    }

    private function procesar(string $modulo, array $datos, string $duplicados, ?string $versionEsperada = null, bool $confirmando = false): array
    {
        $this->identidad($modulo, $datos);
        $registro = $this->buscar($modulo, $datos);
        $version = $this->version($registro);
        if ($confirmando && $version !== $versionEsperada) {
            throw ValidationException::withMessages(['registro' => 'El registro cambió desde la vista previa. Vuelva a previsualizar para revisar los datos actuales.']);
        }
        if ($registro && $duplicados === 'rechazar') {
            throw ValidationException::withMessages(['duplicado' => 'El registro ya existe. Elija Actualizar o Saltar, o corrija el archivo.']);
        }
        if ($registro && $duplicados === 'saltar') {
            return ['accion' => 'saltar', 'version' => $version];
        }
        if ($registro && ! in_array($modulo, ['carreras', 'ubicaciones'], true)) {
            Gate::authorize('update', $registro);
        } elseif (! $registro && ! in_array($modulo, ['carreras', 'ubicaciones'], true)) {
            Gate::authorize('create', EsquemaCsv::MODELOS[$modulo]);
        }
        $nuevo = ! $registro;
        $this->guardar($modulo, $datos, $registro);

        return ['accion' => $nuevo ? 'crear' : 'actualizar', 'version' => $version];
    }

    private function guardar(string $modulo, array $datos, ?Model $registro): void
    {
        if (in_array($modulo, ['marcas', 'modelos', 'unidades', 'areas'], true)) {
            $entrada = ['nombre' => $datos[$modulo === 'modelos' ? 'modelo' : 'nombre']];
            if ($modulo === 'modelos') {
                $entrada['marca_id'] = $this->porClave(Marca::class, $datos['marca'], 'marca')->id;
                $slugCategoria = mb_strtolower(trim($datos['categoria'] ?? ''));
                $categoria = $slugCategoria !== ''
                    ? Categoria::whereRaw('LOWER(slug) = ?', [$slugCategoria])->where('activo', true)->first()
                    : null;
                if (! $categoria && $registro?->categoria_id) {
                    $entrada['categoria_id'] = (int) $registro->categoria_id;
                } elseif (! $categoria) {
                    throw ValidationException::withMessages(['categoria' => 'La categoría indicada no existe o está inactiva.']);
                } else {
                    $entrada['categoria_id'] = $categoria->id;
                }
                $slugSubcategoria = mb_strtolower(trim($datos['subcategoria'] ?? ''));
                $subcategoria = $slugSubcategoria !== ''
                    ? Subcategoria::whereRaw('LOWER(slug) = ?', [$slugSubcategoria])->where('activo', true)->first()
                    : null;
                if ($subcategoria && (int) $subcategoria->categoria_id !== (int) $entrada['categoria_id']) {
                    throw ValidationException::withMessages(['subcategoria' => 'La subcategoría indicada no pertenece a la categoría del modelo.']);
                }
                if ($subcategoria) {
                    $entrada['subcategoria_id'] = $subcategoria->id;
                } elseif ($slugSubcategoria !== '') {
                    throw ValidationException::withMessages(['subcategoria' => 'La subcategoría indicada no existe o está inactiva.']);
                } elseif ($registro?->subcategoria_id && (int) $registro->categoria_id === (int) $entrada['categoria_id']) {
                    $entrada['subcategoria_id'] = (int) $registro->subcategoria_id;
                }
            } elseif ($modulo === 'unidades') {
                $entrada['abreviatura'] = $datos['abreviatura'];
                $entrada['permite_decimales'] = $this->booleano($datos['permite_decimales'], $registro?->permite_decimales ?? false, 'permite_decimales');
            }
            $activo = $this->booleano($datos['activo'], $registro?->activo ?? true, 'activo');
            $reserva = $modulo === 'modelos' ? $this->numero($datos['reserva_clases'], $registro?->reserva_clases ?? 0, 'reserva_clases') : 0;
            if ($modulo === 'modelos') {
                Validator::make(['reserva_clases' => $reserva], ['reserva_clases' => 'required|integer|min:0|max:1000000'])->validate();
            }
            $guardado = app(CatalogoService::class)->guardar($modulo, $entrada, $registro?->id);
            $guardado->update(['activo' => $activo, ...($modulo === 'modelos' ? ['reserva_clases' => $reserva] : [])]);

            return;
        }
        if ($modulo === 'carreras') {
            $entrada = ['codigo' => strtoupper(trim($datos['codigo'])), 'nombre' => $datos['nombre'], 'activa' => $this->booleano($datos['activa'], $registro?->activa ?? true, 'activa')];
            Validator::make($entrada, ['codigo' => ['required', 'string', 'max:30', Rule::unique('carreras', 'codigo')->ignore($registro?->id)], 'nombre' => 'required|string|max:150', 'activa' => 'boolean'])->validate();
            $registro ? $registro->update($entrada) : Carrera::create($entrada);

            return;
        }
        if ($modulo === 'ubicaciones') {
            $carrera = $this->referencias->carrera($datos['carrera_codigo']);
            if ($registro) {
                $entrada = ['carrera_id' => $carrera->id, 'padre_id' => $registro->padre_id, 'nombre' => $registro->nombre, 'tipo' => $datos['tipo']];
            } else {
                $ruta = explode(' > ', $this->referencias->normalizarRuta($datos['ubicacion_ruta']));
                $nombre = array_pop($ruta);
                $padre = $ruta ? $this->referencias->ubicacion($datos['carrera_codigo'], implode(' > ', $ruta)) : null;
                $entrada = ['carrera_id' => $carrera->id, 'padre_id' => $padre?->id, 'nombre' => $nombre, 'tipo' => $datos['tipo']];
            }
            Validator::make($entrada, ['nombre' => 'required|string|max:255', 'tipo' => ['required', Rule::in(UbicacionService::TIPOS_VALIDOS)]])->validate();
            $service = app(UbicacionService::class);
            $guardado = $registro ? $service->actualizarUbicacion($registro, $entrada) : $service->registrarUbicacion($entrada);
            $this->referencias->actualizar($guardado);

            return;
        }
        if ($modulo === 'proveedores') {
            $carreras = array_map(fn ($codigo) => $this->referencias->carrera($codigo)->id, $this->csv->separarLista($datos['carreras']));
            $areas = array_map(fn ($nombre) => $this->porClave(AreaProveedor::class, $nombre, 'areas')->id, $this->csv->separarLista($datos['areas']));
            $entrada = [
                'rut' => $datos['rut'], 'razon_social' => $datos['razon_social'], 'correo' => $datos['correo'], 'telefono' => $datos['telefono'] ?: null,
                'tipo' => $datos['tipo'], 'activo' => $this->booleano($datos['activo'], $registro?->activo ?? true, 'activo'),
                'carreras_ids' => $carreras, 'areas_ids' => $areas,
            ];
            Validator::make($entrada, ['rut' => 'required|string|max:20', 'razon_social' => 'required|string|max:255', 'correo' => 'required|email|max:255', 'telefono' => 'nullable|string|max:30'])->validate();
            $service = app(ProveedorService::class);
            $registro ? $service->actualizarProveedor($registro, $entrada) : $service->registrarProveedor($entrada);

            return;
        }
        $ubicacion = $this->referencias->ubicacion($datos['carrera_codigo'], $datos['ubicacion_ruta']);
        if ($modulo === 'equipos') {
            $marca = $this->porClave(Marca::class, $datos['marca'], 'marca');
            $modelo = ModeloEquipo::where('marca_id', $marca->id)->where('clave', mb_strtolower(trim($datos['modelo'])))->first();
            $categoria = Categoria::where('slug', $datos['categoria'])->first();
            $subcategoria = $datos['subcategoria'] !== '' ? Subcategoria::where('slug', $datos['subcategoria'])->first() : null;
            if (! $modelo || ! $categoria || ($datos['subcategoria'] !== '' && ! $subcategoria)) {
                throw ValidationException::withMessages(['referencias' => 'No existe la categoría, subcategoría o modelo asociado a esa marca. Importe primero los catálogos correspondientes.']);
            }
            $entrada = [
                'codigo_barras' => strtoupper(trim($datos['codigo_barras'])), 'nombre' => $datos['nombre'],
                'marca' => $registro && mb_strtolower(trim($registro->marca)) === $marca->clave ? $registro->marca : $marca->nombre,
                'modelo' => $registro && mb_strtolower(trim($registro->modelo)) === $modelo->clave ? $registro->modelo : $modelo->nombre,
                'numero_serie' => $datos['numero_serie'], 'categoria_id' => $categoria->id, 'subcategoria_id' => $subcategoria?->id,
                'ubicacion_id' => $ubicacion->id, 'criticidad' => $datos['criticidad'] ?: ($registro?->criticidad ?? $categoria->criticidad_sugerida ?? 'media'),
                'fecha_adquisicion' => $datos['fecha_adquisicion'] ?: $registro?->fecha_adquisicion?->format('Y-m-d'),
                'reservado_clases' => $this->booleano($datos['reservado_clases'], $registro?->reservado_clases ?? false, 'reservado_clases'),
            ];
            Validator::make($entrada, ['fecha_adquisicion' => 'nullable|date_format:Y-m-d', 'criticidad' => 'required|in:alta,media,baja'])->validate();
            $service = app(EquipoService::class);
            $registro ? $service->actualizarEquipo($registro, $entrada, Auth::user()) : $service->registrarEquipo($entrada, Auth::user());

            return;
        }
        $unidad = $this->porClave(UnidadMedida::class, $datos['unidad'], 'unidad');
        if ($registro && mb_strtolower(trim($registro->unidad)) !== $unidad->clave) {
            throw ValidationException::withMessages(['unidad' => 'No se puede convertir la unidad de un insumo existente mediante CSV.']);
        }
        $retornable = $this->booleano($datos['es_retornable'], $registro?->es_retornable ?? false, 'es_retornable');
        if ($registro && $retornable !== $registro->es_retornable && $registro->detallesSolicitud()->whereColumn('cantidad_entregada', '>', 'cantidad_devuelta')->where('estado_devolucion', '!=', 'no_aplica')->exists()) {
            throw ValidationException::withMessages(['es_retornable' => 'No se puede cambiar el tipo retornable mientras existan préstamos pendientes de devolución.']);
        }
        $entrada = ['codigo_barras' => strtoupper(trim($datos['codigo_barras'])), 'nombre' => $datos['nombre'], 'unidad' => $registro?->unidad ?? $unidad->nombre, 'es_retornable' => $retornable, 'ubicacion_id' => $ubicacion->id];
        Validator::make($entrada, ['nombre' => 'required|string|max:255', 'codigo_barras' => 'required|string|max:255'])->validate();
        $umbrales = [
            'stock_minimo' => $this->numero($datos['stock_minimo'], $registro ? (float) $registro->stock_minimo : 0, 'stock_minimo'),
            'stock_minimo_clases' => $this->numero($datos['stock_minimo_clases'], $registro ? (float) $registro->stock_minimo_clases : 0, 'stock_minimo_clases'),
        ];
        $stock = $this->numero($datos['stock_actual'], null, 'stock_actual');
        $service = app(InventarioService::class);
        if ($registro) {
            unset($entrada['codigo_barras']);
            $registro = $service->actualizarInsumo($registro, $entrada);
            $service->registrarAjusteConUmbrales($registro, $stock, Auth::user(), 'Importación CSV de inventario', $umbrales);
        } else {
            $registro = $service->registrarInsumo([...$entrada, ...$umbrales, 'stock_actual' => 0]);
            if ($stock !== null) {
                app(CatalogoService::class)->validarCantidad($registro->unidad, $stock, 'stock_actual');
                if ($stock > 0) {
                    $service->registrarIngreso($registro, $stock, Auth::user());
                }
            }
        }
    }

    private function porClave(string $clase, string $nombre, string $campo): Model
    {
        $registro = $clase::where('clave', mb_strtolower(trim($nombre)))->first();
        if (! $registro) {
            throw ValidationException::withMessages([$campo => "No existe la referencia '".Str::limit($nombre, 160)."'. Importe primero su catálogo."]);
        }

        return $registro;
    }

    private function booleano(string $valor, bool $defecto, string $campo): bool
    {
        return match (mb_strtolower(trim($valor))) {
            '' => $defecto, '1', 'si', 'sí', 'true', 'activo', 'activa' => true,
            '0', 'no', 'false', 'inactivo', 'inactiva' => false,
            default => throw ValidationException::withMessages([$campo => "{$campo}: use 1/0 o sí/no."]),
        };
    }

    private function numero(string $valor, ?float $defecto, string $campo): ?float
    {
        if ($valor === '') {
            return $defecto;
        }
        if (! preg_match('/^\d+(?:[.,]\d{1,2})?$/', $valor)) {
            throw ValidationException::withMessages([$campo => "{$campo}: use un número no negativo, sin separadores de miles y con hasta dos decimales."]);
        }

        return (float) str_replace(',', '.', $valor);
    }

    private function errores(\Throwable $e): array
    {
        return match (true) {
            $e instanceof ValidationException => array_merge(...array_values($e->errors())),
            $e instanceof AuthorizationException => ['Su rol no tiene permiso para actualizar este registro. Puede elegir Saltar para conservarlo.'],
            $e instanceof QueryException => ['No se pudo guardar el registro por una referencia o clave duplicada. Revise los datos.'],
            default => [$e->getMessage()],
        };
    }
}
