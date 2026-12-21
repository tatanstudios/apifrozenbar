<?php

namespace App\Mail;

use App\Models\TurnoCaja;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Ticket de cierre de turno por correo: el mismo texto del ticket impreso, con las
 * secciones elegidas en Ajustes › Cierre por correo.
 */
class CierreTurnoMail extends Mailable
{
    public function __construct(public TurnoCaja $turno, public string $ticket, public string $negocio)
    {
    }

    public function envelope(): Envelope
    {
        $fecha = ($this->turno->cerrado_at ?? now())->format('d-m-Y H:i');

        return new Envelope(subject: "Cierre de caja · {$this->turno->caja?->nombre} · Turno #{$this->turno->id} · {$fecha}");
    }

    public function content(): Content
    {
        return new Content(view: 'emails.cierre-turno', text: 'emails.cierre-turno-texto', with: ['ticketHtml' => self::ticketHtml($this->ticket)]);
    }

    /** El ticket escapado para el <pre>; las líneas que más importan van en negrita. */
    public static function ticketHtml(string $ticket): string
    {
        return collect(explode("\n", $ticket))
            ->map(fn (string $l) => self::resaltar(ltrim($l)) ? '<strong>' . e($l) . '</strong>' : e($l))
            ->implode("\n");
    }

    private static function resaltar(string $linea): bool
    {
        foreach (['RETIRAR DE CAJA', 'Queda para el sig. turno', 'VENTA DEL TURNO', 'Fondo del turno'] as $inicio) {
            if (str_starts_with($linea, $inicio)) {
                return true;
            }
        }
        return false;
    }
}
