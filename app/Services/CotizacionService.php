<?php

namespace App\Services;

use App\Exceptions\SaldoInsuficienteException;
use App\Jobs\DespacharCotizacionJob;
use App\Mail\SolicitudCotizacionMailable;
use App\Models\Adjudicacion;
use App\Models\Carrera;
use App\Models\Cotizacion;
use App\Models\Documento;
use App\Models\EnvioCotizacion;
use App\Models\Mantenimiento;
use App\Models\Proveedor;
use App\Models\SolicitudCotizacion;
use App\Models\User;
use App\Support\ArchivoSeguro;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

class CotizacionService
{
    public function __construct(
        protected PresupuestoService $presupuestoService
    ) {}

    /**
     * Registra una nueva solicitud de cotización en estado borrador (CP-17).
     *
     * @param array{
     *     carrera_id: int,
     *     descripcion: string,
     *     tipo?: 'insumos'|'equipos'|'mantenimiento',
     *     mantenimientos_ids?: int[]
     * } $datos
     */
    public function crearSolicitudCotizacion(array $datos, User $usuario): SolicitudCotizacion
    {
        if (empty($datos['descripcion']) || trim($datos['descripcion']) === '') {
            throw ValidationException::withMessages([
                'descripcion' => 'El detalle y requerimientos de la cotización son obligatorios.',
            ]);
        }

        if (empty($datos['carrera_id']) || ! Carrera::where('id', $datos['carrera_id'])->exists()) {
            throw ValidationException::withMessages([
                'carrera_id' => 'La carrera asociada es obligatoria y debe existir en el sistema.',
            ]);
        }

        $tipo = (string) ($datos['tipo'] ?? 'insumos');
        if (! array_key_exists($tipo, SolicitudCotizacion::TIPOS)) {
            throw ValidationException::withMessages([
                'tipo' => 'El tipo de solicitud debe ser insumos, equipos o mantenimiento.',
            ]);
        }

        $mantenimientosIds = array_values(array_unique(array_filter(
            array_map('intval', $datos['mantenimientos_ids'] ?? [])
        )));

        if ($mantenimientosIds !== [] && $tipo !== 'mantenimiento') {
            throw ValidationException::withMessages([
                'mantenimientos_ids' => 'Solo las solicitudes de mantenimiento pueden vincular órdenes de mantenimiento.',
            ]);
        }

        if ($mantenimientosIds !== []) {
            $validos = Mantenimiento::whereIn('id', $mantenimientosIds)
                ->whereIn('estado', ['programado', 'vencido'])
                ->count();

            if ($validos !== count($mantenimientosIds)) {
                throw ValidationException::withMessages([
                    'mantenimientos_ids' => 'Los mantenimientos seleccionados deben existir y estar programados o vencidos.',
                ]);
            }
        }

        return DB::transaction(function () use ($datos, $usuario, $tipo, $mantenimientosIds) {
            $solicitud = SolicitudCotizacion::create([
                'carrera_id' => $datos['carrera_id'],
                'creada_por' => $usuario->id,
                'tipo' => $tipo,
                'descripcion' => trim($datos['descripcion']),
                'estado' => 'borrador',
                'fecha_creacion' => now(),
            ]);

            if ($mantenimientosIds !== []) {
                $solicitud->mantenimientos()->sync($mantenimientosIds);
            }

            return $solicitud->load('mantenimientos.equipo');
        });
    }

