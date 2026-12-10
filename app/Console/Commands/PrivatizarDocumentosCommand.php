<?php

namespace App\Console\Commands;

use App\Models\Documento;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PrivatizarDocumentosCommand extends Command
{
    protected $signature = 'panol:privatizar-documentos';

    protected $description = 'Mueve los documentos confidenciales del disco público al disco privado.';

    public function handle(): int
    {
        $movidos = 0;
        $omitidos = 0;

        Documento::query()
            ->where(function ($query) {
                foreach (['incidencias/', 'documentos/compras/', 'bajas/documentos/', 'mantenimientos/informes/', 'cotizaciones/', 'equipos/fotografias/'] as $prefijo) {
                    $query->orWhere('ruta', 'like', $prefijo.'%');
                }
            })
            ->each(function (Documento $documento) use (&$movidos, &$omitidos) {
                if (! $documento->esPrivado() || Storage::disk('local')->exists($documento->ruta)) {
                    $omitidos++;

                    return;
                }

                if (! Storage::disk('public')->exists($documento->ruta)) {
                    $omitidos++;

                    return;
                }

                $contenido = Storage::disk('public')->get($documento->ruta);

                if (! $documento->esFotografiaEquipo() && $documento->hash_sha256 && hash('sha256', $contenido) !== $documento->hash_sha256) {
                    $omitidos++;

                    return;
                }

                if (! Storage::disk('local')->put($documento->ruta, $contenido)) {
                    $omitidos++;

                    return;
                }

                Storage::disk('public')->delete($documento->ruta);
                $movidos++;
            });

        foreach (Storage::disk('public')->allFiles('equipos/fotografias') as $ruta) {
            if (! Storage::disk('local')->exists($ruta)) {
                Storage::disk('local')->put($ruta, Storage::disk('public')->get($ruta));
                $movidos++;
            }

            Storage::disk('public')->delete($ruta);
        }

        $this->info("Documentos movidos: {$movidos}. Omitidos: {$omitidos}.");

        return self::SUCCESS;
    }
}
