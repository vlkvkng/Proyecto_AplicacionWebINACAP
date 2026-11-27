<?php

use App\Services\EsquemaCsv;
use App\Services\ImportacionCsvService;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

new #[Layout('layouts.app')] class extends Component {
    use WithFileUploads;

    #[Locked]
    public string $modulo;
    #[Locked]
    public ?string $token = null;
    public $archivo = null;
    public string $duplicados = 'rechazar';
    public array $vista = [];
    public ?array $resultado = null;
    public string $buscar = '';
    public string $desde = '';
    public string $hasta = '';
    public string $periodo = '30_dias';

    public function mount(string $modulo): void
    {
        EsquemaCsv::comprobar($modulo);
        Gate::authorize('datos.exportar', $modulo);
        $this->modulo = $modulo;
    }

    public function modulos(): array
    {
        return array_filter(EsquemaCsv::MODULOS, fn ($modulo) => Gate::allows('datos.exportar', $modulo), ARRAY_FILTER_USE_KEY);
    }

    public function updatedArchivo(): void
    {
        $this->limpiarVista();
    }

    public function updatedDuplicados(): void
    {
        $this->limpiarVista();
    }

    protected function limpiarVista(): void
    {
        app(ImportacionCsvService::class)->descartar($this->token);
        $this->token = null;
        $this->vista = [];
        $this->resultado = null;
        $this->resetValidation();
    }

    protected function validarArchivo(): void
    {
        Gate::authorize('datos.importar', $this->modulo);
        $this->validate(['archivo' => 'required|file|extensions:csv|max:5120', 'duplicados' => 'required|in:rechazar,actualizar,saltar']);
    }

    public function previsualizar(ImportacionCsvService $service): void
    {
        $this->limpiarVista();
        $this->validarArchivo();
        $vista = $service->previsualizar($this->modulo, $this->archivo->getRealPath(), $this->duplicados);
        $this->token = $vista['token'];
        unset($vista['token']);
        $this->vista = $vista;
    }

    public function confirmar(ImportacionCsvService $service): void
    {
        $this->validarArchivo();
        try {
            $resultado = $service->confirmar($this->modulo, $this->archivo->getRealPath(), $this->duplicados, $this->token);
        } finally {
            $service->descartar($this->token);
            $this->token = null;
            $this->vista = [];
        }
        $this->resultado = $resultado;
        $this->archivo = null;
    }
}; ?>

