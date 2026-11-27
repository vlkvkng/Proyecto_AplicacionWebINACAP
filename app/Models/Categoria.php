<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Categoria extends Model
{
    use HasFactory;

    protected $table = 'categorias';

    protected $fillable = [
        'nombre',
        'slug',
        'descripcion',
        'icono',
        'orden',
        'criticidad_sugerida',
        'activo',
    ];

    protected function casts(): array
    {
        return [
            'activo' => 'boolean',
            'orden' => 'integer',
        ];
    }

    public function subcategorias(): HasMany
    {
        return $this->hasMany(Subcategoria::class, 'categoria_id')->orderBy('orden');
    }

    public function equipos(): HasMany
    {
        return $this->hasMany(Equipo::class, 'categoria_id');
    }

    public function modelos(): HasMany
    {
        return $this->hasMany(ModeloEquipo::class, 'categoria_id');
    }
}