    /**
     * Encola masivamente el despacho de correos a la lista de proveedores seleccionados (CP-17, SLA-05, KPI-10).
     *
     * @param  int[]  $proveedoresIds
     * @return EnvioCotizacion[]
     */
    public function despacharSolicitudProveedores(SolicitudCotizacion $solicitud, array $proveedoresIds): array
    {
        if (in_array($solicitud->estado, ['adjudicada', 'cancelada'], true)) {
            throw ValidationException::withMessages([
                'proveedores' => 'No es posible despachar una solicitud que ya fue adjudicada o cancelada.',
            ]);
        }

        if (empty($proveedoresIds)) {
            throw ValidationException::withMessages([
                'proveedores' => 'Debe seleccionar al menos un proveedor para emitir la solicitud de cotización.',
            ]);
        }

        $proveedores = Proveedor::whereIn('id', $proveedoresIds)->where('activo', true)->get();
        if ($proveedores->isEmpty()) {
            throw ValidationException::withMessages([
                'proveedores' => 'Ninguno de los proveedores seleccionados se encuentra activo.',
            ]);
        }

        $rubrosPermitidos = $solicitud->rubrosProveedorPermitidos();
        if ($proveedores->contains(fn (Proveedor $p): bool => ! in_array($p->tipo, $rubrosPermitidos, true))) {
            throw ValidationException::withMessages([
                'proveedores' => 'Solo se pueden notificar '.$this->descripcionRubroProveedor($solicitud).'.',
            ]);
        }

        $enviosCreados = [];

        DB::transaction(function () use ($solicitud, $proveedores, &$enviosCreados) {
            if ($solicitud->estado === 'borrador') {
                $solicitud->update(['estado' => 'enviada']);
            }

            foreach ($proveedores as $proveedor) {
                /** @var EnvioCotizacion $envio */
                $envio = EnvioCotizacion::create([
                    'solicitud_cotizacion_id' => $solicitud->id,
                    'proveedor_id' => $proveedor->id,
                    'estado' => 'pendiente',
                    'intentos' => 0,
                    'enviado_en' => null,
                    'error' => null,
                ]);

                DespacharCotizacionJob::dispatch($envio->id);
                $enviosCreados[] = $envio;
            }
        });

        return $enviosCreados;
    }

    /**
     * Ejecuta el intento de envío individual del correo y registra la bitácora de entrega (SLA-05, PI-05).
     */
    public function procesarEnvioIndividual(int $envioCotizacionId): EnvioCotizacion
    {
        /** @var EnvioCotizacion $envio */
        $envio = EnvioCotizacion::with(['solicitudCotizacion.carrera', 'proveedor'])->findOrFail($envioCotizacionId);

        $envio->intentos++;

        try {
            Mail::to($envio->proveedor->correo)->send(
                new SolicitudCotizacionMailable($envio->solicitudCotizacion, $envio->proveedor)
            );

            $envio->estado = 'enviado';
            $envio->enviado_en = now();
            $envio->error = null;
            $envio->save();
        } catch (Throwable $e) {
            // Manejo controlado de fallas SMTP sin caída de la aplicación (PI-05, SLA-05)
            $envio->estado = 'fallido';
            $envio->error = substr($e->getMessage(), 0, 1000);
            $envio->save();
        }

        return $envio;
    }