<div class="max-w-7xl mx-auto py-6 px-4 sm:px-6 lg:px-8 space-y-5">
    <div class="bg-white p-6 rounded-xl border border-slate-200 space-y-3">
        <h1 class="text-2xl font-bold text-slate-900">Importar y exportar — {{ EsquemaCsv::MODULOS[$modulo] }}</h1>
        <p class="text-sm text-slate-600">Archivos CSV UTF-8, separados por punto y coma (;). Los datos se revisan antes de confirmar la importación.</p>
        <label class="block text-sm font-medium sm:max-w-md">Módulo
            <select x-on:change="Livewire.navigate($event.target.value)" class="block mt-1 w-full rounded-md border-slate-300 text-sm">
                @foreach($this->modulos() as $clave => $nombre)<option value="{{ route('datos.index', ['modulo' => $clave]) }}" @selected($modulo === $clave)>{{ $nombre }}</option>@endforeach
            </select>
        </label>
    </div>

    <div class="bg-white p-5 rounded-xl border border-slate-200 space-y-4">
        <h2 class="text-lg font-bold">Exportar</h2>
        <div class="flex flex-wrap items-end gap-3">
            @if($modulo === 'metricas')
                <label class="text-sm">Período<select wire:model.live="periodo" class="block mt-1 rounded-md border-slate-300 text-sm">@foreach(['30_dias' => 'Últimos 30 días', 'semestre' => 'Último semestre', 'anio' => 'Último año', 'historico' => 'Histórico completo'] as $clave => $nombre)<option value="{{ $clave }}">{{ $nombre }}</option>@endforeach</select></label>
            @else
                <label class="text-sm">Buscar<input wire:model.live.debounce.300ms="buscar" type="search" class="block mt-1 rounded-md border-slate-300 text-sm"></label>
            @endif
            @if(in_array($modulo, ['prestamos_vigentes', 'historial_prestamos'], true))
                <label class="text-sm">Desde<input wire:model.live="desde" type="date" class="block mt-1 rounded-md border-slate-300 text-sm"></label>
                <label class="text-sm">Hasta<input wire:model.live="hasta" type="date" class="block mt-1 rounded-md border-slate-300 text-sm"></label>
            @endif
            <a href="{{ route('datos.exportar', ['modulo' => $modulo, 'q' => $buscar, 'desde' => $desde, 'hasta' => $hasta, 'periodo' => $periodo]) }}" class="px-4 py-2 bg-red-700 hover:bg-red-800 text-white rounded-md text-sm font-semibold">Descargar CSV</a>
        </div>
        @foreach(['q', 'desde', 'hasta', 'periodo'] as $filtroError) @error($filtroError)<p class="text-sm text-red-700">{{ $message }}</p>@enderror @endforeach
        <p class="text-xs text-slate-500">Se exportan todos los registros coincidentes, no solo la página visible. Fechas en hora de Chile; cantidades sin separadores de miles.</p>
        @if(in_array($modulo, ['prestamos_vigentes', 'historial_prestamos'], true))
            <p class="text-sm text-slate-600">Cada fila corresponde a una entrega. «materiales_solicitud» identifica los productos de la solicitud, sin duplicar sus cantidades entre entregas parciales. Los préstamos vigentes son entregas con la solicitud aún abierta.</p>
        @endif
    </div>

    @can('datos.importar', $modulo)
        <div class="bg-white p-5 rounded-xl border border-slate-200 space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3"><h2 class="text-lg font-bold">Importar</h2><a href="{{ route('datos.plantilla', ['modulo' => $modulo]) }}" class="px-3 py-2 text-sm border border-slate-300 rounded-md hover:bg-slate-50">Descargar plantilla</a></div>
            <details class="text-sm text-slate-600 space-y-2">
                <summary class="font-semibold cursor-pointer">Columnas e instrucciones</summary>
                <p class="font-mono text-xs break-words">{{ implode('; ', EsquemaCsv::COLUMNAS[$modulo]) }}</p>
                <ul class="list-disc pl-5 space-y-1 text-xs">
                    <li>Use 1/0 o sí/no para campos booleanos. Decimales: 2,5 o 2.5, sin separadores de miles. Fechas: AAAA-MM-DD.</li>
                    <li>Importe primero carreras, marcas, modelos, unidades y áreas; luego ubicaciones; finalmente equipos, insumos y proveedores.</li>
                    <li>Ubicaciones: código de carrera y ruta completa, por ejemplo Pañol Central &gt; Estante A &gt; Cajón 1. Las ubicaciones superiores del mismo archivo se procesan primero.</li>
                    <li>Equipos: categoría y subcategoría se indican por su slug, tal como aparece en su exportación. Estado, fotografía y etiqueta impresa son columnas informativas: no se cambian mediante CSV.</li>
                    <li>Insumos: stock vacío conserva las existencias del registro existente; si indica una cantidad se registra el ajuste correspondiente. No se convierte la unidad de un insumo existente.</li>
                    <li>Proveedores: carreras y áreas múltiples se separan con |. Vacío significa sin áreas o proveedor general para carreras.</li>
                    <li>El archivo debe contener un único registro por clave. Rechazar detiene la carga ante duplicados; Actualizar respeta sus permisos; Saltar conserva los existentes.</li>
                </ul>
            </details>
            <form wire:submit="previsualizar" class="flex flex-col sm:flex-row sm:items-end gap-4">
                <div class="flex-1"><label for="csv-archivo" class="block text-sm font-medium mb-1">Archivo CSV (máximo 5 MB y 1000 registros)</label><input id="csv-archivo" wire:model="archivo" type="file" accept=".csv,text/csv" class="w-full text-sm"><span wire:loading wire:target="archivo" class="text-xs text-slate-500">Subiendo archivo…</span></div>
                <label class="block text-sm font-medium">Duplicados<select wire:model.live="duplicados" class="block mt-1 rounded-md border-slate-300 text-sm"><option value="rechazar">Rechazar</option><option value="actualizar">Actualizar</option><option value="saltar">Saltar</option></select></label>
                <button type="submit" wire:loading.attr="disabled" wire:target="archivo,previsualizar,confirmar" class="px-4 py-2 bg-slate-900 text-white rounded-md text-sm disabled:opacity-50">Previsualizar</button>
            </form>
            @error('archivo')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
            @error('duplicados')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
            @if($resultado)
                <div class="p-4 bg-green-50 text-green-800 rounded-lg text-sm" role="status">Importación terminada: {{ $resultado['crear'] }} creados, {{ $resultado['actualizar'] }} actualizados y {{ $resultado['saltar'] }} omitidos.</div>
            @endif
            @if($vista)
                <div class="flex flex-wrap gap-3 text-sm font-semibold">@foreach(['crear' => 'Crear', 'actualizar' => 'Actualizar', 'saltar' => 'Saltar', 'error' => 'Errores'] as $clave => $texto)<span>{{ $texto }}: {{ $vista['resumen'][$clave] }}</span>@endforeach</div>
                <p class="text-xs text-slate-500">Abra «Ver datos» para revisar los valores. Los textos largos se muestran abreviados; se procesa el contenido completo del archivo.</p>
                <div class="max-h-[55vh] overflow-auto overscroll-contain border border-slate-200 rounded-lg" tabindex="0" role="region" aria-label="Vista previa de importación">
                    <table class="min-w-full text-sm divide-y divide-slate-200"><thead class="sticky top-0 z-10 bg-slate-50"><tr><th class="p-3 text-left">Fila</th><th class="p-3 text-left">Clave</th><th class="p-3 text-left">Acción</th><th class="p-3 text-left">Datos del CSV</th><th class="p-3 text-left">Errores</th></tr></thead><tbody class="divide-y divide-slate-100">
                    @foreach($vista['filas'] as $fila)
                        <tr wire:key="csv-fila-{{ $fila['linea'] }}">
                            <td class="p-3">{{ $fila['linea'] }}</td><td class="p-3">{{ $fila['clave'] }}</td>
                            <td class="p-3 {{ $fila['accion'] === 'error' ? 'text-red-700' : 'text-slate-700' }}">{{ ['crear' => 'Crear', 'actualizar' => 'Actualizar', 'saltar' => 'Saltar', 'error' => 'Error'][$fila['accion']] }}</td>
                            <td class="p-3"><details><summary class="cursor-pointer text-slate-700">Ver datos</summary><dl class="mt-2 space-y-2 min-w-[16rem]">@foreach($fila['datos'] as $campo => $valor)<div><dt class="text-xs text-slate-500">{{ $campo }}{{ in_array($campo, EsquemaCsv::INFORMATIVAS[$modulo] ?? [], true) ? ' (informativo)' : '' }}</dt><dd class="break-words">{{ $valor === '' ? '—' : $valor }}</dd></div>@endforeach</dl></details></td>
                            <td class="p-3 text-red-700">{{ implode(' ', $fila['errores']) }}</td>
                        </tr>
                    @endforeach
                    </tbody></table>
                </div>
                @if($token)
                    <p class="text-xs text-slate-500">Vista previa válida durante 15 minutos. Si un registro cambia antes de confirmar, deberá volver a previsualizar.</p>
                    <button type="button" wire:click="confirmar" wire:loading.attr="disabled" wire:target="archivo,previsualizar,confirmar" class="px-4 py-2 bg-red-700 text-white rounded-md text-sm font-semibold disabled:opacity-50">Confirmar importación</button>
                @else
                    <p class="text-sm text-red-700">Corrija los errores del archivo y vuelva a previsualizar. No se guardó ningún registro.</p>
                @endif
            @endif
        </div>
    @else
        <div class="p-4 bg-slate-50 border border-slate-200 rounded-lg text-sm text-slate-600">Este módulo está disponible para exportación. {{ isset(EsquemaCsv::MODELOS[$modulo]) ? 'Su rol no tiene permiso para importarlo.' : 'Los préstamos y las métricas se generan desde la operación del sistema.' }}</div>
    @endcan
</div>
