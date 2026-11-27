<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ModeloEquipo extends Model
{
    protected $table = 'modelos_equipo';

    protected $fillable = ['marca_id', 'categoria_id', 'subcategoria_id', 'nombre', 'clave', 'activo', 'reserva_clases'];

    protected $attributes = ['activo' => true, 'reserva_clases' => 0];

    protected function casts(): array
    {
        return ['activo' => 'boolean', 'reserva_clases' => 'integer'];
    }

    public function marca(): BelongsTo
    {
        return $this->belongsTo(Marca::class);
    }

    public function categoria(): BelongsTo
    {
        return $this->belongsTo(Categoria::class);
    }

    public function subcategoria(): BelongsTo
    {
        return $this->belongsTo(Subcategoria::class);
    }
}
