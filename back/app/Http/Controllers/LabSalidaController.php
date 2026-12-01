<?php

namespace App\Http\Controllers;

use App\Exports\LabSalidasExport;
use App\Models\LabCompraDetalle;
use App\Models\LabSalida;
use App\Models\Reactivo;
use App\Services\StockLaboratorio;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Salidas manuales de laboratorio (docs/ANALISIS_COMPRAS_LABORATORIO.md §8, Fase 3):
 * bajas (vencimiento, daño, pérdida) y salidas por uso (insumos, repetición,
 * control de calidad, calibración), por lote. Con LAB_COMPRAS_HABILITADO=false
 * todos los endpoints responden 404.
 */
class LabSalidaController extends Controller
{
    private const VER = ['Ver Inventario Laboratorio', 'Registrar Salidas Laboratorio', 'Anular Salidas Laboratorio'];

    private const RELACIONES = ['user:id,name', 'anuladoPor:id,name'];

    public function index(Request $request)
    {
        $this->habilitado();
        $this->req($request, self::VER);

        $query = LabSalida::with([...self::RELACIONES, 'detalles.reactivo:id,nombre,unidad'])
            ->orderByDesc('fecha_hora')->orderByDesc('id');
        self::aplicarFiltros($query, $request->all());

        // Costo = Σ cantidad × costo unitario del lote, por tipo, de las salidas activas.
        $costos = DB::table('lab_salida_detalles')
            ->join('lab_salidas', 'lab_salidas.id', '=', 'lab_salida_detalles.lab_salida_id')
            ->whereIn('lab_salidas.id', self::aplicarFiltros(LabSalida::query(), $request->except('estado'))->select('id'))
            ->where('lab_salidas.estado', 'ACTIVO')
            ->groupBy('lab_salidas.tipo')
            ->selectRaw('lab_salidas.tipo, SUM(lab_salida_detalles.cantidad * lab_salida_detalles.costo_unitario) as costo')
            ->pluck('costo', 'tipo');
        $conteo = self::aplicarFiltros(LabSalida::query(), $request->except('estado'));

        return response()->json([
            'resumen' => [
                'costo_bajas' => round((float) ($costos['BAJA'] ?? 0), 2),
                'costo_uso' => round((float) ($costos['USO'] ?? 0), 2),
                'cantidad' => (clone $conteo)->count(),
                'anuladas' => (clone $conteo)->where('estado', 'ANULADO')->count(),
            ],
            'salidas' => $query->paginate((int) $request->input('per_page', 15)),
        ]);
    }

    /** Tipos, motivos y los reactivos o insumos que tienen saldo en algún lote. */
    public function formData(Request $request)
    {
        $this->habilitado();
        $this->req($request, self::VER);

        $conSaldo = DB::query()->fromSub(StockLaboratorio::lotesQuery()->reorder(), 'lotes')
            ->where('saldo', '>', 0)->distinct()->pluck('reactivo_id');

        return response()->json([
            'tipos' => collect(LabSalida::TIPOS)->map(fn ($tipo) => ['value' => $tipo, 'label' => LabSalida::ETIQUETAS[$tipo]]),
            'motivos' => LabSalida::MOTIVOS,
            'reactivos' => Reactivo::withTrashed()->orderBy('nombre')->get(['id', 'codigo', 'nombre', 'unidad', 'tipo'])
                ->map(fn ($reactivo) => [...$reactivo->toArray(), 'con_saldo' => $conSaldo->contains($reactivo->id)]),
        ]);
    }

