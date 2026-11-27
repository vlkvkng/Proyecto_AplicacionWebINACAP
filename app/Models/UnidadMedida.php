<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UnidadMedida extends Model
{
    protected $table = 'unidades_medida';

    protected $fillable = ['nombre', 'clave', 'abreviatura', 'permite_decimales', 'activo'];

    protected $attributes = ['activo' => true, 'permite_decimales' => false];

    protected function casts(): array
    {
        return ['activo' => 'boolean', 'permite_decimales' => 'boolean'];
    }

    public static function permiteDecimalesPara(?string $unidad): bool
    {
        $clave = mb_strtolower(trim((string) $unidad));

        if ($clave === '') {
            return false;
        }

        return (bool) static::query()->where('clave', $clave)->value('permite_decimales');
    }
}
