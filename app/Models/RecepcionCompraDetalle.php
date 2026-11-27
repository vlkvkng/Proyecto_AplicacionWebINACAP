<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecepcionCompraDetalle extends Model
{
    protected $table = 'recepcion_compra_detalles';

    protected $fillable = ['recepcion_compra_id', 'compra_detalle_id', 'cantidad'];

    protected function casts(): array
    {
        return ['cantidad' => 'decimal:2'];
    }

    public function recepcion(): BelongsTo
    {
        return $this->belongsTo(RecepcionCompra::class, 'recepcion_compra_id');
    }

    public function detalleCompra(): BelongsTo
    {
        return $this->belongsTo(CompraDetalle::class, 'compra_detalle_id');
    }
}
