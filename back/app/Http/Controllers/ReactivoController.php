<?php

namespace App\Http\Controllers;

use App\Models\Producto;
use App\Models\Reactivo;
use App\Services\StockLaboratorio;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReactivoController extends Controller
{
    public function index(Request $request)
    {
        $this->authorizeAny($request, 'Ver Reactivos');
        $query = Reactivo::with('servicios.producto:id,codigo,nombre')->latest('id');
        if ($q = trim((string) $request->input('q'))) {
            $query->where(fn ($sub) => $sub->where('nombre', 'like', "%{$q}%")->orWhere('codigo', 'like', "%{$q}%"));
        }
        if (! self::inventarioHabilitado()) {
            return response()->json($query->paginate(min((int) $request->input('per_page', 15), 100)));
        }

        // Con el inventario de laboratorio: tipo, stock calculado, próximo vencimiento y estado del stock.
        if (in_array($request->input('tipo'), Reactivo::TIPOS, true)) {
            $query->where('tipo', $request->input('tipo'));
        }
        $pagina = $query->paginate(min((int) $request->input('per_page', 15), 100));
        $ids = $pagina->getCollection()->pluck('id')->all();
        $stock = StockLaboratorio::stockPorReactivo($ids);
        $vence = StockLaboratorio::proximoVencimientoPorReactivo($ids);
        $pagina->getCollection()->each(function (Reactivo $reactivo) use ($stock, $vence) {
            $calculado = $stock->has($reactivo->id) ? $stock[$reactivo->id] : null;
            $reactivo->setAttribute('stock', $calculado ?? 0.0);
            $reactivo->setAttribute('tiene_inventario', $calculado !== null);
            $reactivo->setAttribute('proximo_vencimiento', $vence[$reactivo->id] ?? null);
            $reactivo->setAttribute('estado_stock', StockLaboratorio::estadoStock($calculado, (float) $reactivo->stock_minimo));
        });

        return response()->json($pagina);
    }

    private static function inventarioHabilitado(): bool
    {
        return (bool) config('laboratorio.compras_habilitado');
    }

    public function formData(Request $request)
    {
        $this->authorizeAny($request, ['Ver Reactivos', 'Crear Reactivos', 'Editar Reactivos']);

        return response()->json(['servicios' => Producto::whereHas('tipoProducto', fn ($q) => $q->where('es_laboratorio', true))
            ->where('es_perfil', false)
            ->orderBy('nombre')->get(['id', 'codigo', 'nombre'])]);
    }

    public function show(Request $request, Reactivo $reactivo)
    {
        $this->authorizeAny($request, 'Ver Reactivos');

        return response()->json($reactivo->load('servicios.producto:id,codigo,nombre'));
    }

    public function store(Request $request)
    {
        $this->authorizeAny($request, 'Crear Reactivos');
        $reactivo = DB::transaction(function () use ($request) {
            [$datos, $servicios] = $this->validated($request);
            $reactivo = Reactivo::create($datos);
            $this->syncServicios($reactivo, $servicios);

            return $reactivo;
        });

        return response()->json($reactivo->load('servicios.producto:id,codigo,nombre'), 201);
    }

    public function update(Request $request, Reactivo $reactivo)
    {
        $this->authorizeAny($request, 'Editar Reactivos');
        DB::transaction(function () use ($request, $reactivo) {
            [$datos, $servicios] = $this->validated($request);
            $reactivo->update($datos);
            $reactivo->servicios()->delete();
            $this->syncServicios($reactivo, $servicios);
        });

        return response()->json($reactivo->fresh()->load('servicios.producto:id,codigo,nombre'));
    }

    public function destroy(Request $request, Reactivo $reactivo)
    {
        $this->authorizeAny($request, 'Eliminar Reactivos');
        // Con el inventario de laboratorio, un reactivo con lotes o faltantes no se elimina (perdería su historial).
        abort_if(self::inventarioHabilitado() && StockLaboratorio::stockPorReactivo([$reactivo->id])->has($reactivo->id), 422,
            'El reactivo tiene inventario (lotes o consumos): no se puede eliminar. Márquelo como INACTIVO.');
        DB::transaction(function () use ($reactivo) {
            $reactivo->servicios()->delete();
            $reactivo->delete();
        });

        return response()->json(['message' => 'Reactivo eliminado']);
    }

    private function validated(Request $request): array
    {
        $reglas = [
            'codigo' => ['nullable', 'string', 'max:50'], 'nombre' => ['required', 'string', 'max:255'],
            'unidad' => ['required', 'string', 'max:30'], 'stock_actual' => ['required', 'numeric', 'min:0'],
            'stock_minimo' => ['required', 'numeric', 'min:0'], 'estado' => ['required', 'in:ACTIVO,INACTIVO'],
            'descripcion' => ['nullable', 'string', 'max:1000'], 'servicios' => ['array'],
            'servicios.*.producto_id' => ['required', 'integer', 'distinct', 'exists:productos,id'],
            'servicios.*.cantidad' => ['required', 'numeric', 'gt:0'],
        ];
        if (self::inventarioHabilitado()) {
            // stock_actual queda como dato histórico: ya no se edita (el stock es el calculado).
            unset($reglas['stock_actual']);
            $reglas['tipo'] = ['required', 'in:'.implode(',', Reactivo::TIPOS)];
        }
        $data = $request->validate($reglas);
        if (($data['tipo'] ?? null) === 'INSUMO' && ! empty($data['servicios'])) {
            throw ValidationException::withMessages(['servicios' => 'Un insumo no se vincula a exámenes: quite los servicios o cámbielo a REACTIVO.']);
        }

        // El consumo se configura en los exámenes: un perfil no tiene reactivos propios.
        $perfiles = Producto::whereIn('id', collect($data['servicios'] ?? [])->pluck('producto_id'))
            ->where('es_perfil', true)->pluck('nombre');
        if ($perfiles->isNotEmpty()) {
            throw ValidationException::withMessages([
                'servicios' => 'Un perfil no tiene reactivos propios: '.$perfiles->implode(', ')
                    .'. Configure el reactivo en sus exámenes.',
            ]);
        }

        return [collect($data)->except('servicios')->all(), $data['servicios'] ?? []];
    }

    private function syncServicios(Reactivo $reactivo, array $servicios): void
    {
        foreach ($servicios as $servicio) {
            $reactivo->servicios()->create($servicio);
        }
    }

    private function authorizeAny(Request $request, string|array $permissions): void
    {
        foreach ((array) $permissions as $permission) {
            if ($request->user()->hasPermissionTo($permission)) {
                return;
            }
        }
        abort(403, 'No tiene permiso para realizar esta acción');
    }
}
