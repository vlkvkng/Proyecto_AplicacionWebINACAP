<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class Documento extends Model
{
    use HasFactory;

    protected $table = 'documentos';

    protected $fillable = [
        'tipo',
        'ruta',
        'nombre_original',
        'hash_sha256',
        'documentable_type',
        'documentable_id',
        'subido_por',
        'creado_en',
    ];

    protected function casts(): array
    {
        return [
            'creado_en' => 'datetime',
        ];
    }

    // Incidencias y respaldos de compras requieren acceso autorizado.
    public function disco(): string
    {
        return str_starts_with($this->ruta, 'incidencias/') || str_starts_with($this->ruta, 'documentos/compras/') ? 'local' : 'public';
    }

    public function url(): string
    {
        if ($this->documentable_type === Compra::class && str_starts_with($this->ruta, 'documentos/compras/')) {
            return route('admin.compras.documento', ['compra' => $this->documentable_id, 'documento' => $this->id]);
        }
        if ($this->documentable_type === Falla::class && str_starts_with($this->ruta, 'incidencias/')) {
            return route('incidencias.pdf', $this->documentable_id);
        }

        return asset('storage/'.$this->ruta);
    }

    public function documentable(): MorphTo
    {
        return $this->morphTo();
    }

    public function subidor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'subido_por');
    }
}
