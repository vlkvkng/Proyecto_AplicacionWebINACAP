<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Storage;

// Solo mueve archivos; no modifica el esquema.
return new class extends Migration
{
    public function up(): void
    {
        $this->mover('public', 'local');
    }

    public function down(): void {}

    private function mover(string $origen, string $destino): void
    {
        if (! Storage::disk($origen)->exists('incidencias')) {
            return;
        }

        foreach (Storage::disk($origen)->files('incidencias') as $ruta) {
            $contenido = Storage::disk($origen)->get($ruta);

            if ($contenido === null || ! Storage::disk($destino)->put($ruta, $contenido)) {
                throw new RuntimeException("No se pudo mover {$ruta} al disco {$destino}.");
            }

            Storage::disk($origen)->delete($ruta);
        }
    }
};
