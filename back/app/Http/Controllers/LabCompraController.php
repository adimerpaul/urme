<?php

namespace App\Http\Controllers;

use App\Exports\LabCompraDetalleExport;
use App\Exports\LabComprasExport;
use App\Models\LabCompra;
use App\Models\LabCompraDetalle;
use App\Models\Reactivo;
use App\Services\StockLaboratorio;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Compras de laboratorio (docs/ANALISIS_COMPRAS_LABORATORIO.md §8, Fase 2).
 * Independiente de CompraController (farmacia). Con LAB_COMPRAS_HABILITADO=false
 * todos los endpoints responden 404.
 */
class LabCompraController extends Controller
{
    public const TIPOS_PAGO = ['EFECTIVO', 'TRANSFERENCIA', 'TARJETA', 'CREDITO'];

    private const RELACIONES = ['proveedor:id,nombre', 'user:id,name', 'anuladoPor:id,name'];

    public function index(Request $request)
    {
        $this->habilitado();
        $this->req($request, 'Ver Compras Laboratorio');

        $query = LabCompra::with(self::RELACIONES)->withCount('detalles')->orderByDesc('fecha_hora')->orderByDesc('id');
        self::aplicarFiltros($query, $request->all());

        $resumen = LabCompra::query();
        self::aplicarFiltros($resumen, $request->except('estado'));

        return response()->json([
            'resumen' => [
                'total_compras' => (clone $resumen)->where('estado', 'ACTIVO')->sum('total'),
                'total_anuladas' => (clone $resumen)->where('estado', 'ANULADO')->sum('total'),
                'cantidad' => (clone $resumen)->count(),
            ],
            'compras' => $query->paginate((int) $request->input('per_page', 15)),
        ]);
    }

    /** Reactivos e insumos activos para las líneas, con su stock calculado y si ya tienen lotes. */
    public function formData(Request $request)
    {
        $this->habilitado();
        $this->req($request, ['Crear Compras Laboratorio', 'Ver Compras Laboratorio']);

        $reactivos = Reactivo::where('estado', 'ACTIVO')->orderBy('nombre')
            ->get(['id', 'codigo', 'nombre', 'unidad', 'tipo', 'stock_actual']);
        $conLotes = StockLaboratorio::reactivosConLotes($reactivos->pluck('id')->all());
        $stock = StockLaboratorio::stockPorReactivo($reactivos->pluck('id')->all());

        return response()->json([
            'reactivos' => $reactivos->map(fn ($reactivo) => [
                ...$reactivo->toArray(),
                'tiene_lotes' => in_array($reactivo->id, $conLotes, true),
                'stock' => $stock->get($reactivo->id, 0.0),
            ]),
            'tipos_pago' => self::TIPOS_PAGO,
        ]);
    }

    public function show(Request $request, $id)
    {
        $this->habilitado();
        $this->req($request, 'Ver Compras Laboratorio');

        $compra = LabCompra::with([...self::RELACIONES, 'detalles.reactivo:id,codigo,nombre,unidad,tipo',
            // Bajas y salidas por uso de cada lote (Fase 3), activas y anuladas.
            'detalles.salidaDetalles' => fn ($query) => $query->whereHas('salida')->orderBy('id'),
            'detalles.salidaDetalles.salida:id,tipo,motivo,fecha_hora,estado'])->findOrFail($id);
        $movimientos = LabCompraDetalle::query()
            ->where('lab_compra_id', $compra->id)
            ->select('id')
            ->selectRaw(StockLaboratorio::consumidoSql().' as consumido')
            ->selectRaw(StockLaboratorio::salidoSql().' as salido')
            ->get()->keyBy('id');
        $compra->detalles->each(function (LabCompraDetalle $detalle) use ($compra, $movimientos) {
            $consumido = round((float) $movimientos[$detalle->id]->consumido, 4);
            $salido = round((float) $movimientos[$detalle->id]->salido, 4);
            $detalle->setAttribute('consumido', $consumido);
            $detalle->setAttribute('salido', $salido);
            // Una compra anulada no aporta saldo (StockLaboratorio).
            $detalle->setAttribute('saldo', $compra->estado === 'ACTIVO' ? round((float) $detalle->cantidad - $consumido - $salido, 4) : 0.0);
        });

        return response()->json($compra);
    }

