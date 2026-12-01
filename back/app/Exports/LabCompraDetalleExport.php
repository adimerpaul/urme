<?php

namespace App\Exports;

use App\Models\LabCompra;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * Detalle de una compra de laboratorio, con fórmulas:
 * cantidad = presentaciones × contenido; subtotal = presentaciones × precio;
 * costo unitario = precio ÷ contenido.
 */
class LabCompraDetalleExport implements FromArray, ShouldAutoSize, WithEvents, WithTitle
{
    private const PRIMERA = 6;

    public function __construct(private readonly LabCompra $compra) {}

    public function array(): array
    {
        $compra = $this->compra;
        $filas = [
            [($compra->es_apertura ? 'COMPRA DE APERTURA (INVENTARIO INICIAL) #' : 'COMPRA DE LABORATORIO #').$compra->id, '', '', '', '', '', '', '', '', '', '', ''],
            ['Fecha', $compra->fecha_hora?->format('d/m/Y H:i'), 'Proveedor', $compra->proveedor?->nombre ?? 'SIN PROVEEDOR', 'Estado', $compra->estado, '', '', '', '', '', ''],
            ['Factura', $compra->nro_factura ?? 'SIN FACTURA', 'Tipo de pago', $compra->tipo_pago, 'Usuario', $compra->user?->name ?? '', 'Comentario', $compra->comentario ?? '', '', '', '', ''],
            ['', '', '', '', '', '', '', '', '', '', '', ''],
            ['Código', 'Reactivo / insumo', 'Unidad', 'Presentación', 'Presentaciones', 'Contenido', 'Cantidad', 'Precio (Bs.)', 'Subtotal (Bs.)', 'Costo unitario (Bs.)', 'Lote', 'Vencimiento'],
        ];

        foreach ($compra->detalles as $i => $detalle) {
            $f = self::PRIMERA + $i;
            $filas[] = [
                $detalle->reactivo?->codigo ?? '',
                $detalle->reactivo?->nombre ?? '',
                $detalle->reactivo?->unidad ?? '',
                $detalle->presentacion,
                (float) $detalle->cantidad_presentaciones,
                (float) $detalle->contenido_por_presentacion,
                "=E{$f}*F{$f}",
                (float) $detalle->precio,
                "=E{$f}*H{$f}",
                "=IF(F{$f}=0,0,H{$f}/F{$f})",
                $detalle->lote ?? '',
                $detalle->fecha_vencimiento?->format('d/m/Y') ?? '',
            ];
        }
        $ultima = self::PRIMERA + $compra->detalles->count() - 1;
        $filas[] = ['', '', '', '', '', '', '', 'TOTAL (Bs.)', $compra->detalles->isEmpty() ? '=0' : '=SUM(I'.self::PRIMERA.":I{$ultima})", '', '', ''];

        return $filas;
    }

    public function title(): string
    {
        return 'Compra lab '.$this->compra->id;
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $ultima = self::PRIMERA + $this->compra->detalles->count() - 1;
                $total = $ultima + 1;

                $sheet->mergeCells('A1:L1');
                $sheet->getStyle('A1:L1')->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 14],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1565C0']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                ]);
                foreach (['A2', 'C2', 'E2', 'A3', 'C3', 'E3', 'G3'] as $celda) {
                    $sheet->getStyle($celda)->getFont()->setBold(true);
                }
                $sheet->getStyle('A5:L5')->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '00897B']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                ]);
                if ($ultima >= self::PRIMERA) {
                    $sheet->getStyle('E'.self::PRIMERA.":G{$ultima}")->getNumberFormat()->setFormatCode('#,##0.####');
                    $sheet->getStyle('H'.self::PRIMERA.":I{$ultima}")->getNumberFormat()->setFormatCode('#,##0.00');
                    $sheet->getStyle('J'.self::PRIMERA.":J{$ultima}")->getNumberFormat()->setFormatCode('#,##0.000000');
                    $sheet->getStyle('A'.self::PRIMERA.":L{$ultima}")->applyFromArray([
                        'borders' => ['bottom' => ['borderStyle' => Border::BORDER_HAIR, 'color' => ['rgb' => 'D0D7DE']]],
                    ]);
                }
                $sheet->getStyle("H{$total}:I{$total}")->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1565C0']],
                ]);
                $sheet->getStyle("I{$total}")->getNumberFormat()->setFormatCode('#,##0.00');
                $sheet->freezePane('A'.self::PRIMERA);
            },
        ];
    }
}
