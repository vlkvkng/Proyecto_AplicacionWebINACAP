<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CompraDetalle extends Model
{
    use HasFactory;

    protected $table = 'compra_detalles';

    protected $fillable = [
        'compra_id',
        'insumo_id',
        'unidad',
        'descripcion',
        'cantidad',
        'costo_unitario',
        'impuesto',
        'tipo_item', 'cantidad_recibida', 'modelo_equipo_id', 'ficha_equipo',
        'codigo_proveedor', 'descuento_porcentaje', 'descuento_monto',
    ];

    protected function casts(): array
    {
        return [
            'cantidad' => 'decimal:2',
            'costo_unitario' => 'decimal:2',
            'impuesto' => 'decimal:2',
            'descuento_porcentaje' => 'decimal:2',
            'descuento_monto' => 'decimal:2',
            'cantidad_recibida' => 'decimal:2',
            'ficha_equipo' => 'array',
        ];
    }

    public function compra(): BelongsTo
    {
        return $this->belongsTo(Compra::class, 'compra_id');
    }

    public function insumo(): BelongsTo
    {
        return $this->belongsTo(Insumo::class, 'insumo_id');
    }

    public function unidadMedida(): string
    {
        return $this->unidad ?? $this->insumo?->unidad ?? 'unidad';
    }

    public function modeloEquipo(): BelongsTo
    {
        return $this->belongsTo(ModeloEquipo::class);
    }

    public function equipos(): HasMany
    {
        return $this->hasMany(Equipo::class);
    }

    public function recepciones(): HasMany
    {
        return $this->hasMany(RecepcionCompraDetalle::class);
    }
}