    public function store(Request $request)
    {
        return $this->registrar($request, false);
    }

    /**
     * Compra de apertura: el inventario inicial (conteo físico) de reactivos que
     * todavía no tienen lotes. Su fecha y hora es el corte de consumo del reactivo.
     */
    public function apertura(Request $request)
    {
        return $this->registrar($request, true);
    }

    /** Anula la compra solo si ninguno de sus lotes tiene consumos ni salidas activas. */
    public function destroy(Request $request, $id)
    {
        $this->habilitado();
        $this->req($request, 'Anular Compras Laboratorio');
        $datos = $request->validate(['motivo' => 'required|string|max:255'], ['motivo.required' => 'Indique el motivo de la anulación.']);

        return DB::transaction(function () use ($request, $id, $datos) {
            $compra = LabCompra::lockForUpdate()->findOrFail($id);
            abort_if($compra->estado === 'ANULADO', 422, 'La compra ya se encuentra anulada.');

            // Se bloquean los lotes para que no entre un consumo mientras se anula.
            LabCompraDetalle::where('lab_compra_id', $compra->id)->lockForUpdate()->get();
            $conMovimientos = StockLaboratorio::lotesConMovimientos($compra->id);
            if ($conMovimientos->isNotEmpty()) {
                $nombres = Reactivo::withTrashed()->whereIn('id', $conMovimientos->pluck('reactivo_id'))->pluck('nombre', 'id');
                $detalle = $conMovimientos->map(fn ($lote) => sprintf('%s (lote %s): consumido %s, salidas %s',
                    $nombres[$lote->reactivo_id] ?? 'REACTIVO', $lote->lote ?: 'SIN LOTE',
                    self::numero($lote->consumido), self::numero($lote->salido)))->implode('; ');
                abort(422, 'No se puede anular: hay lotes con consumos, salidas o bajas. '.$detalle);
            }

            $compra->update([
                'estado' => 'ANULADO',
                'anulado_en' => now(),
                'anulado_por_id' => $request->user()->id,
                'motivo_anulacion' => mb_strtoupper(trim($datos['motivo'])),
            ]);

            return response()->json(['message' => 'Compra anulada']);
        });
    }

    public function exportExcel(Request $request)
    {
        $this->habilitado();
        $this->req($request, 'Ver Compras Laboratorio');

        return Excel::download(
            new LabComprasExport($request->only(['fecha_inicio', 'fecha_fin', 'proveedor_id', 'user_id', 'estado', 'es_apertura'])),
            'compras_laboratorio_'.now()->format('Ymd_His').'.xlsx'
        );
    }

    public function exportDetalleExcel(Request $request, $id)
    {
        $this->habilitado();
        $this->req($request, 'Ver Compras Laboratorio');
        $compra = LabCompra::with([...self::RELACIONES, 'detalles.reactivo:id,codigo,nombre,unidad'])->findOrFail($id);

        return Excel::download(new LabCompraDetalleExport($compra), 'compra_laboratorio_'.$compra->id.'_'.now()->format('Ymd_His').'.xlsx');
    }

    // ── Helpers ───────────────────────────────────────────────────

    public static function aplicarFiltros($query, array $filtros): void
    {
        if (! empty($filtros['fecha_inicio'])) {
            $query->whereDate('fecha_hora', '>=', $filtros['fecha_inicio']);
        }
        if (! empty($filtros['fecha_fin'])) {
            $query->whereDate('fecha_hora', '<=', $filtros['fecha_fin']);
        }
        if (! empty($filtros['proveedor_id'])) {
            $query->where('proveedor_id', $filtros['proveedor_id']);
        }
        if (! empty($filtros['user_id'])) {
            $query->where('user_id', $filtros['user_id']);
        }
        if (! empty($filtros['estado'])) {
            $query->where('estado', $filtros['estado']);
        }
        if (isset($filtros['es_apertura']) && $filtros['es_apertura'] !== '' && $filtros['es_apertura'] !== null) {
            $query->where('es_apertura', filter_var($filtros['es_apertura'], FILTER_VALIDATE_BOOLEAN));
        }
    }

