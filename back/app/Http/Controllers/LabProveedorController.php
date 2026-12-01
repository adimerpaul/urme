<?php

namespace App\Http\Controllers;

use App\Models\Proveedor;
use Illuminate\Http\Request;

/**
 * Proveedores para las compras de laboratorio. La tabla `proveedores` es la
 * misma de farmacia, pero estos endpoints usan los permisos de laboratorio:
 * ProveedorController y la pantalla de proveedores de farmacia no cambian.
 * Con LAB_COMPRAS_HABILITADO=false responden 404.
 */
class LabProveedorController extends Controller
{
    /** Proveedores activos, para el selector de la compra. */
    public function index(Request $request)
    {
        $this->habilitado();
        $this->req($request, ['Ver Compras Laboratorio', 'Crear Compras Laboratorio']);

        return response()->json(Proveedor::where('estado', 'ACTIVO')->orderBy('nombre')->get(['id', 'nombre', 'nit']));
    }

    /** Alta rápida desde la compra de laboratorio (agrega un proveedor a la tabla compartida). */
    public function store(Request $request)
    {
        $this->habilitado();
        $this->req($request, 'Crear Compras Laboratorio');
        $datos = $request->validate([
            'nombre' => 'required|string|max:255',
            'nit' => 'nullable|string|max:50',
            'telefono' => 'nullable|string|max:50',
        ]);

        $proveedor = Proveedor::create([
            'nombre' => mb_strtoupper(trim($datos['nombre'])),
            'nit' => filled($datos['nit'] ?? null) ? trim($datos['nit']) : null,
            'telefono' => filled($datos['telefono'] ?? null) ? trim($datos['telefono']) : null,
            'estado' => 'ACTIVO',
        ]);

        return response()->json($proveedor->only(['id', 'nombre', 'nit']), 201);
    }

    private function habilitado(): void
    {
        abort_unless(config('laboratorio.compras_habilitado'), 404);
    }

    private function req(Request $request, string|array $permission): void
    {
        foreach ((array) $permission as $p) {
            if ($request->user()->hasPermissionTo($p)) {
                return;
            }
        }
        abort(403, 'No tiene permiso para realizar esta acción');
    }
}
