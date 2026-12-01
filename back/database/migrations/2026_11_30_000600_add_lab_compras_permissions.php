<?php

use App\Models\User;
use App\Support\Permisos;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/*
 * DATOS aditiva (permisos). Permisos de compras e inventario de laboratorio,
 * con el mecanismo de los permisos anteriores (p. ej. 2026_11_18_000300):
 *  - solo inserta (firstOrCreate): un permiso que ya exista no se modifica;
 *  - es idempotente: volver a ejecutarla no duplica nada;
 *  - no toca otros permisos ni roles; solo agrega estos 6 al usuario admin
 *    (givePermissionTo no quita ni duplica los que ya tiene);
 *  - down() quita solo estos 6 (y sus asignaciones).
 */
return new class extends Migration
{
    private const PERMISOS = [
        'Ver Compras Laboratorio', 'Crear Compras Laboratorio', 'Anular Compras Laboratorio',
        'Ver Inventario Laboratorio', 'Registrar Salidas Laboratorio', 'Anular Salidas Laboratorio',
    ];

    public function up(): void
    {
        foreach (self::PERMISOS as $permiso) {
            Permission::firstOrCreate(
                ['name' => $permiso, 'guard_name' => 'web'],
                ['modulo' => 'Laboratorio', 'descripcion' => Permisos::descripcionDe($permiso)],
            );
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        User::where('username', 'admin')->first()?->givePermissionTo(self::PERMISOS);
    }

    public function down(): void
    {
        Permission::whereIn('name', self::PERMISOS)->where('guard_name', 'web')->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
