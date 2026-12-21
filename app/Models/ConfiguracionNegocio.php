<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConfiguracionNegocio extends Model
{
    protected $table = 'configuracion_negocio';

    protected $fillable = [
        'nombre',
        'razon_social',
        'nit',
        'nrc',
        'actividad_economica',
        'tipo_establecimiento',
        'direccion',
        'telefono',
        'correo',
        'logo',
        'moneda',
        'simbolo_moneda',
        'permitir_stock_negativo',
        'descuento_max_sin_autorizacion',
        'cierre_ciego',
        'aviso_cambio',
        'fondo_caja',
        'ticket_por_comprar',
        'ticket_cierre',
        'imprimir_cierre_activo',
        'correo_cierre_activo',
        'correo_cierre_destinos',
        'correo_cierre_secciones',
        'venta_rapida',
        'orden_menu',
        'ocultar_admin',
        'mensaje_ticket',
    ];

    /**
     * Secciones del ticket de cierre que el administrador puede apagar (todas encendidas por defecto).
     * «POR COMPRAR» sigue en su propia columna, ticket_por_comprar.
     */
    const SECCIONES_CIERRE = [
        'total_vendido'      => 'Total vendido y número de ventas',
        'movimientos'        => 'Fondo, ventas, ingresos y egresos',
        'por_metodo'         => 'Ventas por forma de pago',
        'ventas_por_usuario' => 'Ventas por empleado',
        'gastos'             => 'Gastos y salidas (cada uno con su concepto)',
        'entradas'           => 'Otras entradas (ingresos, abonos, anticipos)',
        'productos'          => 'Productos vendidos',
        'efectivo'           => 'Debe haber en caja, contado, diferencia, cuánto retirar y la venta aparte del fondo',
        'conteo'             => 'Conteo de billetes y monedas',
        'observaciones'      => 'Observaciones del cierre',
        'firmas'             => 'Líneas de firma (cajero y supervisor)',
    ];

    /**
     * Opciones de la tablet que el administrador puede ocultarse (Configuración › Ocultar en la tablet).
     * Las claves son las de la app: «inicio.<módulo>» y «ajustes.<sección>».
     */
    const OPCIONES_TABLET = [
        'Menú de inicio' => [
            'inicio.mesas'      => 'Mesas',
            'inicio.venta'      => 'Venta rápida',
            'inicio.comandas'   => 'Comandas enviadas',
            'inicio.turno'      => 'Caja y turno',
            'inicio.cierres'    => 'Historial de cierres',
            'inicio.monitor'    => 'Monitor de cajas',
            'inicio.ventas'     => 'Ventas',
            'inicio.clientes'   => 'Clientes',
            'inicio.pedidos'    => 'Pedidos especiales',
            'inicio.compras'    => 'Compras',
            'inicio.gastos'     => 'Gastos',
            'inicio.inventario' => 'Inventario',
            'inicio.produccion' => 'Producción',
            'inicio.catalogo'   => 'Catálogo',
            'inicio.ajustes'    => 'Ajustes',
            'inicio.resumen'    => 'Resumen del día',
        ],
        'Ajustes' => [
            'ajustes.mesas'      => 'Mesas y cocina',
            'ajustes.negocio'    => 'Negocio, cajas y pagos',
            'ajustes.menu'       => 'Orden del menú',
            'ajustes.cierre'     => 'Ticket de cierre',
            'ajustes.correo'     => 'Cierre por correo',
            'ajustes.impresoras' => 'Impresoras',
            'ajustes.usuarios'   => 'Usuarios',
            'ajustes.roles'      => 'Roles y permisos',
            'ajustes.manuales'   => 'Manuales por rol',
        ],
    ];

    protected $casts = [
        'ticket_cierre'                  => 'array',
        'imprimir_cierre_activo'         => 'boolean',
        'correo_cierre_activo'           => 'boolean',
        'correo_cierre_destinos'         => 'array',
        'correo_cierre_secciones'        => 'array',
        'venta_rapida'                   => 'array',
        'orden_menu'                     => 'array',
        'ocultar_admin'                  => 'array',
        'permitir_stock_negativo'        => 'boolean',
        'descuento_max_sin_autorizacion' => 'decimal:2',
        'cierre_ciego'                   => 'boolean',
        'aviso_cambio'                   => 'boolean',
        'fondo_caja'                     => 'decimal:2',
        'ticket_por_comprar'             => 'boolean',
    ];

    /**
     * Devuelve la única fila de configuración, creándola con valores por defecto si no existe.
     */
    /**
     * Lo que se ve en Venta rápida: categorías y productos elegidos por el administrador.
     * Las dos listas vacías = todo el menú.
     */
    public function ventaRapida(): array
    {
        $v = is_array($this->venta_rapida) ? $this->venta_rapida : [];

        return [
            'categorias' => array_values(array_map('intval', $v['categorias'] ?? [])),
            'productos'  => array_values(array_map('intval', $v['productos'] ?? [])),
        ];
    }

    /** Secciones del ticket de cierre con su estado: lo guardado encima de «todas encendidas». */
    public function seccionesCierre(): array
    {
        $guardado = is_array($this->ticket_cierre) ? $this->ticket_cierre : [];
        $secciones = [];
        foreach (array_keys(self::SECCIONES_CIERRE) as $clave) {
            $secciones[$clave] = array_key_exists($clave, $guardado) ? (bool) $guardado[$clave] : true;
        }
        $secciones['por_comprar'] = (bool) $this->ticket_por_comprar;

        return $secciones;
    }

    /**
     * Secciones del ticket de cierre por correo: lo guardado encima de «todas encendidas».
     * Son independientes de las del ticket impreso (incluye «por_comprar»).
     */
    public function seccionesCorreo(): array
    {
        $guardado = is_array($this->correo_cierre_secciones) ? $this->correo_cierre_secciones : [];
        $secciones = [];
        foreach ([...array_keys(self::SECCIONES_CIERRE), 'por_comprar'] as $clave) {
            $secciones[$clave] = array_key_exists($clave, $guardado) ? (bool) $guardado[$clave] : true;
        }

        return $secciones;
    }

    /** Correos a los que se envía el cierre (sin repetidos ni vacíos). */
    public function correosCierre(): array
    {
        return array_values(array_unique(array_filter(array_map('trim', (array) ($this->correo_cierre_destinos ?? [])))));
    }

    public static function actual(): self
    {
        return static::query()->first() ?? static::create(['nombre' => 'The Frozen Bar']);
    }
}
