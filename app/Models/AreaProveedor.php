<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class AreaProveedor extends Model
{
    protected $table = 'areas_proveedor';

    protected $fillable = ['nombre', 'clave', 'activo'];

    protected $attributes = ['activo' => true];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    public function proveedores(): BelongsToMany
    {
        return $this->belongsToMany(Proveedor::class, 'area_proveedor', 'area_id', 'proveedor_id')->withTimestamps();
    }
}
