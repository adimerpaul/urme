<?php

namespace App\Exports;

use App\Http\Controllers\LabCompraController;
use App\Models\LabCompra;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** Listado de compras de laboratorio con los mismos filtros de la pantalla. */
class LabComprasExport implements FromCollection, ShouldAutoSize, WithHeadings, WithStyles, WithTitle
{
    public function __construct(private readonly array $filtros = []) {}

    public function collection()
    {
        $query = LabCompra::with(['proveedor:id,nombre', 'user:id,name'])->withCount('detalles')
            ->orderByDesc('fecha_hora')->orderByDesc('id');
        LabCompraController::aplicarFiltros($query, $this->filtros);

        return $query->get()->map(fn (LabCompra $compra) => [
            $compra->id,
            $compra->fecha_hora?->format('d/m/Y H:i'),
            $compra->es_apertura ? 'APERTURA' : 'COMPRA',
            $compra->proveedor?->nombre ?? '',
            $compra->user?->name ?? '',
            $compra->estado,
            $compra->tipo_pago,
            $compra->nro_factura ?? '',
            $compra->detalles_count,
            (float) $compra->total,
            $compra->motivo_anulacion ?? '',
        ]);
    }

    public function headings(): array
    {
        return ['ID', 'Fecha', 'Tipo', 'Proveedor', 'Usuario', 'Estado', 'Pago', 'Nro. Factura', 'Lotes', 'Total (Bs.)', 'Motivo de anulación'];
    }

    public function title(): string
    {
        return 'Compras de laboratorio';
    }

    public function styles(Worksheet $sheet): array
    {
        $ultima = $sheet->getHighestRow();
        $sheet->getStyle('A1:K1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 11],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1565C0']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'FFFFFF']]],
        ]);
        for ($fila = 2; $fila <= $ultima; $fila++) {
            $sheet->getStyle("A{$fila}:K{$fila}")->applyFromArray([
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $fila % 2 === 0 ? 'E3F2FD' : 'FFFFFF']],
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_HAIR, 'color' => ['rgb' => 'CCCCCC']]],
            ]);
        }
        if ($ultima >= 2) {
            $sheet->getStyle("J2:J{$ultima}")->getNumberFormat()->setFormatCode('#,##0.00');
        }

        return [];
    }
}
