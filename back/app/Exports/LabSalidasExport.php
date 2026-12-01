<?php

namespace App\Exports;

use App\Http\Controllers\LabSalidaController;
use App\Models\LabSalida;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** Salidas de laboratorio con los filtros de la pantalla: una fila por lote, con su costo. */
class LabSalidasExport implements FromCollection, ShouldAutoSize, WithHeadings, WithStyles, WithTitle
{
    public function __construct(private readonly array $filtros = []) {}

    public function collection()
    {
        $query = LabSalida::with(['user:id,name', 'detalles.reactivo:id,codigo,nombre,unidad', 'detalles.lote:id,lote,fecha_vencimiento'])
            ->orderByDesc('fecha_hora')->orderByDesc('id');
        LabSalidaController::aplicarFiltros($query, $this->filtros);
        $reactivo = $this->filtros['reactivo_id'] ?? null;

        return $query->get()->flatMap(fn (LabSalida $salida) => $salida->detalles
            ->filter(fn ($detalle) => ! $reactivo || (int) $detalle->reactivo_id === (int) $reactivo)
            ->map(fn ($detalle) => [
                $salida->id,
                $salida->fecha_hora?->format('d/m/Y H:i'),
                LabSalida::ETIQUETAS[$salida->tipo] ?? $salida->tipo,
                $salida->motivo,
                $detalle->reactivo?->codigo ?? '',
                $detalle->reactivo?->nombre ?? '',
                $detalle->lote?->lote ?? '',
                $detalle->lote?->fecha_vencimiento?->format('d/m/Y') ?? '',
                (float) $detalle->cantidad,
                $detalle->reactivo?->unidad ?? '',
                (float) $detalle->costo_unitario,
                round((float) $detalle->cantidad * (float) $detalle->costo_unitario, 2),
                $salida->estado,
                $salida->user?->name ?? '',
                $salida->observacion ?? '',
                $salida->motivo_anulacion ?? '',
            ]));
    }

    public function headings(): array
    {
        return ['N.º', 'Fecha', 'Tipo', 'Motivo', 'Código', 'Reactivo / insumo', 'Lote', 'Vence', 'Cantidad', 'Unidad',
            'Costo unit. (Bs.)', 'Costo (Bs.)', 'Estado', 'Usuario', 'Observación', 'Motivo de anulación'];
    }

    public function title(): string
    {
        return 'Salidas de laboratorio';
    }

    public function styles(Worksheet $sheet): array
    {
        $ultima = $sheet->getHighestRow();
        $sheet->getStyle('A1:P1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1565C0']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'FFFFFF']]],
        ]);
        for ($fila = 2; $fila <= $ultima; $fila++) {
            $sheet->getStyle("A{$fila}:P{$fila}")->applyFromArray([
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $fila % 2 === 0 ? 'E3F2FD' : 'FFFFFF']],
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_HAIR, 'color' => ['rgb' => 'CCCCCC']]],
            ]);
        }
        if ($ultima >= 2) {
            $sheet->getStyle("I2:I{$ultima}")->getNumberFormat()->setFormatCode('#,##0.####');
            $sheet->getStyle("K2:K{$ultima}")->getNumberFormat()->setFormatCode('#,##0.000000');
            $sheet->getStyle("L2:L{$ultima}")->getNumberFormat()->setFormatCode('#,##0.00');
        }

        return [];
    }
}
