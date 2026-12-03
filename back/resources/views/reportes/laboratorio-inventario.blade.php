@php
    // Reporte de inventario de laboratorio en el formato común (App\Services\ReportesLaboratorio).
    $valor = function ($v, $tipo) {
        if ($v === null || $v === '') return '-';
        return match ($tipo) {
            'numero' => rtrim(rtrim(number_format((float) $v, 4, '.', ','), '0'), '.') ?: '0',
            'moneda' => number_format((float) $v, 2, '.', ','),
            'fecha' => \Carbon\Carbon::parse($v)->format('d/m/Y'),
            'fechahora' => \Carbon\Carbon::parse($v)->format('d/m/Y H:i'),
            default => $v,
        };
    };
    $negativo = fn ($v, $tipo) => in_array($tipo, ['numero', 'moneda'], true) && is_numeric($v) && (float) $v < 0;
@endphp
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>{{ $titulo }}</title>
<style>
@page { margin: 25px 25px 32px; }
body { font-family: DejaVu Sans, sans-serif; font-size: 7.5px; color: #222; }
table { width: 100%; border-collapse: collapse; }
th, td { border: 1px solid #999; padding: 3px; overflow-wrap: break-word; }
th { background: #1565C0; color: #fff; font-size: 7px; }
.header td { border: none; vertical-align: middle; }
.title { font-size: 13px; font-weight: bold; color: #0D47A1; text-align: center; }
.meta { font-size: 7px; text-align: right; }
.logo { width: 60px; }
.resumen { margin-top: 6px; }
.resumen th { background: #E3F2FD; color: #0D47A1; text-align: left; }
.seccion { font-size: 9px; font-weight: bold; color: #0D47A1; margin: 10px 0 3px; }
thead { display: table-header-group; }
tr { page-break-inside: avoid; }
.num { text-align: right; white-space: nowrap; }
.neg { color: #C62828; font-weight: bold; }
.total td { font-weight: bold; background: #F1F5F9; }
.nota { font-size: 7px; color: #555; margin-top: 8px; }
</style>
</head>
<body>
<table class="header"><tr>
<td style="width:15%"><img class="logo" src="{{ public_path('images/logo-laboratorio-urme.jpg') }}"></td>
<td class="title">{{ $titulo }}<br><span style="font-size:9px;font-weight:normal;color:#333">{{ $subtitulo }}</span></td>
<td class="meta" style="width:22%">LABORATORIO · CLÍNICA URME<br>GENERADO: {{ now()->format('d/m/Y H:i') }}</td>
</tr></table>

@if (!empty($resumen))
<table class="resumen"><tr>
@foreach ($resumen as [$etiqueta, $v, $tipo])
<th>{{ $etiqueta }}</th><td class="{{ $tipo === 'texto' ? '' : 'num' }} {{ $negativo($v, $tipo) ? 'neg' : '' }}">{{ $valor($v, $tipo) }}</td>
@endforeach
</tr></table>
@endif

@foreach ($secciones as $seccion)
<div class="seccion">{{ mb_strtoupper($seccion['titulo']) }}</div>
<table>
<thead><tr>@foreach ($seccion['columnas'] as [$campo, $etiqueta, $tipo])<th>{{ $etiqueta }}</th>@endforeach</tr></thead>
<tbody>
@forelse ($seccion['filas'] as $fila)
<tr>@foreach ($seccion['columnas'] as [$campo, $etiqueta, $tipo])@php($v = $fila[$campo] ?? null)<td class="{{ in_array($tipo, ['numero', 'moneda'], true) ? 'num' : '' }} {{ $negativo($v, $tipo) ? 'neg' : '' }}">{{ $valor($v, $tipo) }}</td>@endforeach</tr>
@empty
<tr><td colspan="{{ count($seccion['columnas']) }}" style="text-align:center">Sin datos en el período.</td></tr>
@endforelse
@if (!empty($seccion['totales']))
<tr class="total">@foreach ($seccion['columnas'] as $i => [$campo, $etiqueta, $tipo])<td class="{{ in_array($tipo, ['numero', 'moneda'], true) ? 'num' : '' }}">{{ $i === 0 ? 'TOTAL' : (array_key_exists($campo, $seccion['totales']) ? $valor($seccion['totales'][$campo], $tipo) : '') }}</td>@endforeach</tr>
@endif
</tbody>
</table>
@endforeach

@foreach ($notas ?? [] as $nota)
<p class="nota">{{ $nota }}</p>
@endforeach
</body>
</html>
