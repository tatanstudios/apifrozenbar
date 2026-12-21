<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Interruptor de Caja y turno: si al cerrar el turno se imprime el ticket de cierre
     * (encendido por defecto, como hasta ahora). El botón «Imprimir cierre» sigue igual.
     */
    public function up(): void
    {
        Schema::table('configuracion_negocio', function (Blueprint $table) {
            $table->boolean('imprimir_cierre_activo')->default(true)->after('ticket_cierre');
        });
    }

    public function down(): void
    {
        Schema::table('configuracion_negocio', function (Blueprint $table) {
            $table->dropColumn('imprimir_cierre_activo');
        });
    }
};
