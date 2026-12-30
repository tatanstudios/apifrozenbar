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

        return new Envelope(subject: "Cierre de caja · {$this->turno->caja?->nombre} · {$fecha}");
    }

    public function content(): Content
    {
        return new Content(view: 'emails.cierre-turno', text: 'emails.cierre-turno-texto', with: ['ticketHtml' => self::ticketHtml($this->ticket)]);
    }

    /**
     * El ticket como filas de tabla: el texto viene a columnas fijas (papel de 80 mm) y en el
     * teléfono no cabe, así que cada renglón se arma para que se acomode al ancho de la pantalla.
     */
    public static function ticketHtml(string $ticket): string
    {
        $encabezado = true; // hasta el primer separador va centrado

        return collect(explode("\n", rtrim($ticket)))->map(function (string $l) use (&$encabezado) {
            $texto = trim($l);
            if ($texto === '') {
                return self::fila('&nbsp;');
            }
            if (preg_match('/^-+$/', $texto)) {
                $encabezado = false;
                return '<tr><td colspan="2" style="padding:6px 0;"><div style="border-top:1px dashed #9ca3af;font-size:0;line-height:0;">&nbsp;</div></td></tr>';
            }
            if ($encabezado) {
                return self::fila('<strong>' . e($texto) . '</strong>', 'text-align:center;');
            }

            // Renglón de dos columnas: separadas por varios espacios, o por uno si termina en un monto
            if (!preg_match('/^(.*\S)\s{2,}(\S.*)$/u', $texto, $m) && !preg_match('/^(.*\S)\s(-?\$[\d,.]+)$/u', $texto, $m)) {
                return self::fila(e($texto));
            }
            [, $izquierda, $derecha] = $m;

            // La fecha de apertura y la de cierre van completas debajo de su título
            if (in_array($izquierda, ['Apertura', 'Cierre'], true)) {
                return self::fila(e($izquierda) . '<br><span style="white-space:nowrap;">' . e($derecha) . '</span>', 'padding-bottom:6px;');
            }
            // Las rayas de las firmas se acortan para que quepan las dos
            [$izquierda, $derecha] = preg_replace('/^_+$/', str_repeat('_', 14), [$izquierda, $derecha]);

            [$abre, $cierra] = self::resaltar($texto) ? ['<strong>', '</strong>'] : ['', ''];
            $junto = mb_strlen($derecha) <= 14 ? 'white-space:nowrap;' : '';

            return '<tr><td style="padding:1px 8px 1px 0;vertical-align:top;">' . $abre . e($izquierda) . $cierra . '</td>'
                . '<td align="right" style="padding:1px 0;vertical-align:bottom;text-align:right;' . $junto . '">' . $abre . e($derecha) . $cierra . '</td></tr>';
        })->implode("\n");
    }

    private static function fila(string $html, string $estilo = ''): string
    {
        return '<tr><td colspan="2" style="padding:1px 0;' . $estilo . '">' . $html . '</td></tr>';
    }

    private static function resaltar(string $linea): bool
    {
        foreach (['RETIRAR DE CAJA', 'Queda para el sig. turno', 'VENTA DEL TURNO'] as $inicio) {
            if (str_starts_with($linea, $inicio)) {
                return true;
            }
        }
        return false;
    }
}
