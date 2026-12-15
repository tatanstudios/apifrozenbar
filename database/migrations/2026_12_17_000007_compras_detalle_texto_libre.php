<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Compras escritas a mano (producto, cantidad y precio): la línea lleva su descripción
     * y no un producto del catálogo, y no mueve inventario. Las compras viejas no cambian.
     */
    public function up(): void
    {
        Schema::table('compras_detalle', function (Blueprint $table) {
            $table->string('descripcion', 150)->nullable()->after('producto_id');
            $table->unsignedBigInteger('producto_id')->nullable()->change();
            $table->unsignedBigInteger('unidad_medida_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('compras_detalle', function (Blueprint $table) {
            $table->dropColumn('descripcion');
        });
    }
};
