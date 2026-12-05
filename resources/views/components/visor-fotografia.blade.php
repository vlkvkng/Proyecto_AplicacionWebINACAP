<div
    x-data="{
        abierto: false,
        url: '',
        nombre: '',
        subtitulo: '',
        codigo: '',
        serie: '',
        errorCarga: false,
        abrir(detalle) {
            if (!detalle || !detalle.url) return;
            this.url = detalle.url;
            this.nombre = detalle.nombre || 'Fotografía de referencia';
            this.subtitulo = detalle.subtitulo || '';
            this.codigo = detalle.codigo || '';
            this.serie = detalle.serie || '';
            this.errorCarga = false;
            this.abierto = true;
        },
        cerrar() {
            this.abierto = false;
        }
    }"
    x-on:abrir-visor-foto.window="abrir($event.detail)"
    x-on:keydown.escape.window="if (abierto) cerrar()"
    x-on:click.self="cerrar()"
    x-show="abierto"
    x-trap.inert.noscroll="abierto"
    style="display: none;"
    class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/75 p-4"
    role="dialog"
    aria-modal="true"
    aria-labelledby="titulo-visor-fotografia"
>
    <div class="bg-white rounded-xl shadow-2xl max-w-3xl w-full overflow-hidden border border-gray-200">
        <div class="flex items-start justify-between gap-4 px-5 py-4 border-b border-gray-200">
            <div class="min-w-0">
                <p class="text-[11px] font-semibold uppercase tracking-wider text-gray-500">Fotografía de Referencia</p>
                <h3 id="titulo-visor-fotografia" class="text-lg font-bold text-gray-900 truncate" x-text="nombre"></h3>
                <p x-show="subtitulo" class="text-xs text-gray-600 mt-0.5" x-text="subtitulo"></p>
            </div>
            <button
                type="button"
                x-on:click="cerrar()"
                aria-label="Cerrar visor de fotografía"
                class="shrink-0 text-gray-400 hover:text-gray-700 rounded-lg p-1.5 hover:bg-gray-100 transition focus:outline-none focus:ring-2 focus:ring-red-500"
            >
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                </svg>
            </button>
        </div>

        <div class="bg-slate-50 p-4 sm:p-6 flex items-center justify-center min-h-[240px]">
            <img
                x-show="!errorCarga && url !== ''"
                x-bind:src="url"
                x-bind:alt="nombre"
                x-on:error="errorCarga = true"
                class="max-h-[70vh] w-auto max-w-full mx-auto rounded-lg object-contain shadow-sm bg-white"
            >
            <div x-show="errorCarga" style="display: none;" class="text-center py-8 px-4 text-sm text-gray-500 space-y-2">
                <svg class="w-10 h-10 mx-auto text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
                </svg>
                <p class="font-medium text-gray-700">Fotografía no disponible</p>
                <p class="text-xs text-gray-500">El archivo de imagen no se encontró o no pudo cargarse.</p>
            </div>
        </div>

        <div class="px-5 py-3 bg-white border-t border-gray-200 flex flex-wrap items-center justify-between gap-3 text-xs">
            <div class="flex flex-wrap items-center gap-2 text-gray-600">
                <span x-show="codigo" class="inline-flex items-center px-2.5 py-1 rounded-md bg-slate-100 text-slate-800 font-mono font-semibold">
                    Código: <span class="ml-1" x-text="codigo"></span>
                </span>
                <span x-show="serie" class="inline-flex items-center px-2.5 py-1 rounded-md bg-slate-100 text-slate-700 font-mono">
                    S/N: <span class="ml-1" x-text="serie"></span>
                </span>
            </div>
            <button
                type="button"
                x-on:click="cerrar()"
                class="px-4 py-1.5 bg-gray-100 hover:bg-gray-200 text-gray-800 font-medium rounded-md transition"
            >
                Cerrar
            </button>
        </div>
    </div>
</div>
