<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Storage;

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

    private const RUTAS_PRIVADAS = [
        'incidencias/',
        'documentos/compras/',
        'bajas/documentos/',
        'mantenimientos/informes/',
        'cotizaciones/',
        'equipos/fotografias/',
        'insumos/fotografias/',
    ];

    public function esPrivado(): bool
    {
        foreach (self::RUTAS_PRIVADAS as $prefijo) {
            if (str_starts_with((string) $this->ruta, $prefijo)) {
                return true;
            }
        }

        return false;
    }

    public function esFotografiaEquipo(): bool
    {
        return str_starts_with((string) $this->ruta, 'equipos/fotografias/');
    }

    public function disco(): string
    {
        return $this->esPrivado() ? 'local' : 'public';
    }

    public function nombreDescarga(): string
    {
        $nombre = str_replace(['\\', '/'], '', (string) ($this->nombre_original ?? 'documento'));
        $nombre = trim((string) preg_replace('/[^\p{L}\p{N}._ -]+/u', '_', $nombre));
        $nombre = ltrim($nombre, '. ');

        return $nombre !== '' ? $nombre : 'documento';
    }

    public function verificarIntegridad(): bool
    {
        $hash = (string) $this->hash_sha256;
        if (! $this->esPrivado() || $this->esFotografiaEquipo() || $hash === '' || ! preg_match('/^[a-f0-9]{64}$/i', $hash)) {
            return true;
        }

        $disco = Storage::disk($this->disco());
        if (! $disco->exists($this->ruta)) {
            return false;
        }

        return hash_equals(strtolower($hash), hash('sha256', (string) $disco->get($this->ruta)));
    }

    public function url(): string
    {
        if (! $this->esPrivado()) {
            return asset('storage/'.$this->ruta);
        }

        if ($this->documentable_type === Compra::class && str_starts_with((string) $this->ruta, 'documentos/compras/')) {
            return route('admin.compras.documento', ['compra' => $this->documentable_id, 'documento' => $this->id]);
        }
        if ($this->documentable_type === Falla::class && str_starts_with((string) $this->ruta, 'incidencias/')) {
            return route('incidencias.pdf', $this->documentable_id);
        }

        return route('documentos.show', $this);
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
