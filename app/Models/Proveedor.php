<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Proveedor extends Model
{
    use HasFactory;

    public const TIPOS = [
        'insumos' => 'Insumos y Materiales',
        'equipos' => 'Equipos y Hardware',
        'mantenimiento' => 'Mantenimiento y Reparación',
        'ambos' => 'Todos los rubros',
    ];

    protected $table = 'proveedores';

    protected $fillable = [
        'razon_social',
        'rut',
        'correo',
        'telefono',
        'tipo',
        'activo',
    ];

    protected function casts(): array
    {
        return [
            'activo' => 'boolean',
        ];
    }

    public function cotizaciones(): HasMany
    {
        return $this->hasMany(Cotizacion::class, 'proveedor_id');
    }

    public function enviosCotizacion(): HasMany
    {
        return $this->hasMany(EnvioCotizacion::class, 'proveedor_id');
    }

    public function compras(): HasMany
    {
        return $this->hasMany(Compra::class, 'proveedor_id');
    }

    public function mantenimientos(): HasMany
    {
        return $this->hasMany(Mantenimiento::class, 'proveedor_id');
    }

    public function carreras(): BelongsToMany
    {
        return $this->belongsToMany(Carrera::class, 'carrera_proveedor', 'proveedor_id', 'carrera_id')
            ->withTimestamps();
    }

    public function scopeParaCarrera($query, ?int $carreraId)
    {
        if (! $carreraId) {
            return $query->where('activo', true);
        }

        return $query->where('activo', true)
            ->where(function ($q) use ($carreraId) {
                $q->whereHas('carreras', fn ($qc) => $qc->where('carreras.id', $carreraId))
                    ->orDoesntHave('carreras');
            });
    }

    public function areas(): BelongsToMany
    {
        return $this->belongsToMany(AreaProveedor::class, 'area_proveedor', 'proveedor_id', 'area_id')->withTimestamps();
    }

    public function scopeParaMantenimiento($query)
    {
        return $query->where('activo', true)->whereIn('tipo', ['mantenimiento', 'ambos']);
    }

    public function scopeParaInsumos($query)
    {
        return $query->where('activo', true)->whereIn('tipo', ['insumos', 'ambos']);
    }

    public function scopeParaEquipos($query)
    {
        return $query->where('activo', true)->whereIn('tipo', ['equipos', 'ambos']);
    }
}
