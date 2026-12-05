<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

class Falla extends Model
{
    use HasFactory;

    public const SEVERIDADES = [
        'baja' => 'Baja',
        'media' => 'Media',
        'alta' => 'Alta',
        'critica' => 'Crítica',
    ];

    public const ESTADOS = [
        'reportada' => 'Reportada',
        'en_revision' => 'En revisión',
        'en_reparacion' => 'En reparación',
        'resuelta' => 'Resuelta',
        'derivada_a_baja' => 'Derivada a baja',
    ];

    protected $table = 'fallas';

    protected $attributes = [
        'severidad' => 'media',
    ];

    protected $fillable = [
        'equipo_id',
        'insumo_id',
        'ubicacion_id',
        'tipo_destino',
        'edificio_destino',
        'espacio_destino',
        'reportada_por',
        'atendida_por',
        'descripcion',
        'fecha_reporte',
        'estado',
        'severidad',
    ];

    protected function casts(): array
    {
        return [
            'fecha_reporte' => 'datetime',
        ];
    }

    public function folio(): string
    {
        return 'INC-'.str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }

    public function severidadNormalizada(): string
    {
        $valor = strtolower(trim((string) $this->severidad));

        return array_key_exists($valor, self::SEVERIDADES) ? $valor : 'media';
    }

    public function etiquetaSeveridad(): string
    {
        return self::SEVERIDADES[$this->severidadNormalizada()];
    }

    public function etiquetaEstado(): string
    {
        $estado = strtolower(trim((string) $this->estado));

        return self::ESTADOS[$estado] ?? ucfirst(str_replace('_', ' ', $estado));
    }

    public function ubicacionLegible(): string
    {
        return $this->espacio_destino
            ?: ($this->ubicacion?->nombre
                ?? $this->equipo?->ubicacion?->nombre
                ?? $this->insumo?->ubicacion?->nombre
                ?? 'Ubicación no especificada');
    }

    /**
     * Separa el reporte inicial de las notas agregadas por Pañol o Mantenimiento.
     *
     * @return array{
     *     inicial: string,
     *     historial: list<array{titulo: string, fecha: ?string, detalle: string}>
     * }
     */
    public function partesDescripcion(): array
    {
        $texto = trim((string) $this->descripcion);
        if ($texto === '') {
            return ['inicial' => '', 'historial' => []];
        }

        $segmentos = preg_split(
            '/\R{2,}(?=\[(?:Atención Técnica|Resolución por Mantenimiento)\s+[^\]]+\]:)/u',
            $texto
        ) ?: [$texto];

        $inicial = trim((string) array_shift($segmentos));
        $historial = [];

        foreach ($segmentos as $segmento) {
            if (preg_match('/^\[(Atención Técnica|Resolución por Mantenimiento)\s+([^\]]+)\]:\s*(.*)$/su', trim($segmento), $m)) {
                $fechaTexto = trim($m[2]);
                try {
                    $fechaFormateada = Carbon::parse($fechaTexto)->format('d/m/Y H:i');
                } catch (\Throwable) {
                    $fechaFormateada = $fechaTexto;
                }

                $historial[] = [
                    'titulo' => $m[1],
                    'fecha' => $fechaFormateada,
                    'detalle' => trim($m[3]),
                ];
            }
        }

        return [
            'inicial' => $inicial,
            'historial' => $historial,
        ];
    }

    public function equipo(): BelongsTo
    {
        return $this->belongsTo(Equipo::class, 'equipo_id');
    }

    public function insumo(): BelongsTo
    {
        return $this->belongsTo(Insumo::class, 'insumo_id');
    }

    public function ubicacion(): BelongsTo
    {
        return $this->belongsTo(Ubicacion::class, 'ubicacion_id');
    }

    public function reportador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reportada_por');
    }

    public function atendedor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'atendida_por');
    }

    public function bajasReemplazos(): HasMany
    {
        return $this->hasMany(BajaReemplazo::class, 'falla_id');
    }

    public function mantenimientos(): HasMany
    {
        return $this->hasMany(Mantenimiento::class, 'falla_id');
    }

    public function documentos(): MorphMany
    {
        return $this->morphMany(Documento::class, 'documentable');
    }
}
