<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * El mesero anula ventas, gastos, abonos, comandas y productos enviados sin pedir el PIN del
     * administrador: recibe «pos.anular». Se puede quitar de nuevo en Roles y permisos.
     */
    public function up(): void
    {
        $permiso = Permission::firstOrCreate(['name' => 'pos.anular', 'guard_name' => 'api'], ['description' => 'Anular ventas']);
        Role::where('guard_name', 'api')->where('name', 'mesero')->first()?->givePermissionTo($permiso);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Role::where('guard_name', 'api')->where('name', 'mesero')->first()?->revokePermissionTo('pos.anular');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