    /**
     * Lotes del reactivo con saldo, en orden FEFO (el primero es el sugerido).
     * `vencido` respecto del día de `fecha` (por defecto hoy): un lote vencido
     * se puede dar de baja pero no usar en una salida por uso.
     */
    public function lotes(Request $request)
    {
        $this->habilitado();
        $this->req($request, self::VER);
        $datos = $request->validate(['reactivo_id' => 'required|integer', 'fecha' => 'nullable|date']);
        $dia = Carbon::parse($datos['fecha'] ?? now())->toDateString();

        return response()->json(StockLaboratorio::lotesQuery((int) $datos['reactivo_id'])
            ->whereRaw(StockLaboratorio::saldoSql().' > 0')
            ->get()
            ->map(fn ($lote) => [
                'id' => (int) $lote->id,
                'lote' => $lote->lote,
                'fecha_vencimiento' => $lote->fecha_vencimiento,
                'vencido' => $lote->fecha_vencimiento !== null && $lote->fecha_vencimiento < $dia,
                'saldo' => round((float) $lote->saldo, 4),
                'costo_unitario' => (float) $lote->costo_unitario,
                'presentacion' => $lote->presentacion,
                'lab_compra_id' => (int) $lote->lab_compra_id,
                'compra_fecha_hora' => $lote->compra_fecha_hora,
                'es_apertura' => (bool) $lote->es_apertura,
            ]));
    }

    public function show(Request $request, $id)
    {
        $this->habilitado();
        $this->req($request, self::VER);

        return response()->json(LabSalida::with([...self::RELACIONES, 'detalles.reactivo:id,codigo,nombre,unidad,tipo',
            'detalles.lote:id,lab_compra_id,lote,fecha_vencimiento,presentacion'])->findOrFail($id));
    }

    public function store(Request $request)
    {
        $this->habilitado();
        $this->req($request, 'Registrar Salidas Laboratorio');

        $datos = $request->validate([
            'tipo' => ['required', Rule::in(LabSalida::TIPOS)],
            'motivo' => ['required', 'string', Rule::in(LabSalida::MOTIVOS[$request->input('tipo')] ?? [])],
            'observacion' => ['nullable', 'string', 'max:500'],
            'fecha_hora' => ['required', 'date', 'before_or_equal:'.now()->addMinutes(5)->format('Y-m-d H:i:s')],
            'detalles' => ['required', 'array', 'min:1'],
            'detalles.*.lab_compra_detalle_id' => ['required', 'integer'],
            'detalles.*.cantidad' => ['required', 'numeric', 'gt:0', 'max:9999999999'],
        ], [
            'motivo.required' => 'Indique el motivo.',
            'motivo.in' => 'El motivo no corresponde al tipo de salida.',
            'fecha_hora.before_or_equal' => 'La fecha y hora de la salida no puede ser futura.',
            'detalles.required' => 'Agregue al menos un lote.',
            'detalles.*.cantidad.gt' => 'La cantidad debe ser mayor que 0.',
        ]);
        $fecha = Carbon::parse($datos['fecha_hora']);
        $pedido = collect($datos['detalles'])->groupBy('lab_compra_detalle_id')
            ->map(fn ($lineas) => round($lineas->sum(fn ($linea) => (float) $linea['cantidad']), 4));

        return DB::transaction(function () use ($request, $datos, $fecha, $pedido) {
            // Bloqueo de los lotes: una salida, un consumo o una anulación simultáneos esperan.
            LabCompraDetalle::whereIn('id', $pedido->keys())->lockForUpdate()->get();
            $lotes = StockLaboratorio::lotesQuery()->whereIn('lab_compra_detalles.id', $pedido->keys())->get()->keyBy('id');
            $nombres = Reactivo::withTrashed()->whereIn('id', $lotes->pluck('reactivo_id'))->pluck('nombre', 'id');
            $describir = fn ($lote) => ($nombres[$lote->reactivo_id] ?? 'REACTIVO').' (lote '.($lote->lote ?: 'SIN LOTE').')';

            $errores = [];
            foreach ($pedido as $loteId => $cantidad) {
                $lote = $lotes->get($loteId);
                if (! $lote) {
                    $errores[] = "El lote #$loteId no está disponible: su compra fue anulada o eliminada.";

                    continue;
                }
                $saldo = round((float) $lote->saldo, 4);
                if ($cantidad > $saldo) {
                    $errores[] = $describir($lote).': la cantidad ('.self::numero($cantidad).') supera el saldo ('.self::numero($saldo).').';
                }
                if ($datos['tipo'] === 'USO' && $lote->fecha_vencimiento && $lote->fecha_vencimiento < $fecha->toDateString()) {
                    $errores[] = $describir($lote).' venció el '.Carbon::parse($lote->fecha_vencimiento)->format('d/m/Y')
                        .': no se puede usar; corresponde darlo de baja.';
                }
                if ($fecha->lt(Carbon::parse($lote->compra_fecha_hora))) {
                    $errores[] = $describir($lote).': la salida no puede ser anterior al ingreso del lote ('
                        .Carbon::parse($lote->compra_fecha_hora)->format('d/m/Y H:i').').';
                }
            }
            if ($errores) {
                throw ValidationException::withMessages(['detalles' => $errores]);
            }

            $salida = LabSalida::create([
                'tipo' => $datos['tipo'],
                'motivo' => $datos['motivo'],
                'observacion' => filled($datos['observacion'] ?? null) ? mb_strtoupper(trim($datos['observacion'])) : null,
                'user_id' => $request->user()->id,
                'fecha_hora' => $datos['fecha_hora'],
                'estado' => 'ACTIVO',
            ]);
            foreach ($datos['detalles'] as $linea) {
                $lote = $lotes[$linea['lab_compra_detalle_id']];
                $salida->detalles()->create([
                    'lab_compra_detalle_id' => $lote->id,
                    'reactivo_id' => $lote->reactivo_id,
                    'cantidad' => $linea['cantidad'],
                    'costo_unitario' => $lote->costo_unitario,
                ]);
            }

            return response()->json($salida->load([...self::RELACIONES, 'detalles.reactivo:id,codigo,nombre,unidad,tipo',
                'detalles.lote:id,lab_compra_id,lote,fecha_vencimiento,presentacion']), 201);
        });
    }

