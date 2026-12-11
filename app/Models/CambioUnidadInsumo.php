<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CambioUnidadInsumo extends Model
{
    protected $table = 'cambios_unidad_insumo';

    protected $fillable = [
        'insumo_id', 'usuario_id', 'unidad_anterior', 'unidad_nueva',
        'stock_anterior', 'stock_nuevo', 'minimo_anterior', 'minimo_nuevo',
        'reserva_anterior', 'reserva_nueva', 'justificacion', 'fecha',
    ];

    protected function casts(): array
    {
        return [
            'stock_anterior' => 'decimal:2', 'stock_nuevo' => 'decimal:2',
            'minimo_anterior' => 'decimal:2', 'minimo_nuevo' => 'decimal:2',
            'reserva_anterior' => 'decimal:2', 'reserva_nueva' => 'decimal:2',
            'fecha' => 'datetime',
        ];
    }

    public function insumo(): BelongsTo
    {
        return $this->belongsTo(Insumo::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }
}
