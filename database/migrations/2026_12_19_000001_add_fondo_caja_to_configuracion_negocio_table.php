<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Fondo con el que se queda la caja al nivelar (botón «Nivelar fondo» en caja y cierre):
     * lo que pase de este monto se saca de la gaveta como egreso.
     */
    public function up(): void
    {
        Schema::table('configuracion_negocio', function (Blueprint $table) {
            $table->decimal('fondo_caja', 10, 2)->default(90)->after('aviso_cambio');
        });
    }

    public function down(): void
    {
        Schema::table('configuracion_negocio', function (Blueprint $table) {
            $table->dropColumn('fondo_caja');
        });
    }
};
