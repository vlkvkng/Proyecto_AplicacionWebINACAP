<?php

namespace App\Mail;

use App\Models\Falla;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;

class ReporteIncidenciaMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Falla $falla) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Alerta de Incidencia Técnica: #'.$this->falla->folio().' - INACAP Temuco',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.reporte_incidencia',
        );
    }

    public function attachments(): array
    {
        $documento = $this->falla->documentos()
            ->where('ruta', 'like', 'incidencias/%')
            ->latest('id')
            ->first()
            ?? $this->falla->documentos()->latest('id')->first();
        if ($documento
            && Storage::disk($documento->disco())->exists($documento->ruta)
            && $documento->verificarIntegridad()) {
            return [
                Attachment::fromStorageDisk($documento->disco(), $documento->ruta)
                    ->as($documento->nombreDescarga())
                    ->withMime('application/pdf'),
            ];
        }

        return [];
    }
}
