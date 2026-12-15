<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Caja asignada al usuario (Usuarios › Editar). Si tiene una, solo puede abrir turno,
     * vender y mover dinero en esa caja. Sin caja asignada usa la del dispositivo, como antes.
     */
    public function up(): void
    {
        Schema::table('administradores', function (Blueprint $table) {
            $table->foreignId('caja_id')->nullable()->after('estado')->constrained('cajas')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('administradores', function (Blueprint $table) {
            $table->dropConstrainedForeignId('caja_id');
        });
    }
};
