<?php

namespace App\Services;

use App\Exceptions\NegocioException;
use App\Models\ArqueoCaja;
use App\Models\Caja;
use App\Models\ConfiguracionNegocio;
use App\Models\MetodoPago;
use App\Models\Modificador;
use App\Models\MovimientoCaja;
use App\Models\MovimientoInventario;
use App\Models\TurnoCaja;
use App\Models\Venta;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CajaService
{
    /** Concepto de los movimientos del antiguo botón «Nivelar fondo» (los cierres viejos se reimprimen con ellos). */
    public const CONCEPTO_NIVELACION = 'Nivelación de fondo';

    /**
     * El dinero que entra o sale de la caja va al turno de quien tiene la sesión.
     * Si la caja tiene abierto el turno de otro (se fue sin cerrarlo), primero hay
     * que cerrarlo: así no se mezclan ventas ni efectivo de dos personas.
     * Cerrar y hacer arqueo sí se permite, es la forma de salir de ese estado.
     * El admin, y quien tenga «caja.turno_compartido» (varios meseros con su tablet
     * cobrando en el turno de quien abrió la caja), pueden operar en cualquier turno.
     */
    public static function exigirTurnoPropio(TurnoCaja $turno): void
    {
        $usuario = auth()->user();
        self::exigirCajaAsignada((int) $turno->caja_id, $usuario);

        if (self::puedeOperarEn($turno, $usuario)) {
            return;
        }

        $de = $turno->usuarioApertura?->nombre ?? 'otro usuario';
        throw new NegocioException("La caja tiene abierto el turno de {$de}. Ciérralo y abre el tuyo para seguir.");
    }

    /** Cierre ciego: quien no ve el historial de cierres no debe saber cuánto efectivo hay en caja. */
    public static function ocultarEsperado(): bool
    {
        return ConfiguracionNegocio::actual()->cierre_ciego && !auth()->user()?->can('caja.historial');
    }

    /**
     * Caja asignada (Usuarios › Editar): quien tiene una solo abre turno, vende y mueve dinero
     * en esa caja. Sin caja asignada, y el admin, usan cualquiera.
     */
    public static function cajaPermitida(int $cajaId, $usuario): bool
    {
        if (!$usuario || empty($usuario->caja_id) || (method_exists($usuario, 'hasRole') && $usuario->hasRole('admin'))) {
            return true;
        }

        return (int) $usuario->caja_id === $cajaId;
    }

    public static function exigirCajaAsignada(int $cajaId, $usuario): void
    {
        if (self::cajaPermitida($cajaId, $usuario)) {
            return;
        }

        $caja = Caja::find($usuario->caja_id)?->nombre ?? 'otra caja';
        throw new NegocioException("Tu usuario tiene asignada la caja «{$caja}». Solo puedes abrir turno, vender y registrar dinero en esa caja.");
    }

    /** Si el usuario puede vender y registrar dinero en ese turno (el suyo, o el de otro con permiso). */
    public static function puedeOperarEn(TurnoCaja $turno, $usuario): bool
    {
        if (!self::cajaPermitida((int) $turno->caja_id, $usuario)) {
            return false;
        }

        if (!$usuario || (int) $turno->usuario_apertura_id === (int) $usuario->id) {
            return true;
        }

        // can() pasa siempre para el admin (Gate::before)
        return method_exists($usuario, 'can') && $usuario->can('caja.turno_compartido');
    }

    /**
     * Efectivo que quedó en la gaveta al cerrar el último turno de la caja: lo contado menos
     * lo que el cierre mandó retirar (los cierres viejos no retiraban nada).
     * null si la caja nunca tuvo un turno cerrado.
     */
    public static function efectivoQueQuedo(int $cajaId): ?float
    {
        $anterior = TurnoCaja::where('caja_id', $cajaId)->where('estado', 'cerrado')
            ->latest('cerrado_at')->latest('id')->first();

        if (!$anterior || $anterior->efectivo_contado === null) {
            return null;
        }

        return self::retiroAlCerrar($anterior)['queda'] ?? round((float) $anterior->efectivo_contado, 2);
    }

    /** Fondo de Datos del negocio (fondo_caja, $90 por defecto): con él abre todo turno. */
    public static function fondoConfigurado(): float
    {
        return round((float) ConfiguracionNegocio::actual()->fondo_caja, 2);
    }

    /**
     * Cuánto se retira de la caja al cerrar para dejar solo el fondo. Se calcula sobre lo contado
     * con el fondo que había en Ajustes al cerrar (guardado en la foto del turno).
     * null si el turno sigue abierto o se cerró antes de que el cierre calculara el retiro.
     *
     * @return array{fondo: float, retirar: float, faltante: float, queda: float}|null
     */
    public static function retiroAlCerrar(TurnoCaja $turno): ?array
    {
        if ($turno->estaAbierto() || $turno->efectivo_contado === null || !isset($turno->resumen['fondo_caja'])) {
            return null;
        }
        $fondo = round((float) $turno->resumen['fondo_caja'], 2);
        $contado = round((float) $turno->efectivo_contado, 2);

        return [
            'fondo'    => $fondo,
            'retirar'  => round(max($contado - $fondo, 0), 2),
            'faltante' => round(max($fondo - $contado, 0), 2),
            'queda'    => min($contado, $fondo),
        ];
    }

    /**
     * Abre un turno en la caja. Bloquea la caja para que dos dispositivos no
     * abran a la vez; la base de datos además impide dos turnos abiertos por caja.
     */
    public static function abrir(int $cajaId, float $fondoInicial, int $usuarioId, ?string $observaciones = null): TurnoCaja
    {
        return DB::transaction(function () use ($cajaId, $fondoInicial, $usuarioId, $observaciones) {
            $caja = Caja::whereKey($cajaId)->lockForUpdate()->first();

            if (!$caja || !$caja->activo) {
                throw new NegocioException('La caja no existe o está desactivada');
            }

            if (TurnoCaja::where('caja_id', $cajaId)->where('estado', 'abierto')->exists()) {
                throw new NegocioException("{$caja->nombre} ya tiene un turno abierto");
            }

            return TurnoCaja::create([
                'caja_id'                => $cajaId,
                'usuario_apertura_id'    => $usuarioId,
                'estado'                 => 'abierto',
                'abierto_at'             => now(),
                'fondo_inicial'          => round($fondoInicial, 2),
                'observaciones_apertura' => $observaciones,
            ]);
        });
    }

    /**
     * Registra dinero que entra o sale de la caja. La usan la pantalla de caja
     * (ingresos/egresos) y, más adelante, ventas, devoluciones, abonos y gastos.
     *
     * Es idempotente por uuid: si ya existe, devuelve el registro existente.
     * Debe llamarse dentro de una transacción si forma parte de otra operación.
     */
    public static function registrarMovimiento(
        TurnoCaja $turno,
        string    $tipo,
        float     $monto,
        string    $concepto,
        int       $usuarioId,
        ?int      $metodoPagoId = null,
        ?string   $referencia = null,
        ?string   $documentoTipo = null,
        ?int      $documentoId = null,
        ?string   $uuid = null,
    ): MovimientoCaja {
        return DB::transaction(function () use (
            $turno, $tipo, $monto, $concepto, $usuarioId, $metodoPagoId, $referencia, $documentoTipo, $documentoId, $uuid
        ) {
            if ($uuid && ($existente = MovimientoCaja::where('uuid', $uuid)->first())) {
                return $existente;
            }

            // Bloquear el turno: evita registrar mientras otro dispositivo lo está cerrando
            $turno = TurnoCaja::whereKey($turno->id)->lockForUpdate()->first();

            if (!$turno->estaAbierto()) {
                throw new NegocioException('El turno de caja está cerrado');
            }

            if (!array_key_exists($tipo, MovimientoCaja::TIPOS)) {
                throw new NegocioException("Tipo de movimiento de caja no válido: {$tipo}");
            }

            if ($monto <= 0) {
                throw new NegocioException('El monto debe ser mayor a 0');
            }

            $metodo = $metodoPagoId ? MetodoPago::find($metodoPagoId) : MetodoPago::efectivo();

            if (!$metodo || !$metodo->activo) {
                throw new NegocioException('El método de pago no existe o está desactivado');
            }

            if ($metodo->requiere_referencia && !$referencia) {
                throw new NegocioException("{$metodo->nombre} requiere número de referencia");
            }

            // No se puede sacar más efectivo del que debería haber en la gaveta
            if (in_array($tipo, MovimientoCaja::TIPOS_SALIDA, true) && $metodo->afecta_efectivo) {
                $disponible = self::resumen($turno)['efectivo_esperado'];
                if (round($monto, 2) > round($disponible, 2)) {
                    // Con cierre ciego no se revela cuánto hay (lo ve solo quien ve el historial de cierres)
                    throw new NegocioException(self::ocultarEsperado()
                        ? 'No hay suficiente efectivo en caja para sacar ese monto. Págalo desde otra cuenta o registra antes un ingreso.'
                        : 'No hay suficiente efectivo en caja: disponible $' . number_format($disponible, 2));
                }
            }

            return MovimientoCaja::create([
                'uuid'           => $uuid ?: (string) Str::uuid(),
                'turno_id'       => $turno->id,
                'tipo'           => $tipo,
                'metodo_pago_id' => $metodo->id,
                'monto'          => round($monto, 2),
                'concepto'       => $concepto,
                'referencia'     => $referencia,
                'documento_tipo' => $documentoTipo,
                'documento_id'   => $documentoId,
                'usuario_id'     => $usuarioId,
            ]);
        });
    }

    /**
     * Separa la nivelación del fondo de la venta. Lo que se nivela antes de la primera venta
     * ajusta el fondo con el que arranca el turno («Fondo del turno»); lo que se nivela después
     * es dinero de la venta que se retira de la gaveta («nivelacion_retiro», positivo = se sacó).
     *
     * @return array{nivelacion_apertura: float, fondo_turno: float, nivelacion_retiro: float, ids_apertura: int[], ids: int[]}
     */
    public static function fondoDelTurno(TurnoCaja $turno, ?\Illuminate\Support\Collection $movimientos = null): array
    {
        $movimientos ??= MovimientoCaja::where('turno_id', $turno->id)->where('anulado', false)->get();

        $primeraVenta = $movimientos->where('tipo', 'venta')->min('id');
        $nivelaciones = $movimientos->filter(fn ($m) => !$m->anulado
            && in_array($m->tipo, ['ingreso', 'egreso'], true)
            && str_starts_with((string) $m->concepto, self::CONCEPTO_NIVELACION));
        $apertura = $nivelaciones->filter(fn ($m) => $primeraVenta === null || $m->id < $primeraVenta);
        $despues  = $nivelaciones->diffKeys($apertura);
        $neto = fn ($lista) => round((float) $lista->sum(fn ($m) => $m->tipo === 'ingreso' ? (float) $m->monto : -(float) $m->monto), 2);

        return [
            'nivelacion_apertura' => $neto($apertura),
            'fondo_turno'         => round((float) $turno->fondo_inicial + $neto($apertura), 2),
            'nivelacion_retiro'   => round(-$neto($despues), 2),
            'ids_apertura'        => $apertura->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            'ids'                 => $nivelaciones->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
        ];
    }

    /**
     * Anula un ingreso o egreso manual (los de ventas se revierten desde su documento).
     */
    public static function anularMovimiento(MovimientoCaja $movimiento, ?string $motivo, int $usuarioId): MovimientoCaja
    {
        return DB::transaction(function () use ($movimiento, $motivo, $usuarioId) {
            $turno = TurnoCaja::whereKey($movimiento->turno_id)->lockForUpdate()->first();
            $movimiento = MovimientoCaja::whereKey($movimiento->id)->lockForUpdate()->first();

            if (!$turno->estaAbierto()) {
                throw new NegocioException('No se puede anular: el turno ya está cerrado');
            }
            if ($movimiento->anulado) {
                throw new NegocioException('El movimiento ya estaba anulado');
            }
            if (!in_array($movimiento->tipo, MovimientoCaja::TIPOS_MANUALES, true)) {
                throw new NegocioException('Este movimiento se corrige desde su documento (venta, devolución, abono o gasto)');
            }

            // Anular un ingreso en efectivo saca dinero: no puede dejar la gaveta en negativo
            if ($movimiento->esEntrada() && $movimiento->metodoPago->afecta_efectivo) {
                $disponible = self::resumen($turno)['efectivo_esperado'];
                if ((float) $movimiento->monto > $disponible + 0.001) {
                    throw new NegocioException('No se puede anular: el efectivo en caja quedaría negativo');
                }
            }

            $movimiento->update([
                'anulado'          => true,
                'anulado_por'      => $usuarioId,
                'anulado_at'       => now(),
                'motivo_anulacion' => $motivo,
            ]);

            return $movimiento;
        });
    }

    /**
     * Anula los movimientos de caja de un documento (ej. una venta anulada).
     * El documento ya validó su propia regla; aquí solo se cuida que el turno siga
     * abierto y que la gaveta no quede con efectivo negativo.
     * Debe llamarse dentro de una transacción.
     */
    public static function anularPorDocumento(TurnoCaja $turno, string $documentoTipo, int $documentoId, ?string $motivo, int $usuarioId): void
    {
        $turno = TurnoCaja::whereKey($turno->id)->lockForUpdate()->first();

        if (!$turno->estaAbierto()) {
            throw new NegocioException('El turno de caja de este documento ya está cerrado');
        }

        $movimientos = MovimientoCaja::with('metodoPago')
            ->where('turno_id', $turno->id)
            ->where('documento_tipo', $documentoTipo)
            ->where('documento_id', $documentoId)
            ->where('anulado', false)
            ->lockForUpdate()
            ->get();

        $efectivoQueSale = $movimientos
            ->filter(fn ($m) => $m->esEntrada() && $m->metodoPago->afecta_efectivo)
            ->sum('monto');

        if ($efectivoQueSale > self::resumen($turno)['efectivo_esperado'] + 0.001) {
            throw new NegocioException('No hay suficiente efectivo en caja para revertir este documento');
        }

        foreach ($movimientos as $m) {
            $m->update([
                'anulado'          => true,
                'anulado_por'      => $usuarioId,
                'anulado_at'       => now(),
                'motivo_anulacion' => $motivo,
            ]);
        }
    }

    /**
     * Total de un conteo por denominaciones, calculado en el servidor.
     * $denominaciones = ['20' => 3, '0.25' => 8, ...]
     */
    public static function totalDenominaciones(array $denominaciones): float
    {
        $validas = collect(config('caja.denominaciones'))->pluck('valor')->all();
        $total = 0;

        foreach ($denominaciones as $valor => $cantidad) {
            if (!in_array((string) $valor, $validas, true)) {
                throw new NegocioException("Denominación no válida: {$valor}");
            }
            if (!is_numeric($cantidad) || $cantidad < 0 || floor($cantidad) != $cantidad) {
                throw new NegocioException("La cantidad de {$valor} debe ser un número entero");
            }
            // En centavos para no acumular errores de punto flotante
            $total += (int) round(((float) $valor) * 100) * (int) $cantidad;
        }

        return $total / 100;
    }

    /**
     * Arqueo parcial: cuenta la gaveta sin cerrar el turno.
     */
    public static function arqueo(TurnoCaja $turno, ?array $denominaciones, ?float $totalContado, int $usuarioId, ?string $observaciones = null): ArqueoCaja
    {
        return DB::transaction(function () use ($turno, $denominaciones, $totalContado, $usuarioId, $observaciones) {
            $turno = TurnoCaja::whereKey($turno->id)->lockForUpdate()->first();

            if (!$turno->estaAbierto()) {
                throw new NegocioException('El turno de caja está cerrado');
            }

            return self::crearArqueo($turno, 'parcial', $denominaciones, $totalContado, $usuarioId, $observaciones);
        });
    }

    /**
     * Cierra el turno: cuenta el efectivo, calcula la diferencia contra lo esperado
     * y guarda una foto de los totales para el historial.
     */
    public static function cerrar(TurnoCaja $turno, ?array $denominaciones, ?float $totalContado, int $usuarioId, ?string $observaciones = null): TurnoCaja
    {
        return DB::transaction(function () use ($turno, $denominaciones, $totalContado, $usuarioId, $observaciones) {
            $turno = TurnoCaja::whereKey($turno->id)->lockForUpdate()->first();

            if (!$turno->estaAbierto()) {
                throw new NegocioException('El turno ya está cerrado');
            }

            $arqueo  = self::crearArqueo($turno, 'cierre', $denominaciones, $totalContado, $usuarioId, $observaciones);
            $resumen = self::resumen($turno);

            $turno->update([
                'estado'               => 'cerrado',
                'cerrado_at'           => now(),
                'usuario_cierre_id'    => $usuarioId,
                'total_ventas'         => $resumen['totales']['ventas'],
                'total_ingresos'       => $resumen['totales']['ingresos'],
                'total_egresos'        => $resumen['totales']['egresos'],
                'efectivo_esperado'    => $arqueo->efectivo_esperado,
                'efectivo_contado'     => $arqueo->total_contado,
                'diferencia'           => $arqueo->diferencia,
                'resumen'              => [
                    'por_metodo'         => $resumen['por_metodo'],
                    'por_tipo'           => $resumen['por_tipo'],
                    'ventas_por_usuario' => $resumen['ventas_por_usuario'],
                    'consumo'            => $resumen['consumo'],
                    'por_comprar'        => $resumen['por_comprar'],
                    'fondo_caja'         => self::fondoConfigurado(),
                ],
                'observaciones_cierre' => $observaciones,
            ]);

            return $turno;
        });
    }

    /**
     * Reabre un turno cerrado (corrección excepcional, solo con permiso caja.reabrir).
     */
    public static function reabrir(TurnoCaja $turno): TurnoCaja
    {
        return DB::transaction(function () use ($turno) {
            $turno = TurnoCaja::whereKey($turno->id)->lockForUpdate()->first();

            if ($turno->estaAbierto()) {
                throw new NegocioException('El turno ya está abierto');
            }

            Caja::whereKey($turno->caja_id)->lockForUpdate()->first();
            if (TurnoCaja::where('caja_id', $turno->caja_id)->where('estado', 'abierto')->exists()) {
                throw new NegocioException('La caja ya tiene otro turno abierto: ciérralo primero');
            }

            $turno->update([
                'estado'            => 'abierto',
                'cerrado_at'        => null,
                'usuario_cierre_id' => null,
                'efectivo_esperado' => null,
                'efectivo_contado'  => null,
                'diferencia'        => null,
                'resumen'           => null,
            ]);

            return $turno;
        });
    }

    /**
     * Lo vendido por forma de pago (menos devoluciones) de varios turnos en una sola consulta, para
     * el historial. Mismas cifras que «Ventas por forma de pago» del ticket; solo métodos con ventas.
     *
     * @return array<int, array<int, array{metodo_pago_id: int, nombre: string, ventas: float}>> por id de turno
     */
    public static function ventasPorMetodo(array $turnoIds): array
    {
        return DB::table('movimientos_caja as m')
            ->join('metodos_pago as mp', 'mp.id', '=', 'm.metodo_pago_id')
            ->whereIn('m.turno_id', $turnoIds)
            ->where('m.anulado', false)
            ->whereIn('m.tipo', ['venta', 'devolucion'])
            ->groupBy('m.turno_id', 'mp.id', 'mp.nombre', 'mp.orden')
            ->orderBy('mp.orden')->orderBy('mp.id')
            ->get(['m.turno_id', 'mp.id', 'mp.nombre', DB::raw("SUM(CASE WHEN m.tipo = 'venta' THEN m.monto ELSE -m.monto END) as ventas")])
            ->map(fn ($f) => ['turno_id' => (int) $f->turno_id, 'metodo_pago_id' => (int) $f->id, 'nombre' => $f->nombre, 'ventas' => round((float) $f->ventas, 2)])
            ->filter(fn ($f) => $f['ventas'] != 0)
            ->groupBy('turno_id')
            ->map(fn ($g) => $g->map(fn ($f) => collect($f)->except('turno_id')->all())->values()->all())
            ->all();
    }

    /** Cuántas ventas hay en esos movimientos: una venta pagada con dos métodos son dos movimientos, pero una venta. */
    public static function contarVentas(\Illuminate\Support\Collection $movimientos): int
    {
        return $movimientos->where('tipo', 'venta')
            ->unique(fn ($m) => $m->documento_id ? "venta-{$m->documento_id}" : "mov-{$m->id}")
            ->count();
    }

    /**
     * Totales del turno calculados desde sus movimientos vigentes (no anulados).
     */
    public static function resumen(TurnoCaja $turno): array
    {
        $movimientos = MovimientoCaja::with(['metodoPago', 'usuario:id,nombre'])
            ->where('turno_id', $turno->id)
            ->where('anulado', false)
            ->get();

        $porTipo = [];
        foreach (array_keys(MovimientoCaja::TIPOS) as $tipo) {
            $porTipo[$tipo] = round((float) $movimientos->where('tipo', $tipo)->sum('monto'), 2);
        }

        // Por método de pago: siempre aparece el efectivo, aunque no tenga movimientos
        $metodos = MetodoPago::whereIn('id', $movimientos->pluck('metodo_pago_id')->unique())
            ->orWhere(fn ($q) => $q->where('tipo', 'efectivo')->where('activo', true))
            ->orderBy('orden')
            ->get();

        $porMetodo = $metodos->map(function (MetodoPago $m) use ($movimientos) {
            $delMetodo = $movimientos->where('metodo_pago_id', $m->id);
            $entradas  = (float) $delMetodo->filter(fn ($mov) => $mov->esEntrada())->sum('monto');
            $salidas   = (float) $delMetodo->reject(fn ($mov) => $mov->esEntrada())->sum('monto');

            return [
                'metodo_pago_id'  => $m->id,
                'nombre'          => $m->nombre,
                'tipo'            => $m->tipo,
                'afecta_efectivo' => $m->afecta_efectivo,
                'entradas'        => round($entradas, 2),
                'salidas'         => round($salidas, 2),
                'neto'            => round($entradas - $salidas, 2),
                // Solo lo vendido con este método (menos devoluciones): sin gastos, ingresos ni egresos
                'ventas'          => round((float) $delMetodo->where('tipo', 'venta')->sum('monto')
                    - (float) $delMetodo->where('tipo', 'devolucion')->sum('monto'), 2),
            ];
        })->values();

        $efectivoEsperado = (float) $turno->fondo_inicial
            + $porMetodo->where('afecta_efectivo', true)->sum('neto');

        $ventasPorUsuario = $movimientos->where('tipo', 'venta')
            ->groupBy('usuario_id')
            ->map(fn ($grupo) => [
                'usuario_id' => $grupo->first()->usuario_id,
                'usuario'    => $grupo->first()->usuario?->nombre,
                'cantidad'   => self::contarVentas($grupo),
                'total'      => round((float) $grupo->sum('monto'), 2),
            ])
            ->sortByDesc('total')
            ->values();

        $fondo = self::fondoDelTurno($turno, $movimientos);

        return [
            'fondo_inicial'      => (float) $turno->fondo_inicial,
            // Fondo con el que arrancó a vender (fondo inicial ± «Nivelar fondo» antes de la primera venta)
            'fondo_turno'        => $fondo['fondo_turno'],
            'nivelacion'         => collect($fondo)->except(['ids_apertura', 'ids'])->all(),
            // Al cerrar: cuánto se retira para dejar el fondo (null con el turno abierto)
            'retiro'             => self::retiroAlCerrar($turno),
            'consumo'            => self::consumoDelTurno($turno),
            // Un turno cerrado conserva la lista de compras que dejó; uno abierto la calcula en vivo
            'por_comprar'        => !$turno->estaAbierto() && isset($turno->resumen['por_comprar'])
                ? $turno->resumen['por_comprar']
                : InventarioService::productosEnAlerta(),
            // Datos del negocio: si el ticket de cierre imprime «POR COMPRAR» (la pantalla la muestra siempre)
            'ticket_por_comprar' => (bool) ConfiguracionNegocio::actual()->ticket_por_comprar,
            // Ticket de cierre → «Ventas por empleado» (la impresión del navegador también lo respeta)
            'ticket_ventas_por_usuario' => ConfiguracionNegocio::actual()->seccionesCierre()['ventas_por_usuario'],
            'efectivo_esperado'  => round($efectivoEsperado, 2),
            'por_tipo'           => $porTipo,
            'por_metodo'         => $porMetodo->all(),
            'ventas_por_usuario' => $ventasPorUsuario->all(),
            'totales'            => [
                'ventas'       => $porTipo['venta'],
                'devoluciones' => $porTipo['devolucion'],
                'ingresos'     => round($porTipo['ingreso'] + $porTipo['abono'] + $porTipo['anticipo'], 2),
                'egresos'      => round($porTipo['egreso'] + $porTipo['gasto'] + $porTipo['pago_proveedor'], 2),
            ],
        ];
    }

    /**
     * Lo que salió del inventario con las ventas del turno (los insumos de las recetas
     * incluidos), separando lo vendido del consumo interno. Las ventas anuladas no cuentan.
     */
    public static function consumoDelTurno(TurnoCaja $turno): array
    {
        $ventas = Venta::where('turno_id', $turno->id)->where('estado', '!=', 'anulada')->select('id');

        return MovimientoInventario::query()
            ->join('productos', 'productos.id', '=', 'movimientos_inventario.producto_id')
            ->leftJoin('unidades_medida', 'unidades_medida.id', '=', 'productos.unidad_medida_id')
            ->where('movimientos_inventario.referencia_tipo', 'venta')
            ->whereIn('movimientos_inventario.referencia_id', $ventas)
            ->whereIn('movimientos_inventario.tipo', ['venta', 'consumo_interno'])
            ->groupBy('productos.id', 'productos.nombre', 'unidades_medida.abreviatura')
            ->orderBy('productos.nombre')
            ->get([
                'productos.id as producto_id',
                'productos.nombre as producto',
                'unidades_medida.abreviatura as unidad',
                DB::raw("SUM(CASE WHEN movimientos_inventario.tipo = 'venta' THEN movimientos_inventario.cantidad ELSE 0 END) as vendido"),
                DB::raw("SUM(CASE WHEN movimientos_inventario.tipo = 'consumo_interno' THEN movimientos_inventario.cantidad ELSE 0 END) as consumo_interno"),
                DB::raw('SUM(movimientos_inventario.costo_total) as costo'),
            ])
            ->map(fn ($m) => [
                'producto_id'     => $m->producto_id,
                'producto'        => $m->producto,
                'unidad'          => $m->unidad,
                'vendido'         => round((float) $m->vendido, 4),
                'consumo_interno' => round((float) $m->consumo_interno, 4),
                'costo'           => round((float) $m->costo, 2),
            ])
            ->all();
    }

    /**
     * Detalle del turno para el ticket de cierre: cuántas ventas hubo, qué productos
     * se vendieron (sin consumo interno ni lo devuelto) y cada entrada o salida de
     * dinero que no es venta (gastos, egresos, pagos a proveedor, ingresos, abonos...).
     */
    public static function detalleTurno(TurnoCaja $turno): array
    {
        $ventas = Venta::where('turno_id', $turno->id)->where('estado', '!=', 'anulada');

        // Por producto; los de bloque «por pieza» (Sodas), un renglón por sabor: «2 x Soda · Pepsi», sin total de Soda
        $productos = DB::table('ventas_detalle')
            ->join('ventas', 'ventas.id', '=', 'ventas_detalle.venta_id')
            ->leftJoin('productos', 'productos.id', '=', 'ventas_detalle.producto_id')
            ->where('ventas.turno_id', $turno->id)
            ->where('ventas.estado', '!=', 'anulada')
            ->where('ventas_detalle.consumo_interno', false)
            ->groupBy('ventas_detalle.producto_id', 'productos.nombre', 'ventas_detalle.nombre_producto')
            ->get([
                'ventas_detalle.producto_id',
                'productos.nombre as base',
                'ventas_detalle.nombre_producto',
                DB::raw('SUM(ventas_detalle.cantidad - ventas_detalle.cantidad_devuelta) as cantidad'),
                // Lo devuelto descuenta su parte del subtotal
                DB::raw('SUM(CASE WHEN ventas_detalle.cantidad > 0 THEN ventas_detalle.subtotal * (ventas_detalle.cantidad - ventas_detalle.cantidad_devuelta) / ventas_detalle.cantidad ELSE 0 END) as total'),
            ])
            ->map(fn ($p) => [
                'clave'    => $p->producto_id . '|' . ($nombre = $p->base ? Modificador::nombreConPieza((string) $p->nombre_producto, $p->base) : $p->nombre_producto),
                'producto' => $nombre,
                'cantidad' => (float) $p->cantidad,
                'total'    => (float) $p->total,
            ])
            ->groupBy('clave')
            ->map(fn ($g) => [
                'producto' => $g->first()['producto'],
                'cantidad' => round($g->sum('cantidad'), 4),
                'total'    => round($g->sum('total'), 2),
            ])
            ->filter(fn ($p) => $p['cantidad'] > 0)
            ->sortByDesc('cantidad')
            ->values()
            ->all();

        // La nivelación de apertura no es gasto ni entrada del turno: va en «Fondo del turno»
        $deApertura = self::fondoDelTurno($turno)['ids_apertura'];
        $movimientos = MovimientoCaja::with('metodoPago:id,nombre,afecta_efectivo')
            ->where('turno_id', $turno->id)
            ->where('anulado', false)
            ->where('tipo', '!=', 'venta')
            ->whereNotIn('id', $deApertura)
            ->orderBy('created_at')->orderBy('id')
            ->get()
            ->map(fn (MovimientoCaja $m) => [
                'tipo'     => $m->tipo,
                // «Gasto G-0003: Verdulería · tomates» → «Verdulería · tomates»
                'concepto' => preg_replace('/^Gasto \S+: /u', '', (string) $m->concepto),
                'monto'    => round((float) $m->monto, 2),
                'metodo'   => $m->metodoPago?->afecta_efectivo ? null : $m->metodoPago?->nombre,
                'hora'     => $m->created_at?->format('H:i'),
            ]);

        return [
            'ventas_cantidad' => $ventas->count(),
            'productos'       => $productos,
            'salidas'         => $movimientos->whereIn('tipo', MovimientoCaja::TIPOS_SALIDA)->values()->all(),
            'entradas'        => $movimientos->whereIn('tipo', MovimientoCaja::TIPOS_ENTRADA)->values()->all(),
        ];
    }

    private static function crearArqueo(TurnoCaja $turno, string $tipo, ?array $denominaciones, ?float $totalContado, int $usuarioId, ?string $observaciones): ArqueoCaja
    {
        if ($denominaciones) {
            $denominaciones = array_filter($denominaciones, fn ($c) => (int) $c > 0);
            $contado = self::totalDenominaciones($denominaciones);
        } elseif ($totalContado !== null) {
            $contado = round($totalContado, 2);
        } else {
            throw new NegocioException('Indica el efectivo contado');
        }

        $esperado = self::resumen($turno)['efectivo_esperado'];

        return ArqueoCaja::create([
            'turno_id'          => $turno->id,
            'tipo'              => $tipo,
            'denominaciones'    => $denominaciones ?: null,
            'total_contado'     => $contado,
            'efectivo_esperado' => $esperado,
            'diferencia'        => round($contado - $esperado, 2),
            'observaciones'     => $observaciones,
            'usuario_id'        => $usuarioId,
        ]);
    }
}
