<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class SolicitudMaterial extends Model
{
    use HasFactory;

    protected $table = 'solicitudes_material';

    protected $fillable = [
        'solicitante_id',
        'revisada_por',
        'asignatura_id',
        'ubicacion_destino_id',
        'tipo_destino',
        'edificio_destino',
        'espacio_destino',
        'fecha_solicitud',
        'fecha_requerida',
        'hora_requerida',
        'hora_termino',
        'estado',
        'observaciones',
        'motivo_cancelacion',
        'no_presentacion_por',
        'no_presentacion_en',
        'observaciones_no_presentacion',
    ];

    protected function casts(): array
    {
        return [
            'fecha_solicitud' => 'datetime',
            'fecha_requerida' => 'date',
            'no_presentacion_en' => 'datetime',
        ];
    }

    public function solicitante(): BelongsTo
    {
        return $this->belongsTo(User::class, 'solicitante_id');
    }

    public function revisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revisada_por');
    }

    public function registradorNoPresentacion(): BelongsTo
    {
        return $this->belongsTo(User::class, 'no_presentacion_por');
    }

    public function fechaHoraTermino(): ?Carbon
    {
        if (! $this->fecha_requerida || ! $this->hora_termino) {
            return null;
        }

        return $this->fecha_requerida->copy()->setTimeFromTimeString($this->hora_termino);
    }

    public function asignatura(): BelongsTo
    {
        return $this->belongsTo(Asignatura::class, 'asignatura_id');
    }

    public function ubicacionDestino(): BelongsTo
    {
        return $this->belongsTo(Ubicacion::class, 'ubicacion_destino_id');
    }

    public function detalles(): HasMany
    {
        return $this->hasMany(DetalleSolicitud::class, 'solicitud_id');
    }

    public function entregas(): HasMany
    {
        return $this->hasMany(Entrega::class, 'solicitud_id');
    }

    public function movimientosInventario(): HasMany
    {
        return $this->hasMany(MovimientoInventario::class, 'solicitud_id');
    }
}
