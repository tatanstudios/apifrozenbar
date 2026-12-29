<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Horas que se guardan una sola vez, al crear el registro (coinciden con su created_at). */
    private const COLUMNAS = ['turnos_caja' => 'abierto_at', 'ordenes' => 'abierta_at', 'comandas' => 'enviada_at'];

    /**
     * Las tablas creadas en MariaDB dejaron estas columnas con «ON UPDATE CURRENT_TIMESTAMP»: al
     * cerrar el turno, la hora de apertura se cambiaba por la del cierre. Se quita y se recupera
     * la hora original. Donde la columna ya está bien no cambia nada.
     */
    public function up(): void
    {
        foreach (self::COLUMNAS as $tabla => $columna) {
            $extra = DB::selectOne('SELECT EXTRA AS extra FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$tabla, $columna])?->extra;
            if (!str_contains(strtolower((string) $extra), 'on update')) {
                continue;
            }
            // Con DEFAULT explícito, MariaDB no vuelve a agregar el ON UPDATE
            DB::statement("ALTER TABLE {$tabla} MODIFY {$columna} TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP");
            DB::statement("UPDATE {$tabla} SET {$columna} = created_at WHERE created_at IS NOT NULL AND {$columna} > created_at");
        }
    }

    public function down(): void
    {
        // Es una corrección: no se vuelve al ON UPDATE
    }
};
