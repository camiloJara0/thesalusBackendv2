@php
// Valoración de Heridas — espejo de los valores del motor de plantillas
$etiquetasComplejidad = ['alta' => 'Alta', 'media' => 'Media', 'baja' => 'Baja'];
$etiquetasSecrecion = ['leve' => 'Leve', 'moderada' => 'Moderada', 'abundante' => 'Abundante'];
$etiquetasCompromiso = [
    'grado_ii' => 'Grado II', 'grado_iii' => 'Grado III',
    'grado_iv' => 'Grado IV', 'indefinido' => 'Indefinido',
];
$etiquetasSignos = [
    'eritema' => 'Eritema', 'calor' => 'Calor local', 'edema' => 'Edema', 'dolor' => 'Dolor',
    'exudado_purulento' => 'Exudado purulento', 'ninguno' => 'Sin signos de infección',
];
$etiquetasOlor = ['sin_olor' => 'Sin olor', 'leve' => 'Con olor leve', 'fetido' => 'Fétido'];

/**
 * Normalizador: cualquier valor del motor (escalar, multiselect con array,
 * booleano) a texto seguro para {{ }} (htmlspecialchars exige string).
 */
$texto = function ($valor, $porDefecto = 'N/A') {
    if ($valor === null || $valor === '' || $valor === []) {
        return $porDefecto;
    }
    if (is_bool($valor)) {
        return $valor ? 'Sí' : 'No';
    }
    if (is_array($valor)) {
        $partes = collect($valor)->map(function ($v) {
            if (is_scalar($v)) return (string) $v;
            if (is_array($v)) return implode(' · ', collect($v)->filter(fn ($x) => is_scalar($x))->all());
            return '';
        })->filter(fn ($p) => $p !== '')->all();

        return $partes ? implode(', ', $partes) : $porDefecto;
    }

    return (string) $valor;
};

// Campos con etiquetas: solo aplican el mapa si el valor es escalar
$valorMapa = function (array $etiquetas, $valor, $porDefecto = 'N/A') use ($texto) {
    return is_scalar($valor) ? ($etiquetas[$valor] ?? (string) $valor) : $texto($valor, $porDefecto);
};

$signos = collect($valores['signos_infeccion'] ?? [])
    ->map(fn ($s) => is_scalar($s) ? ($etiquetasSignos[$s] ?? $s) : '')->filter()->implode(', ');
$complejidadTexto = $valorMapa($etiquetasComplejidad, $valores['complejidad'] ?? null);
$secrecionTexto = $valorMapa($etiquetasSecrecion, $valores['secrecion_cantidad'] ?? null);
$compromisoTexto = $valorMapa($etiquetasCompromiso, $valores['compromiso'] ?? null);
$olorTexto = $valorMapa($etiquetasOlor, $valores['olor'] ?? null);
// Los procedimientos se escriben en la tabla legacy plan_manejo_procedimientos
// (grupo estándar del motor) → se leen desde la relación del análisis.
$procedimientosHerida = $analisis->procedimientos ?? collect();
@endphp