    /** Anula la salida con motivo: sus cantidades vuelven al saldo de los lotes. */
    public function destroy(Request $request, $id)
    {
        $this->habilitado();
        $this->req($request, 'Anular Salidas Laboratorio');
        $datos = $request->validate(['motivo' => 'required|string|max:255'], ['motivo.required' => 'Indique el motivo de la anulación.']);

        return DB::transaction(function () use ($request, $id, $datos) {
            $salida = LabSalida::lockForUpdate()->findOrFail($id);
            abort_if($salida->estado === 'ANULADO', 422, 'La salida ya se encuentra anulada.');
            $salida->update([
                'estado' => 'ANULADO',
                'anulado_en' => now(),
                'anulado_por_id' => $request->user()->id,
                'motivo_anulacion' => mb_strtoupper(trim($datos['motivo'])),
            ]);

            return response()->json(['message' => 'Salida anulada']);
        });
    }

    public function exportExcel(Request $request)
    {
        $this->habilitado();
        $this->req($request, self::VER);

        return Excel::download(
            new LabSalidasExport($request->only(['fecha_inicio', 'fecha_fin', 'tipo', 'motivo', 'reactivo_id', 'estado'])),
            'salidas_laboratorio_'.now()->format('Ymd_His').'.xlsx'
        );
    }

    // ── Helpers ───────────────────────────────────────────────────

    public static function aplicarFiltros($query, array $filtros)
    {
        if (! empty($filtros['fecha_inicio'])) {
            $query->whereDate('fecha_hora', '>=', $filtros['fecha_inicio']);
        }
        if (! empty($filtros['fecha_fin'])) {
            $query->whereDate('fecha_hora', '<=', $filtros['fecha_fin']);
        }
        if (! empty($filtros['tipo'])) {
            $query->where('tipo', $filtros['tipo']);
        }
        if (! empty($filtros['motivo'])) {
            $query->where('motivo', $filtros['motivo']);
        }
        if (! empty($filtros['estado'])) {
            $query->where('estado', $filtros['estado']);
        }
        if (! empty($filtros['reactivo_id'])) {
            $query->whereHas('detalles', fn ($detalle) => $detalle->where('reactivo_id', $filtros['reactivo_id']));
        }

        return $query;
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
