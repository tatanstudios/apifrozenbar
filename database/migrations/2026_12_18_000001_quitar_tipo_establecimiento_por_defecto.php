<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * El ticket solo muestra el tipo de establecimiento si se configuró. La columna traía
     * «Sucursal / Agencia» por defecto (nadie lo escribió): se quita el defecto y ese valor.
     */
    public function up(): void
    {
        Schema::table('configuracion_negocio', function (Blueprint $table) {
            $table->string('tipo_establecimiento', 100)->nullable()->default(null)->change();
        });
        DB::table('configuracion_negocio')->where('tipo_establecimiento', 'Sucursal / Agencia')->update(['tipo_establecimiento' => null]);
    }

    public function down(): void
    {
        Schema::table('configuracion_negocio', function (Blueprint $table) {
            $table->string('tipo_establecimiento', 100)->nullable()->default('Sucursal / Agencia')->change();
        });
    }
};