    /**
     * Carga formalmente una propuesta de cotización recibida de un proveedor (CP-18).
     */
    public function registrarCotizacion(
        SolicitudCotizacion $solicitud,
        Proveedor $proveedor,
        float $montoTotal,
        string $fechaRecepcion,
        ?UploadedFile $archivo = null,
        ?User $subidoPor = null,
        ?int $plazoEntregaDias = null,
        ?int $garantiaMeses = null,
        ?string $observaciones = null
    ): Cotizacion {
        if ($archivo) {
            ArchivoSeguro::validar(
                $archivo,
                ['pdf', 'jpg', 'jpeg', 'png', 'json'],
                ArchivoSeguro::LIMITE_DOCUMENTOS_KB,
                'archivoCotizacion'
            );
        }

        if ($montoTotal <= 0) {
            throw new InvalidArgumentException('El monto total ofertado en la cotización debe ser superior a cero.');
        }

        if ($plazoEntregaDias !== null && $plazoEntregaDias < 1) {
            throw ValidationException::withMessages([
                'plazoEntregaDias' => 'El plazo estimado debe ser de al menos 1 día.',
            ]);
        }

        if ($garantiaMeses !== null && $garantiaMeses < 0) {
            throw ValidationException::withMessages([
                'garantiaMeses' => 'Los meses de garantía no pueden ser negativos.',
            ]);
        }

        $rubrosPermitidos = $solicitud->rubrosProveedorPermitidos();
        if (! $proveedor->activo || ! in_array($proveedor->tipo, $rubrosPermitidos, true)) {
            throw ValidationException::withMessages([
                'proveedorCotizacionId' => 'Solo se pueden registrar cotizaciones de proveedores activos '.$this->descripcionRubroProveedor($solicitud).'.',
            ]);
        }

        if ($solicitud->estado === 'borrador') {
            throw ValidationException::withMessages([
                'proveedorCotizacionId' => 'No es posible registrar propuestas en una solicitud en borrador sin envíos a proveedores.',
            ]);
        }

        if (in_array($solicitud->estado, ['adjudicada', 'cancelada'], true)) {
            throw ValidationException::withMessages([
                'proveedorCotizacionId' => 'No es posible registrar propuestas en una solicitud ya adjudicada o cancelada.',
            ]);
        }

        if ($solicitud->envios()->exists() && ! $solicitud->envios()->where('proveedor_id', $proveedor->id)->exists()) {
            throw ValidationException::withMessages([
                'proveedorCotizacionId' => 'El proveedor seleccionado no forma parte de los proveedores notificados en esta solicitud.',
            ]);
        }

        return DB::transaction(function () use ($solicitud, $proveedor, $montoTotal, $fechaRecepcion, $archivo, $subidoPor, $plazoEntregaDias, $garantiaMeses, $observaciones) {
            $cotizacion = Cotizacion::create([
                'solicitud_cotizacion_id' => $solicitud->id,
                'proveedor_id' => $proveedor->id,
                'monto_total' => $montoTotal,
                'fecha_recepcion' => $fechaRecepcion,
                'plazo_entrega_dias' => $plazoEntregaDias,
                'garantia_meses' => $garantiaMeses,
                'observaciones' => $observaciones !== null && trim($observaciones) !== '' ? trim($observaciones) : null,
            ]);

            // Si la solicitud estaba en estado enviada, pasa a en_evaluacion
            if ($solicitud->estado === 'enviada') {
                $solicitud->update(['estado' => 'en_evaluacion']);
            }

            if ($archivo) {
                $hash = hash_file('sha256', $archivo->getRealPath());
                $ruta = $archivo->store('cotizaciones', 'local');

                Documento::create([
                    'tipo' => 'cotizacion',
                    'ruta' => $ruta,
                    'nombre_original' => ArchivoSeguro::nombreSeguro($archivo->getClientOriginalName()),
                    'hash_sha256' => $hash,
                    'documentable_type' => Cotizacion::class,
                    'documentable_id' => $cotizacion->id,
                    'subido_por' => $subidoPor?->id ?? $solicitud->creada_por,
                    'creado_en' => now(),
                ]);
            }

            return $cotizacion->load('documentos', 'proveedor');
        });
    }

