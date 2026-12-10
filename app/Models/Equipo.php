<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Equipo extends Model
{
    use HasFactory;

    public const FOTOGRAFIA_DEFECTO = 'equipos/default.png';

    public const DISCO_FOTOGRAFIAS = 'local';

    public const CARPETA_FOTOGRAFIAS = 'equipos/fotografias';

    protected $table = 'equipos';

    protected $fillable = [
        'codigo_barras',
        'nombre',
        'marca',
        'modelo',
        'numero_serie',
        'estado',
        'criticidad',
        'requiere_calibracion',
        'reservado_clases',
        'ubicacion_id',
        'categoria_id',
        'subcategoria_id',
        'etiqueta_impresa',
        'etiqueta_impresa_en',
        'compra_id',
        'compra_detalle_id',
        'recepcion_compra_id',
        'fotografia',
        'fecha_adquisicion',
    ];

    protected function casts(): array
    {
        return [
            'fecha_adquisicion' => 'date',
            'reservado_clases' => 'boolean',
            'requiere_calibracion' => 'boolean',
            'etiqueta_impresa' => 'boolean',
            'etiqueta_impresa_en' => 'datetime',
        ];
    }

    public function ubicacion(): BelongsTo
    {
        return $this->belongsTo(Ubicacion::class, 'ubicacion_id');
    }

    public function categoria(): BelongsTo
    {
        return $this->belongsTo(Categoria::class, 'categoria_id');
    }

    public function subcategoria(): BelongsTo
    {
        return $this->belongsTo(Subcategoria::class, 'subcategoria_id');
    }

    public function compra(): BelongsTo
    {
        return $this->belongsTo(Compra::class, 'compra_id');
    }

    public function mantenimientos(): HasMany
    {
        return $this->hasMany(Mantenimiento::class, 'equipo_id');
    }

    public function fallas(): HasMany
    {
        return $this->hasMany(Falla::class, 'equipo_id');
    }

    public function bajasReemplazos(): HasMany
    {
        return $this->hasMany(BajaReemplazo::class, 'equipo_id');
    }

    public function detallesSolicitud(): HasMany
    {
        return $this->hasMany(DetalleSolicitud::class, 'equipo_id');
    }

    public function tieneFotografia(): bool
    {
        $ruta = trim((string) $this->fotografia);

        return $ruta !== '' && $ruta !== self::FOTOGRAFIA_DEFECTO;
    }

    public function urlFotografia(): ?string
    {
        if (! $this->tieneFotografia() || ! $this->id) {
            return null;
        }

        return route('equipos.fotografia', [
            'equipo' => $this->id,
            'v' => substr(sha1((string) $this->fotografia), 0, 12),
        ]);
    }

    public function documentos(): MorphMany
    {
        return $this->morphMany(Documento::class, 'documentable');
    }
}