<head>
    <meta charset="UTF-8">
    <style>
    * { box-sizing: border-box; }

    body {
        margin: 0;
        padding: 0;
        font-family: Calibri, Arial, Helvetica, sans-serif;
        font-size: 11px;
        color: #000000;
    }

    @page { margin: 190px 35px 60px 35px; }

    .pagenum:before { content: counter(page); }

    table { width: 100%; border-collapse: collapse; border-spacing: 0; }

    th { background: #e6e6e6; color: #000000; font-weight: bold; }

    th, td {
        border: 1px solid #cccccc;
        padding: 7px;
        vertical-align: top;
        font-size: 11px;
    }

    tr:nth-child(even) { background: #f7f7f7; }

    h3 {
        margin: 18px 0 8px;
        padding: 7px 10px;
        background: #f2f2f2;
        color: #000000;
        font-size: 11px;
        border-left: 5px solid #404040;
        border-bottom: none;
        font-weight: bold;
        letter-spacing: .3px;
    }

    header {
        position: fixed;
        top: -170px;
        left: 0;
        right: 0;
        height: 150px;
    }

    .header-table {
        width: 100%;
        border-collapse: collapse;
        font-family: Calibri, Arial, Helvetica, sans-serif;
        font-size: 11px;
        border: 1px solid #b3b3b3;
    }

    .header-top { background: #d9d9d9; color: #000000; }

    .header-title { font-size: 11px; font-weight: bold; letter-spacing: 0.5px; }
    .header-subtitle { font-size: 11px; color: #000000; }

    .logo-box {
        text-align: center;
        vertical-align: middle;
        background: #ffffff;
        border-right: 1px solid #d8d8d8;
    }

    .logo-box img { width: 50px; }
    .company-name { font-size: 11px; font-weight: bold; color: #000000; margin-top: 3px; }

    .document-box { background: #f5f5f5; border-left: 1px solid #d8d8d8; padding-left: 8px; }

    .header-divider { background: #ededed; border-top: 1px solid #dddddd; }

    .label { font-weight: bold; color: #000000; }

    .table-sinBordes tr, .table-sinBordes td { border: none; }
    </style>
</head>

<body>
    <!-- ENCABEZADO -->
    <header>
        <table class="header-table">
            <tr class="header-top">
                <td width="22%" rowspan="2" class="logo-box">
                    @if($convenios && $convenios->logo && Storage::exists($convenios->logo))
                    <img src="{{ public_path('storage/'.$convenios->logo) }}" style="width:60px; height:auto;">
                    @else
                    <img src="{{ public_path('logo.png') }}" style="width:60px; height:auto;">
                    @endif
                    <div class="company-name">
                        {{ $convenios->nombre ?? 'Santa Isabel IPS' }}
                    </div>
                </td>
                <td width="53%" style="padding:6px 6px 0px;text-align:center;">
                    <div class="header-title">HISTORIA CLÍNICA</div>
                    <div class="header-subtitle">{{ strtoupper($servicioNombre ?? 'VALORACIÓN DE HERIDAS') }}</div>
                </td>
                <td width="25%" rowspan="2" class="document-box">
                    <table class="table-sinBordes" style="width:100%;font-size:11px;border-collapse:collapse;">
                        <tr>
                            <td><strong>Código</strong></td>
                            <td style="color:#000000;">HC-{{ $analisis->id }}</td>
                        </tr>
                        <tr>
                            <td><strong>Versión</strong></td>
                            <td style="color:#000000;">1.0</td>
                        </tr>
                        <tr>
                            <td><strong>Fecha</strong></td>
                            <td style="color:#000000;">{{ $texto($valores['fecha_valoracion'] ?? null, now()->format('Y-m-d')) }}</td>
                        </tr>
                        <tr>
                            <td><strong>Página</strong></td>
                            <td style="color:#000000;"><span class="pagenum"></span></td>
                        </tr>
                    </table>
                </td>
            </tr>
            <tr class="header-divider">
                <td style="padding:4px 10px;">
                    <table class="table-sinBordes" style="width:100%;border-collapse:collapse;font-size:11px;">
                        <tr>
                            <td width="35%"><strong>Proceso:</strong> Atención Domiciliaria</td>
                            <td width="35%"><strong>Documento:</strong> Registro Clínico</td>
                            <td width="30%"><strong>Tipo:</strong> Valoración de Heridas</td>
                        </tr>
                    </table>
                </td>
            </tr>
        </table>
    </header>

    <!-- DATOS DEL PACIENTE -->
    <h3>DATOS DEL PACIENTE</h3>
    <table>
        <tr>
            <td><strong class="label">Nombre completo:</strong> {{ $paciente->name }}</td>
            <td></td>
        </tr>
        <tr>
            <td>
                <strong class="label">No. documento:</strong> {{ $paciente->No_document }}<br />
                <strong class="label">Tipo de documento:</strong> {{ $paciente->type_doc }}
            </td>
            <td>
                <strong class="label">Edad:</strong> {{ \Carbon\Carbon::parse($paciente->nacimiento)->age }}<br />
                <strong class="label">Sexo:</strong> {{ $paciente->sexo }}
            </td>
        </tr>
        <tr>
            <td><strong class="label">EPS:</strong> {{ $paciente->Eps }}</td>
            <td><strong class="label">Zona:</strong> {{ $paciente->zona ?? 'N/A' }}</td>
        </tr>
    </table>

    <!-- CARACTERÍSTICAS DE LA HERIDA -->
    <h3>CARACTERÍSTICAS DE LA HERIDA</h3>
    <table>
        <tr>
            <td><strong class="label">Tipo de herida / ubicación:</strong> {{ $texto($valores['tipo_herida'] ?? null) }}</td>
        </tr>
        <tr>
            <td><strong class="label">Complejidad:</strong> {{ $complejidadTexto }}</td>
            <td><strong class="label">Dimensión (longitud):</strong> {{ $texto($valores['dimension'] ?? null) }} cm</td>
        </tr>
        <tr>
            <td><strong class="label">Secreción (cantidad):</strong> {{ $secrecionTexto }}</td>
            <td><strong class="label">Compromiso:</strong> {{ $compromisoTexto }}</td>
        </tr>
    </table>

    <!-- TEJIDO, EXUDADO Y PROFUNDIDAD -->
    @if(!empty($valores['tejido']) || !empty($valores['exudado']) || isset($valores['profundidad']) || isset($valores['olor']))
    <h3>TEJIDO, EXUDADO Y PROFUNDIDAD</h3>
    <table>
        <tr>
            <td width="50%"><strong class="label">Tejido:</strong> {{ $texto($valores['tejido'] ?? null) }}</td>
            <td><strong class="label">Exudado:</strong> {{ $texto($valores['exudado'] ?? null) }}</td>
        </tr>
        <tr>
            <td><strong class="label">Profundidad:</strong> {{ isset($valores['profundidad']) ? $texto($valores['profundidad']).' cm' : 'N/A' }}</td>
            <td><strong class="label">Olor:</strong> {{ $olorTexto }}</td>
        </tr>
    </table>
    @endif

    <!-- SIGNOS DE INFECCIÓN Y PIEL CIRCUNDANTE -->
    @if($signos || !empty($valores['piel_circundante']))
    <h3>SIGNOS DE INFECCIÓN Y PIEL CIRCUNDANTE</h3>
    <table>
        <tr>
            <td width="50%"><strong class="label">Signos de infección:</strong> {{ $signos ?: 'Ninguno' }}</td>
            <td><strong class="label">Piel circundante:</strong> {{ $texto($valores['piel_circundante'] ?? null) }}</td>
        </tr>
    </table>
    @endif

    <!-- ESCALA DE DOLOR -->
    @if(isset($valores['escala_dolor']))
    <h3>ESCALA DE DOLOR</h3>
    <table>
        <tr>
            <td><strong class="label">EVA (0-10):</strong> {{ $texto($valores['escala_dolor']) }}</td>
        </tr>
    </table>
    @endif

    <!-- EXAMEN FÍSICO Y OBSERVACIONES -->
    @if(!empty($valores['examen_fisico']) || !empty($analisis->observacion))
    <h3>EXAMEN FÍSICO Y OBSERVACIONES</h3>
    <table>
        <tr>
            <td width="50%"><strong class="label">Examen físico:</strong>
                @php $ef = $valores['examen_fisico'] ?? null; @endphp
                @if(is_array($ef))
                    {{-- Estructura {peso, altura, signosVitales} del motor --}}
                    Peso: {{ $texto($ef['peso'] ?? null) }} kg ·
                    Altura: {{ $texto($ef['altura'] ?? null) }} cm
                    @if(!empty($ef['signosVitales']))
                        @php $sv = $ef['signosVitales']; @endphp
                        <br />TA: {{ $texto($sv['ta'] ?? null) }} ·
                        FC: {{ $texto($sv['fc'] ?? null) }} ·
                        FR: {{ $texto($sv['fr'] ?? null) }} ·
                        T: {{ $texto($sv['t'] ?? null) }} ·
                        SatO2: {{ $texto($sv['SATo2'] ?? null) }}
                    @endif
                @else
                    {{ $texto($ef) }}
                @endif
            </td>
            <td><strong class="label">Observaciones:</strong> {{ $texto($analisis->observacion ?? null) }}</td>
        </tr>
    </table>
    @endif

    <!-- PLAN DE MANEJO Y OBJETIVOS -->
    <h3>PLAN DE MANEJO Y OBJETIVOS</h3>
    <table>
        <tr>
            <td><strong class="label">Plan de manejo:</strong> {{ $texto($analisis->tratamiento ?? null) }}</td>
        </tr>
        <tr>
            <td><strong class="label">Objetivos:</strong> {{ $texto($valores['objetivos'] ?? null) }}</td>
        </tr>
    </table>

    <!-- PROCEDIMIENTOS -->
    @if($procedimientosHerida->isNotEmpty())
    <h3>PROCEDIMIENTOS</h3>
    <table>
        <tr>
            <th style="text-align:left;">Procedimiento</th>
            <th style="text-align:left; width:15%;">Código</th>
            <th style="text-align:left; width:15%;">Días asignados</th>
            <th style="text-align:left; width:30%;">Observación</th>
        </tr>
        @foreach($procedimientosHerida as $p)
        <tr>
            <td>{{ $p->procedimiento }}</td>
            <td>{{ $p->codigo }}</td>
            <td>{{ $p->dias_asignados }}</td>
            <td>{{ $p->observacion }}</td>
        </tr>
        @endforeach
    </table>
    @endif

    <!-- EVIDENCIA FOTOGRÁFICA -->
    @if(!empty($adjuntos))
    <h3>EVIDENCIA FOTOGRÁFICA</h3>
    <table>
        <tr>
            <td>
                @foreach($adjuntos as $adj)
                @if($adj->tipo === 'imagen')
                <div style="margin-bottom:8px;">
                    <img src="{{ $adj->ruta }}" style="max-width:250px; max-height:250px;" /><br />
                    <small>{{ $adj->descripcion ?? $adj->nombre_original ?? '' }}</small>
                </div>
                @endif
                @endforeach
            </td>
        </tr>
    </table>
    @endif

    <!-- DIAGNÓSTICOS -->
    <h3>DIAGNÓSTICOS</h3>
    <table>
        <tr>
            <th style="text-align:left;">Diagnóstico</th>
            <th style="text-align:left; width:15%;">CIE-10</th>
        </tr>
        @forelse($diagnosticos as $diag)
        <tr>
            <td>{{ $diag->descripcion }}</td>
            <td>{{ $diag->codigo }}</td>
        </tr>
        @empty
        <tr><td colspan="2">Sin diagnósticos registrados</td></tr>
        @endforelse
    </table>

    <!-- FIRMA Y SELLO -->
    <table style="margin-top:40px;">
        <tr>
            <td style="text-align:center; border-top:1px solid #000000;">
                <p><strong>{{ $profesional->name ?? '' }}</strong></p>
                <p>{{ $profesional->No_document ?? '' }}</p>
            </td>
            <td style="text-align:center; border-top:1px solid #000000;">
                @if($profesional->sello ?? null)
                <img src="{{ public_path('storage/'.$profesional->sello) }}" style="width:100px; height:100px; object-fit:contain;" />
                @else
                <p>Firma y Sello</p>
                @endif
            </td>
        </tr>
    </table>
</body>
