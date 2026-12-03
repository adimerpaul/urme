<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/** Excel de un reporte de laboratorio en el formato común (ReportesLaboratorio): una hoja con sus secciones. */
class LabReporteExport implements FromArray, ShouldAutoSize, WithEvents, WithTitle
{
    /** Filas con estilo: [fila => 'titulo'|'seccion'|'encabezado'|'total'] y formato numérico por celda. */
    private array $estilos = [];

    private array $formatos = [];

    public function __construct(private readonly array $reporte) {}

    public function array(): array
    {
        $filas = [[$this->reporte['titulo']], [$this->reporte['subtitulo'] ?? '']];
        $this->estilos[1] = 'titulo';
        foreach ($this->reporte['resumen'] ?? [] as [$etiqueta, $valor, $tipo]) {
            $filas[] = [$etiqueta, $tipo === 'texto' ? $valor : (float) $valor];
            $this->formato(count($filas), 2, $tipo);
        }
        foreach ($this->reporte['secciones'] as $seccion) {
            $filas[] = [];
            $filas[] = [mb_strtoupper($seccion['titulo'])];
            $this->estilos[count($filas)] = 'seccion';
            $filas[] = array_column($seccion['columnas'], 1);
            $this->estilos[count($filas)] = 'encabezado';
            foreach ($seccion['filas'] as $fila) {
                $linea = [];
                foreach ($seccion['columnas'] as $i => [$campo, , $tipo]) {
                    $linea[] = self::valor($fila[$campo] ?? null, $tipo);
                    $this->formato(count($filas) + 1, $i + 1, $tipo);
                }
                $filas[] = $linea;
            }
            if (! empty($seccion['totales'])) {
                $linea = [];
                foreach ($seccion['columnas'] as $i => [$campo, , $tipo]) {
                    $linea[] = $i === 0 ? 'TOTAL' : (array_key_exists($campo, $seccion['totales']) ? (float) $seccion['totales'][$campo] : '');
                    $this->formato(count($filas) + 1, $i + 1, $tipo);
                }
                $filas[] = $linea;
                $this->estilos[count($filas)] = 'total';
            }
        }
        foreach ($this->reporte['notas'] ?? [] as $nota) {
            $filas[] = [];
            $filas[] = [$nota];
        }

        return $filas;
    }

    public function title(): string
    {
        return mb_substr(preg_replace('/[\\\\\/?*\[\]:]/', ' ', $this->reporte['titulo']), 0, 31);
    }

    public function registerEvents(): array
    {
        return [AfterSheet::class => function (AfterSheet $event) {
            $hoja = $event->sheet->getDelegate();
            foreach ($this->estilos as $fila => $estilo) {
                $rango = "A{$fila}:".$hoja->getHighestColumn().$fila;
                match ($estilo) {
                    'titulo' => $hoja->getStyle("A{$fila}")->getFont()->setBold(true)->setSize(14),
                    'seccion' => $hoja->getStyle("A{$fila}")->getFont()->setBold(true)->setSize(11),
                    'encabezado' => $hoja->getStyle($rango)->applyFromArray(['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1565C0']]]),
                    'total' => $hoja->getStyle($rango)->getFont()->setBold(true),
                };
            }
            foreach ($this->formatos as [$fila, $columna, $formato]) {
                $hoja->getStyle(Coordinate::stringFromColumnIndex($columna).$fila)->getNumberFormat()->setFormatCode($formato);
            }
        }];
    }

    private function formato(int $fila, int $columna, string $tipo): void
    {
        $formato = ['numero' => '#,##0.####', 'moneda' => '#,##0.00'][$tipo] ?? null;
        if ($formato) {
            $this->formatos[] = [$fila, $columna, $formato];
        }
    }

    private static function valor($valor, string $tipo)
    {
        if ($valor === null || $valor === '') {
            return '';
        }

        return match ($tipo) {
            'numero', 'moneda' => (float) $valor,
            'fecha' => date('d/m/Y', strtotime((string) $valor)),
            'fechahora' => date('d/m/Y H:i', strtotime((string) $valor)),
            default => (string) $valor,
        };
    }
}
