<?php

namespace Database\Seeders;

use App\Models\BajaReemplazo;
use App\Models\Carrera;
use App\Models\Compra;
use App\Models\DetalleSolicitud;
use App\Models\Devolucion;
use App\Models\Entrega;
use App\Models\Equipo;
use App\Models\Falla;
use App\Models\Insumo;
use App\Models\Mantenimiento;
use App\Models\Presupuesto;
use App\Models\Proveedor;
use App\Models\SolicitudMaterial;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class MetricasOperativasDemoSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('MetricasOperativasDemoSeeder no puede ejecutarse en producción.');
        }

        $panolero = User::where('rol', 'encargado_panol')->first() ?? User::first();
        $admin = User::where('rol', 'administrador')->first() ?? $panolero;
        $docente = User::where('rol', 'docente')->first() ?? $admin;
        $equipos = Equipo::orderBy('id')->take(6)->get();
        $insumos = Insumo::orderBy('id')->take(2)->get();
        $proveedor = Proveedor::where('activo', true)->first() ?? Proveedor::first();
        $carrera = Carrera::first();

        if (! $panolero || ! $admin || ! $docente || $equipos->isEmpty() || $insumos->isEmpty() || ! $proveedor || ! $carrera) {
            return;
        }

        DB::transaction(function () use ($panolero, $admin, $docente, $equipos, $insumos, $proveedor, $carrera): void {
            $escenarios = [
                ['marca' => 'DEMO-MET-ENT-01', 'dias' => 28, 'hora' => '09:15:00', 'acordada' => '10:00:00', 'devolucion' => true, 'minutos' => -20, 'equipo' => 0, 'estado' => 'cerrada', 'rut' => '20.111.111-1'],
                ['marca' => 'DEMO-MET-ENT-02', 'dias' => 26, 'hora' => '10:40:00', 'acordada' => '11:30:00', 'devolucion' => true, 'minutos' => -10, 'equipo' => 1, 'estado' => 'cerrada', 'rut' => '20.222.222-2'],
                ['marca' => 'DEMO-MET-ENT-03', 'dias' => 24, 'hora' => '11:20:00', 'acordada' => '12:00:00', 'devolucion' => true, 'minutos' => 45, 'equipo' => 2, 'estado' => 'cerrada', 'rut' => '20.333.333-3'],
                ['marca' => 'DEMO-MET-ENT-04', 'dias' => 21, 'hora' => '14:10:00', 'acordada' => '15:00:00', 'devolucion' => true, 'minutos' => -15, 'equipo' => 3, 'estado' => 'cerrada', 'rut' => '20.444.444-4'],
                ['marca' => 'DEMO-MET-ENT-05', 'dias' => 18, 'hora' => '16:05:00', 'acordada' => '17:00:00', 'devolucion' => true, 'minutos' => -5, 'equipo' => 4, 'estado' => 'cerrada', 'rut' => '20.555.555-5'],
                ['marca' => 'DEMO-MET-ENT-06', 'dias' => 12, 'hora' => '09:50:00', 'acordada' => '11:00:00', 'devolucion' => false, 'minutos' => 0, 'equipo' => 5, 'estado' => 'entregada_abierta', 'rut' => '20.666.666-6'],
                ['marca' => 'DEMO-MET-ENT-07', 'dias' => 6, 'hora' => '11:45:00', 'acordada' => '13:00:00', 'devolucion' => false, 'minutos' => 0, 'equipo' => 1, 'estado' => 'entregada_abierta', 'rut' => '20.777.777-7'],
                ['marca' => 'DEMO-MET-ENT-08', 'dias' => 3, 'hora' => '15:30:00', 'acordada' => '17:00:00', 'devolucion' => false, 'minutos' => 0, 'equipo' => 2, 'estado' => 'entregada_abierta', 'rut' => '20.888.888-8'],
            ];

            foreach ($escenarios as $escenario) {
                $fechaEntrega = now()->subDays($escenario['dias'])->setTimeFromTimeString($escenario['hora']);
                $solicitud = SolicitudMaterial::updateOrCreate(
                    ['observaciones' => $escenario['marca']],
                    [
                        'solicitante_id' => $docente->id,
                        'revisada_por' => $panolero->id,
                        'fecha_solicitud' => $fechaEntrega->copy()->subDay(),
                        'fecha_requerida' => $fechaEntrega->toDateString(),
                        'estado' => $escenario['estado'],
                    ]
                );

                $entrega = Entrega::updateOrCreate(
                    ['solicitud_id' => $solicitud->id],
                    [
                        'entregado_por' => $panolero->id,
                        'receptor_nombre' => 'Estudiante Demo '.$escenario['marca'],
                        'receptor_tipo' => 'estudiante',
                        'receptor_credencial_rut' => $escenario['rut'],
                        'credencial_verificada' => true,
                        'hora_entrega' => $escenario['hora'],
                        'hora_devolucion_acordada' => $escenario['acordada'],
                        'fecha_entrega' => $fechaEntrega,
                    ]
                );

                $equipo = $equipos[$escenario['equipo']];
                DetalleSolicitud::updateOrCreate(
                    ['solicitud_id' => $solicitud->id, 'equipo_id' => $equipo->id],
                    [
                        'cantidad_solicitada' => 1,
                        'cantidad_entregada' => 1,
                        'cantidad_devuelta' => $escenario['devolucion'] ? 1 : 0,
                        'estado_devolucion' => $escenario['devolucion'] ? 'completa' : 'pendiente',
                    ]
                );

                if ($escenario['devolucion']) {
                    $fechaDevolucion = $fechaEntrega->copy()->setTimeFromTimeString($escenario['acordada'])->addMinutes($escenario['minutos']);
                    Devolucion::updateOrCreate(
                        ['entrega_id' => $entrega->id],
                        [
                            'recibido_por' => $panolero->id,
                            'fecha_devolucion' => $fechaDevolucion,
                            'conforme' => $escenario['minutos'] <= 0,
                            'observaciones' => $escenario['marca'],
                        ]
                    );
                }
            }

            $consumos = [
                ['marca' => 'DEMO-MET-INS-01', 'insumo' => 0, 'cantidad' => 48],
                ['marca' => 'DEMO-MET-INS-02', 'insumo' => 1, 'cantidad' => 12],
                ['marca' => 'DEMO-MET-INS-03', 'insumo' => 0, 'cantidad' => 36],
                ['marca' => 'DEMO-MET-INS-04', 'insumo' => 1, 'cantidad' => 8],
            ];

            foreach ($consumos as $consumo) {
                $solicitud = SolicitudMaterial::updateOrCreate(
                    ['observaciones' => $consumo['marca']],
                    [
                        'solicitante_id' => $docente->id,
                        'revisada_por' => $panolero->id,
                        'fecha_solicitud' => now()->subDays(20),
                        'fecha_requerida' => now()->subDays(19)->toDateString(),
                        'estado' => 'cerrada',
                    ]
                );

                $insumo = $insumos[$consumo['insumo']];
                DetalleSolicitud::updateOrCreate(
                    ['solicitud_id' => $solicitud->id, 'insumo_id' => $insumo->id],
                    [
                        'cantidad_solicitada' => $consumo['cantidad'],
                        'cantidad_entregada' => $consumo['cantidad'],
                        'cantidad_devuelta' => 0,
                        'estado_devolucion' => 'no_aplica',
                    ]
                );
            }

            $fallas = [
                ['marca' => 'DEMO-MET-FAL-01', 'equipo' => 0, 'dias' => 27, 'estado' => 'resuelta'],
                ['marca' => 'DEMO-MET-FAL-02', 'equipo' => 0, 'dias' => 19, 'estado' => 'en_reparacion'],
                ['marca' => 'DEMO-MET-FAL-03', 'equipo' => 0, 'dias' => 11, 'estado' => 'reportada'],
                ['marca' => 'DEMO-MET-FAL-04', 'equipo' => 1, 'dias' => 23, 'estado' => 'resuelta'],
                ['marca' => 'DEMO-MET-FAL-05', 'equipo' => 1, 'dias' => 8, 'estado' => 'derivada_a_baja'],
                ['marca' => 'DEMO-MET-FAL-06', 'equipo' => 2, 'dias' => 16, 'estado' => 'en_revision'],
            ];

            foreach ($fallas as $falla) {
                Falla::updateOrCreate(
                    ['descripcion' => $falla['marca']],
                    [
                        'equipo_id' => $equipos[$falla['equipo']]->id,
                        'reportada_por' => $panolero->id,
                        'atendida_por' => $admin->id,
                        'fecha_reporte' => now()->subDays($falla['dias']),
                        'estado' => $falla['estado'],
                    ]
                );
            }

            $mantenimientos = [
                ['marca' => 'DEMO-MET-MAN-01', 'equipo' => 0, 'tipo' => 'preventivo', 'subtipo' => 'REV-A', 'estado' => 'realizado', 'dias' => 25],
                ['marca' => 'DEMO-MET-MAN-02', 'equipo' => 1, 'tipo' => 'preventivo', 'subtipo' => 'REV-B', 'estado' => 'realizado', 'dias' => 22],
                ['marca' => 'DEMO-MET-MAN-03', 'equipo' => 2, 'tipo' => 'preventivo', 'subtipo' => 'REV-C', 'estado' => 'programado', 'dias' => 9],
                ['marca' => 'DEMO-MET-MAN-04', 'equipo' => 3, 'tipo' => 'correctivo', 'subtipo' => 'MC-PLAN', 'estado' => 'realizado', 'dias' => 17],
                ['marca' => 'DEMO-MET-MAN-05', 'equipo' => 4, 'tipo' => 'correctivo', 'subtipo' => 'MC-URG', 'estado' => 'vencido', 'dias' => 6],
                ['marca' => 'DEMO-MET-MAN-06', 'equipo' => 5, 'tipo' => 'correctivo', 'subtipo' => 'MC-PLAN', 'estado' => 'en_proceso', 'dias' => 4],
            ];

            foreach ($mantenimientos as $mantenimiento) {
                Mantenimiento::updateOrCreate(
                    ['observaciones' => $mantenimiento['marca']],
                    [
                        'equipo_id' => $equipos[$mantenimiento['equipo']]->id,
                        'proveedor_id' => $proveedor->id,
                        'tipo' => $mantenimiento['tipo'],
                        'subtipo' => $mantenimiento['subtipo'],
                        'frecuencia' => $mantenimiento['tipo'] === 'preventivo' ? 'semestral' : 'no_aplica',
                        'fecha_programada' => now()->subDays($mantenimiento['dias'])->toDateString(),
                        'fecha_realizada' => $mantenimiento['estado'] === 'realizado' ? now()->subDays($mantenimiento['dias'] - 1)->toDateString() : null,
                        'estado' => $mantenimiento['estado'],
                    ]
                );
            }

            $bajas = [
                ['marca' => 'DEMO-MET-BAJ-01', 'equipo' => 0, 'estado' => 'propuesta', 'dias' => 14],
                ['marca' => 'DEMO-MET-BAJ-02', 'equipo' => 1, 'estado' => 'propuesta', 'dias' => 10],
                ['marca' => 'DEMO-MET-BAJ-03', 'equipo' => 2, 'estado' => 'aprobada', 'dias' => 7],
            ];

            foreach ($bajas as $baja) {
                BajaReemplazo::updateOrCreate(
                    ['motivo' => $baja['marca']],
                    [
                        'equipo_id' => $equipos[$baja['equipo']]->id,
                        'tipo' => 'baja',
                        'estado' => $baja['estado'],
                        'propuesta_por' => $panolero->id,
                        'aprobada_por' => $baja['estado'] === 'aprobada' ? $admin->id : null,
                        'fecha' => now()->subDays($baja['dias'])->toDateString(),
                    ]
                );
            }

            $compras = [
                ['numero' => 'OC-DEMO-MET-001', 'dias' => 27, 'total' => 1250000, 'estado' => 'ingresada_inventario'],
                ['numero' => 'OC-DEMO-MET-002', 'dias' => 18, 'total' => 890000, 'estado' => 'pendiente_recepcion'],
                ['numero' => 'OC-DEMO-MET-003', 'dias' => 9, 'total' => 1460000, 'estado' => 'registrada'],
            ];

            foreach ($compras as $compra) {
                $montoNeto = round($compra['total'] / 1.19, 2);
                Compra::updateOrCreate(
                    ['proveedor_id' => $proveedor->id, 'numero_documento' => $compra['numero']],
                    [
                        'carrera_id' => $carrera->id,
                        'fecha' => now()->subDays($compra['dias'])->toDateString(),
                        'monto_total' => $compra['total'],
                        'monto_neto' => $montoNeto,
                        'monto_iva' => round($compra['total'] - $montoNeto, 2),
                        'descuento' => 0,
                        'estado' => $compra['estado'],
                    ]
                );
            }

            foreach (Carrera::orderBy('id')->take(2)->get()->values() as $index => $carreraPresupuesto) {
                $montos = [3200000, 1800000];
                $presupuesto = Presupuesto::firstOrCreate(
                    ['carrera_id' => $carreraPresupuesto->id, 'anio' => (int) now()->year],
                    ['monto_asignado' => $montos[$index], 'saldo_actual' => $montos[$index]]
                );

                if ((float) $presupuesto->saldo_actual >= (float) $presupuesto->monto_asignado) {
                    $presupuesto->update([
                        'saldo_actual' => max(0, (float) $presupuesto->monto_asignado - $montos[$index]),
                    ]);
                }
            }
        });
    }
}
