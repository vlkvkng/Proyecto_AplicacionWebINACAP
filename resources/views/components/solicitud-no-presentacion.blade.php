@props(['solicitud'])

@if($solicitud->estado === 'no_se_presento')
    <div class="mt-2 p-2.5 rounded-lg bg-slate-100 border border-slate-200 text-xs text-slate-700 space-y-1">
        <p class="font-semibold">No presentación registrada</p>
        <p>Registrada por: {{ $solicitud->registradorNoPresentacion?->nombre ?? 'Sin responsable registrado' }}</p>
        <p>Fecha: {{ $solicitud->no_presentacion_en?->format('d/m/Y H:i') ?? 'Sin fecha registrada' }}</p>
        @if($solicitud->observaciones_no_presentacion)
            <p class="whitespace-pre-wrap break-words">{{ $solicitud->observaciones_no_presentacion }}</p>
        @endif
    </div>
@endif