    private function registrar(Request $request, bool $apertura)
    {
        $this->habilitado();
        $this->req($request, 'Crear Compras Laboratorio');

        $datos = $request->validate([
            'proveedor_id' => [$apertura ? 'prohibited' : 'nullable', 'integer', 'exists:proveedores,id'],
            // Facturas atrasadas sí; fechas futuras no (unos minutos de margen por la hora del equipo).
            'fecha_hora' => ['required', 'date', 'before_or_equal:'.now()->addMinutes(5)->format('Y-m-d H:i:s')],
            'nro_factura' => [$apertura ? 'prohibited' : 'nullable', 'string', 'max:50'],
            'tipo_pago' => ['nullable', 'string', 'in:'.implode(',', self::TIPOS_PAGO)],
            'comentario' => ['nullable', 'string', 'max:500'],
            'detalles' => ['required', 'array', 'min:1'],
            'detalles.*.reactivo_id' => ['required', 'integer', 'exists:reactivos,id'],
            'detalles.*.presentacion' => ['required', 'string', 'max:100'],
            'detalles.*.cantidad_presentaciones' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'detalles.*.contenido_por_presentacion' => ['required', 'numeric', 'gt:0', 'max:9999999999'],
            'detalles.*.precio' => ['required', 'numeric', 'min:0', 'max:9999999999'],
            'detalles.*.lote' => ['nullable', 'string', 'max:100'],
            'detalles.*.fecha_vencimiento' => ['nullable', 'date'],
        ], [
            'fecha_hora.before_or_equal' => 'La fecha y hora de la compra no puede ser futura.',
            'proveedor_id.prohibited' => 'La compra de apertura no lleva proveedor.',
            'nro_factura.prohibited' => 'La compra de apertura no lleva factura.',
            'detalles.required' => 'Agregue al menos una línea.',
            'detalles.*.cantidad_presentaciones.gt' => 'La cantidad de presentaciones debe ser mayor que 0.',
            'detalles.*.contenido_por_presentacion.gt' => 'El contenido por presentación debe ser mayor que 0.',
        ]);

        $fechaCompra = Carbon::parse($datos['fecha_hora']);
        $errores = [];
        foreach ($datos['detalles'] as $i => $linea) {
            if (! empty($linea['fecha_vencimiento']) && Carbon::parse($linea['fecha_vencimiento'])->lt($fechaCompra->copy()->startOfDay())) {
                $errores["detalles.$i.fecha_vencimiento"] = 'El vencimiento no puede ser anterior a la fecha de la compra (línea '.($i + 1).').';
            }
        }
        if ($errores) {
            throw ValidationException::withMessages($errores);
        }

        $reactivoIds = collect($datos['detalles'])->pluck('reactivo_id')->map(fn ($id) => (int) $id)->unique()->values();

        return DB::transaction(function () use ($request, $datos, $apertura, $reactivoIds) {
            // Se bloquean los reactivos: dos aperturas simultáneas del mismo reactivo no pasan las dos.
            $reactivos = Reactivo::whereIn('id', $reactivoIds)->lockForUpdate()->get()->keyBy('id');
            abort_if($reactivos->count() !== $reactivoIds->count(), 422, 'Algún reactivo o insumo de la compra fue eliminado.');
            $inactivos = $reactivos->filter(fn ($reactivo) => $reactivo->estado !== 'ACTIVO');
            abort_if($inactivos->isNotEmpty(), 422, 'Solo se compran reactivos e insumos activos. Inactivos: '.$inactivos->pluck('nombre')->implode(', '));

            $conLotes = StockLaboratorio::reactivosConLotes($reactivoIds->all());
            if ($apertura) {
                $yaIniciados = $reactivos->only($conLotes);
                abort_if($yaIniciados->isNotEmpty(), 422,
                    'La apertura es solo para reactivos sin lotes. Ya tienen inventario: '.$yaIniciados->pluck('nombre')->implode(', '));
            } else {
                // Con stock registrado antes del inventario y sin lotes, primero va la apertura:
                // si no, ese stock inicial se perdería.
                $sinApertura = $reactivos->except($conLotes)->filter(fn ($reactivo) => (float) $reactivo->stock_actual > 0);
                abort_if($sinApertura->isNotEmpty(), 422,
                    'Primero cargue el inventario inicial (compra de apertura) de: '.$sinApertura->pluck('nombre')->implode(', '));

                // Lo comprado antes del conteo físico ya está en la apertura: se contaría dos veces.
                $fecha = Carbon::parse($datos['fecha_hora']);
                $anteriores = $reactivos->only($conLotes)
                    ->map(fn ($reactivo) => [$reactivo->nombre, StockLaboratorio::fechaApertura($reactivo->id)])
                    ->filter(fn ($par) => $par[1] && $fecha->lt($par[1]));
                abort_if($anteriores->isNotEmpty(), 422,
                    'La fecha es anterior a la apertura de '
                    .$anteriores->map(fn ($par) => $par[0].' ('.$par[1]->format('d/m/Y H:i').')')->implode(', ')
                    .': esa mercadería ya está incluida en el conteo inicial.');
            }

            $compra = LabCompra::create([
                'user_id' => $request->user()->id,
                'proveedor_id' => $apertura ? null : ($datos['proveedor_id'] ?? null),
                'fecha_hora' => $datos['fecha_hora'],
                'nro_factura' => $apertura ? null : (filled($datos['nro_factura'] ?? null) ? mb_strtoupper(trim($datos['nro_factura'])) : null),
                'tipo_pago' => $apertura ? 'EFECTIVO' : ($datos['tipo_pago'] ?? 'EFECTIVO'),
                'es_apertura' => $apertura,
                'comentario' => filled($datos['comentario'] ?? null)
                    ? mb_strtoupper(trim($datos['comentario']))
                    : ($apertura ? 'INVENTARIO INICIAL' : null),
                'estado' => 'ACTIVO',
                'total' => 0,
            ]);

            $total = 0;
            foreach ($datos['detalles'] as $linea) {
                // Cantidad, total y costo los calcula el servidor; no se aceptan del cliente.
                $calculo = StockLaboratorio::lineaDeCompra(
                    (float) $linea['cantidad_presentaciones'], (float) $linea['contenido_por_presentacion'], (float) $linea['precio']
                );
                $compra->detalles()->create([
                    'reactivo_id' => (int) $linea['reactivo_id'],
                    'presentacion' => mb_strtoupper(trim($linea['presentacion'])),
                    'cantidad_presentaciones' => $linea['cantidad_presentaciones'],
                    'contenido_por_presentacion' => $linea['contenido_por_presentacion'],
                    'cantidad' => $calculo['cantidad'],
                    'precio' => $linea['precio'],
                    'total' => $calculo['total'],
                    'costo_unitario' => $calculo['costo_unitario'],
                    'lote' => filled($linea['lote'] ?? null) ? mb_strtoupper(trim($linea['lote'])) : null,
                    'fecha_vencimiento' => $linea['fecha_vencimiento'] ?? null,
                ]);
                $total += $calculo['total'];
            }
            $compra->update(['total' => round($total, 2)]);

            return response()->json($compra->load([...self::RELACIONES, 'detalles.reactivo:id,codigo,nombre,unidad,tipo']), 201);
        });
    }

    private static function numero($valor): string
    {
        return rtrim(rtrim(number_format((float) $valor, 4, '.', ''), '0'), '.');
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