    /**
     * Adjudica formalmente una propuesta cotizada cumpliendo la regla de cuota mínima o excepción documentada (KPI-08, CP-18).
     */
    public function adjudicarCotizacion(
        Cotizacion $cotizacion,
        User $administrador,
        bool $excepcionAutorizada = false,
        ?string $justificacion = null
    ): Adjudicacion {
        // Validación 1: Una cotización o solicitud solo puede adjudicarse una vez
        if (Adjudicacion::where('cotizacion_id', $cotizacion->id)->exists()) {
            throw ValidationException::withMessages([
                'cotizacion' => 'Esta propuesta de cotización ya fue adjudicada previamente.',
            ]);
        }

        $solicitud = $cotizacion->solicitudCotizacion;
        if ($solicitud->estado === 'adjudicada') {
            throw ValidationException::withMessages([
                'cotizacion' => 'Esta solicitud de cotización ya fue adjudicada.',
            ]);
        }

        $totalPropuestas = $solicitud->cotizaciones()->count();

        // Validación 2: Regla de Negocio KPI-08 / CP-18 (Mínimo 2 a 3 cotizaciones o excepción justificada)
        if ($totalPropuestas < 2) {
            if (! $excepcionAutorizada) {
                throw ValidationException::withMessages([
                    'cotizacion' => "Se requiere un mínimo de 2 a 3 cotizaciones para adjudicar la compra. Se registran únicamente {$totalPropuestas} propuesta(s). Requiere autorización formal de excepción documentada.",
                ]);
            }

            if (empty($justificacion) || trim($justificacion) === '') {
                throw ValidationException::withMessages([
                    'justificacion' => 'La justificación es estrictamente obligatoria cuando se autoriza una adjudicación por excepción con menos de 2 cotizaciones (KPI-08).',
                ]);
            }
        }

        // Validación 3: Saldo presupuestario disponible de la carrera
        $montoOfertado = (float) $cotizacion->monto_total;
        if (! $this->presupuestoService->verificarDisponibilidad($solicitud->carrera, $montoOfertado)) {
            $saldoActual = $this->presupuestoService->consultarSaldo($solicitud->carrera);
            throw new SaldoInsuficienteException(
                "La carrera {$solicitud->carrera->nombre} no dispone de saldo presupuestario suficiente para adjudicar esta propuesta. Saldo actual: \${$saldoActual}, Monto cotizado: \${$montoOfertado}."
            );
        }

        return DB::transaction(function () use ($cotizacion, $solicitud, $administrador, $excepcionAutorizada, $justificacion) {
            /** @var SolicitudCotizacion $solicitudBloqueada */
            $solicitudBloqueada = SolicitudCotizacion::whereKey($solicitud->id)->lockForUpdate()->firstOrFail();

            if ($solicitudBloqueada->estado === 'adjudicada' || Adjudicacion::where('cotizacion_id', $cotizacion->id)->exists()) {
                throw ValidationException::withMessages([
                    'cotizacion' => 'Esta solicitud de cotización ya fue adjudicada.',
                ]);
            }

            $adjudicacion = Adjudicacion::create([
                'cotizacion_id' => $cotizacion->id,
                'adjudicada_por' => $administrador->id,
                'excepcion_autorizada' => $excepcionAutorizada,
                'justificacion' => $excepcionAutorizada ? trim($justificacion) : null,
            ]);

            $solicitudBloqueada->update(['estado' => 'adjudicada']);

            if ($solicitudBloqueada->esMantenimiento()) {
                $mantenimientosIds = $solicitudBloqueada->mantenimientos()->pluck('mantenimientos.id')->all();
                if ($mantenimientosIds !== []) {
                    Mantenimiento::whereIn('id', $mantenimientosIds)
                        ->whereIn('estado', ['programado', 'vencido'])
                        ->lockForUpdate()
                        ->get()
                        ->each(fn (Mantenimiento $mant) => $mant->update([
                            'proveedor_id' => $cotizacion->proveedor_id,
                        ]));
                }
            }

            return $adjudicacion->load('cotizacion.proveedor', 'adjudicador');
        });
    }

    protected function descripcionRubroProveedor(SolicitudCotizacion $solicitud): string
    {
        return match ($solicitud->tipo) {
            'mantenimiento' => 'de rubro Mantenimiento o habilitados para todos los rubros',
            'equipos' => 'de rubro Equipos o habilitados para todos los rubros',
            default => 'de rubro Insumos o habilitados para todos los rubros',
        };
    }

    /**
     * Lista solicitudes de cotización por carrera y/o tipo.
     */
    public function listarSolicitudes(?int $carreraId = null, ?string $tipo = null): Collection
    {
        $query = SolicitudCotizacion::with([
            'carrera',
            'creador',
            'cotizaciones.proveedor',
            'cotizaciones.documentos',
            'cotizaciones.adjudicacion.compra',
            'envios.proveedor',
            'mantenimientos.equipo',
        ])->latest('fecha_creacion');

        if ($carreraId) {
            $query->where('carrera_id', $carreraId);
        }

        if ($tipo && array_key_exists($tipo, SolicitudCotizacion::TIPOS)) {
            $query->where('tipo', $tipo);
        }

        return $query->get();
    }
}
