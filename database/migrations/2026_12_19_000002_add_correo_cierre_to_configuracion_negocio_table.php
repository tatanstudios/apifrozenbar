<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Ticket de cierre por correo: al cerrar el turno se envía a los correos de la lista
     * (si está encendido en Caja y turno), con sus propias secciones (independientes del
     * ticket impreso). Lo configuran el administrador y el mesero («caja.correo_cierre»).
     */
    public function up(): void
    {
        Schema::table('configuracion_negocio', function (Blueprint $table) {
            $table->boolean('correo_cierre_activo')->default(false)->after('ticket_cierre');
            $table->json('correo_cierre_destinos')->nullable()->after('correo_cierre_activo');
            $table->json('correo_cierre_secciones')->nullable()->after('correo_cierre_destinos');
        });

        $permiso = Permission::firstOrCreate(['name' => 'caja.correo_cierre', 'guard_name' => 'api'],
            ['description' => 'Configurar el envío del cierre por correo']);
        Role::where('guard_name', 'api')->where('name', 'mesero')->first()?->givePermissionTo($permiso);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::table('configuracion_negocio', function (Blueprint $table) {
            $table->dropColumn(['correo_cierre_activo', 'correo_cierre_destinos', 'correo_cierre_secciones']);
        });
        Permission::where('name', 'caja.correo_cierre')->where('guard_name', 'api')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
