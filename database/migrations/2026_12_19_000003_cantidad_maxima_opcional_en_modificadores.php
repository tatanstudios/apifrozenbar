<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * El máximo de cada opción pasa a ser opcional: vacío (null) = se repite hasta el máximo
     * del bloque (si el bloque no tiene tope, una vez). Lo que ya tenía número se queda igual.
     */
    public function up(): void
    {
        Schema::table('modificadores', function (Blueprint $table) {
            $table->unsignedTinyInteger('cantidad_maxima')->nullable()->default(null)->change();
        });
    }

    public function down(): void
    {
        \Illuminate\Support\Facades\DB::table('modificadores')->whereNull('cantidad_maxima')->update(['cantidad_maxima' => 1]);
        Schema::table('modificadores', function (Blueprint $table) {
            $table->unsignedTinyInteger('cantidad_maxima')->default(1)->change();
        });
    }
};
