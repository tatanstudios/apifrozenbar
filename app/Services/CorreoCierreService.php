<?php

namespace App\Services;

use App\Exceptions\NegocioException;
use App\Mail\CierreTurnoMail;
use App\Models\ConfiguracionNegocio;
use App\Models\Impresora;
use App\Models\TurnoCaja;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Ticket de cierre por correo: al cerrar el turno se manda a los correos de
 * Ajustes › Cierre por correo, si el envío está encendido (interruptor en Caja y turno).
 */
class CorreoCierreService
{
    /** Columnas del texto del correo (como una impresora de 80 mm). */
    private const COLUMNAS = 48;

    public static function textoTicket(TurnoCaja $turno): string
    {
        $config = ConfiguracionNegocio::actual();
        $papel = new Impresora(['ancho_caracteres' => self::COLUMNAS]);

        return ImpresionService::cierre($turno, $papel, $config->seccionesCorreo())->textoPlano();
    }

    /** Envía el cierre a la lista de correos. Lanza error si no hay correos o falla el envío. */
    public static function enviar(TurnoCaja $turno): array
    {
        $config = ConfiguracionNegocio::actual();
        $correos = $config->correosCierre();
        if (!$correos) {
            throw new NegocioException('No hay correos configurados para el cierre');
        }

        $turno->loadMissing('caja');
        Mail::to($correos)->send(new CierreTurnoMail($turno, self::textoTicket($turno), $config->nombre ?: 'The Frozen Bar'));

        return $correos;
    }

    /**
     * Al cerrar el turno: si el envío está encendido, lo manda después de responder
     * (el cierre no espera al correo). Un error de correo solo queda en el log.
     */
    public static function alCerrar(TurnoCaja $turno): bool
    {
        $config = ConfiguracionNegocio::actual();
        if (!$config->correo_cierre_activo || !$config->correosCierre()) {
            return false;
        }

        dispatch(function () use ($turno) {
            try {
                self::enviar($turno->fresh());
            } catch (\Throwable $e) {
                Log::error("No se pudo enviar el cierre del turno {$turno->id} por correo: {$e->getMessage()}");
            }
        })->afterResponse();

        return true;
    }
}
