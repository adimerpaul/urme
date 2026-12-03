<?php

namespace App\Http\Controllers;

use App\Exports\LabReporteExport;
use App\Models\Reactivo;
use App\Services\AlertasLaboratorio;
use App\Services\ReportesLaboratorio;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Reportes y alertas del inventario de laboratorio (Fase 5). Cada reporte se
 * entrega en pantalla (JSON), PDF o Excel con el mismo contenido
 * (formato común de ReportesLaboratorio). Con LAB_COMPRAS_HABILITADO=false responden 404.
 */
class LabReporteController extends Controller
{
    private const REPORTES = ['inventario', 'consumo', 'compras', 'salidas', 'kardex'];

    public function reporte(Request $request, string $reporte)
    {
        $this->habilitado();
        abort_unless(in_array($reporte, self::REPORTES, true), 404);
        $this->req($request, $reporte === 'kardex' ? ['Ver Reactivos', 'Ver Inventario Laboratorio'] : 'Ver Inventario Laboratorio');

        $rango = ['desde' => 'required|date_format:Y-m-d', 'hasta' => 'required|date_format:Y-m-d|after_or_equal:desde'];
        $datos = $request->validate(match ($reporte) {
            'inventario' => ['fecha' => 'required|date_format:Y-m-d'],
            'kardex' => $rango + ['reactivo_id' => 'required|integer'],
            'compras' => $rango + ['proveedor_id' => 'nullable|integer'],
            default => $rango,
        } + ['formato' => 'nullable|in:json,pdf,excel']);

        $contenido = match ($reporte) {
            'inventario' => ReportesLaboratorio::inventario($datos['fecha']),
            'consumo' => ReportesLaboratorio::consumo($datos['desde'], $datos['hasta']),
            'compras' => ReportesLaboratorio::compras($datos['desde'], $datos['hasta'], isset($datos['proveedor_id']) ? (int) $datos['proveedor_id'] : null),
            'salidas' => ReportesLaboratorio::salidas($datos['desde'], $datos['hasta']),
            'kardex' => ReportesLaboratorio::kardex(Reactivo::withTrashed()->findOrFail($datos['reactivo_id']), $datos['desde'], $datos['hasta']),
        };
        $archivo = 'laboratorio_'.$reporte.'_'.($datos['fecha'] ?? $datos['desde'].'_'.$datos['hasta']);

        return match ($datos['formato'] ?? 'json') {
            'pdf' => $this->pdf($contenido, $archivo),
            'excel' => Excel::download(new LabReporteExport($contenido), $archivo.'.xlsx'),
            default => response()->json($contenido),
        };
    }

    public function alertas(Request $request)
    {
        $this->habilitado();
        $this->req($request, 'Ver Inventario Laboratorio');
        $request->validate(['dias' => 'nullable|integer|min:1|max:365']);
        $dias = (int) $request->input('dias', 30) ?: 30;

        return response()->json(AlertasLaboratorio::todas($dias));
    }

    private function pdf(array $contenido, string $archivo)
    {
        $pdf = Pdf::loadView('reportes.laboratorio-inventario', $contenido)->setPaper('letter', $contenido['orientacion'] ?? 'portrait');
        $pdf->render();
        $canvas = $pdf->getDomPDF()->getCanvas();
        $font = $pdf->getDomPDF()->getFontMetrics()->getFont('DejaVu Sans', 'normal');
        $canvas->page_text($canvas->get_width() - 110, $canvas->get_height() - 22, 'Página {PAGE_NUM} / {PAGE_COUNT}', $font, 7);

        return $pdf->stream($archivo.'.pdf');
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
