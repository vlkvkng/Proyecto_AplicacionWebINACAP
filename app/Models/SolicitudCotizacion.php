<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SolicitudCotizacion extends Model
{
    use HasFactory;

    public const TIPOS = [
        'insumos' => 'Insumos',
        'equipos' => 'Equipos',
        'mantenimiento' => 'Mantenimiento',
    ];

    protected $table = 'solicitudes_cotizacion';

    protected $fillable = [
        'carrera_id',
        'creada_por',
        'tipo',
        'descripcion',
        'estado',
        'fecha_creacion',
    ];

    protected $attributes = [
        'tipo' => 'insumos',
    ];

    protected function casts(): array
    {
        return [
            'fecha_creacion' => 'datetime',
        ];
    }

    public function esMantenimiento(): bool
    {
        return $this->tipo === 'mantenimiento';
    }

    public function esEquipos(): bool
    {
        return $this->tipo === 'equipos';
    }

    /**
     * Rubros de proveedor habilitados para responder esta solicitud.
     *
     * @return string[]
     */
    public function rubrosProveedorPermitidos(): array
    {
        return match ($this->tipo) {
            'mantenimiento' => ['mantenimiento', 'ambos'],
            'equipos' => ['equipos', 'ambos'],
            default => ['insumos', 'ambos'],
        };
    }

    public function carrera(): BelongsTo
    {
        return $this->belongsTo(Carrera::class, 'carrera_id');
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creada_por');
    }

    public function envios(): HasMany
    {
        return $this->hasMany(EnvioCotizacion::class, 'solicitud_cotizacion_id');
    }

    public function cotizaciones(): HasMany
    {
        return $this->hasMany(Cotizacion::class, 'solicitud_cotizacion_id');
    }

    public function mantenimientos(): BelongsToMany
    {
        return $this->belongsToMany(
            Mantenimiento::class,
            'mantenimiento_solicitud_cotizacion',
            'solicitud_cotizacion_id',
            'mantenimiento_id'
        )->withTimestamps();
    }
}
