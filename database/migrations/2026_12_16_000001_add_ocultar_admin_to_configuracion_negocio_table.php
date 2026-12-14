<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Opciones de la tablet que el administrador eligió no ver (botones del menú de inicio y
 * secciones de Ajustes). Lista de claves (['ajustes.menu', 'inicio.produccion']); null = ve todo.
 * Los demás roles no cambian: siguen con sus permisos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('configuracion_negocio', function (Blueprint $table) {
            $table->json('ocultar_admin')->nullable()->after('orden_menu');
        });
    }

    public function down(): void
    {
        Schema::table('configuracion_negocio', function (Blueprint $table) {
            $table->dropColumn('ocultar_admin');
        });
    }
};
