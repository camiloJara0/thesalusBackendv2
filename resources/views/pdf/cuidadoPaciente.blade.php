@php
// Cuidado del Paciente — espejo de los valores del motor de plantillas
// (estructura v9: turno/confirmación en grupo detalle 'turno'; baño y
// alimentación como checkboxes de valores)
$etiquetasTurno = ['dia' => 'Día', 'noche' => 'Noche'];
$etiquetasConfirmacion = [
    'servicio_confirmado' => 'Servicio confirmado',
    'servicio_no_confirmado' => 'Servicio no confirmado',
    'confirmado' => 'Servicio confirmado',
    'no_confirmado' => 'Servicio no confirmado',
];
$clavesCuidados = [
    'cuidado_peinado' => 'Peinado', 'cuidado_desodorante' => 'Aplicación de desodorante',
    'cuidado_afeitado' => 'Realizar afeitado', 'cuidado_vestirse' => 'Apoyo para vestirse o desvestirse',
    'cuidado_supervision' => 'Supervisión y acompañamiento', 'cuidado_cateterismo' => 'Realización de cateterismo',
    'cuidado_traslado_bano' => 'Traslado al baño', 'cuidado_tendido_cama' => 'Tendido de cama',
    'cuidado_limpieza_elementos' => 'Limpieza de elementos básicos', 'cuidado_cambios_posicion' => 'Cambios de posición',
    'cuidado_masajes' => 'Masajes', 'cuidado_cambios_panal' => 'Cambios de pañal',
    'cuidado_higiene_oral' => 'Higiene oral', 'cuidado_hidratacion_labios' => 'Hidratación de labios',
    'cuidado_cuidados_sueno' => 'Cuidados del sueño', 'cuidado_actividad_fisica' => 'Actividad física',
    'cuidado_arreglo_unas' => 'Arreglo de uñas', 'cuidado_actividades_ludicas' => 'Actividades lúdicas',
    'cuidado_hidratacion_piel' => 'Hidratación de piel', 'cuidado_traslado_silla' => 'Traslado en silla de ruedas',
    // Baño silla/cama (checkboxes de la plantilla vigente)
    'cuidado_bano_silla' => 'Baño Silla', 'cuidado_bano_cama' => 'Baño Cama',
];
$clavesAlimentacion = [
    'alimentacion_desayuno' => 'Desayuno', 'alimentacion_almuerzo' => 'Almuerzo',
    'alimentacion_comida' => 'Comida', 'alimentacion_polvo' => 'Polvo',
    'alimentacion_liquido' => 'Liquido', 'alimentacion_preparacion' => 'Preparacion',
    'alimentacion_casera' => 'Alimentación casera', 'alimentacion_gastronomia' => 'Alimentacion por gastronomia',
];
// Turno/confirmación: grupo detalle 'turno' (con fallback a valores legados)
$filaTurno = ($detalles['turno'] ?? collect())->first();
$tipoTurno = $filaTurno->extras['tipo_turno'] ?? ($valores['turno'] ?? null);
$confirmacionTurno = $filaTurno->extras['confirmacion_turno'] ?? ($valores['confirmacion'] ?? null);
$observacionTurno = $filaTurno->extras['observacion'] ?? ($valores['observacion_cuidador'] ?? null);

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
$tipoTurnoTexto = $valorMapa($etiquetasTurno, $tipoTurno);
$confirmacionTurnoTexto = $valorMapa($etiquetasConfirmacion, $confirmacionTurno);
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

    .check { font-weight: bold; }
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
                    <div class="header-subtitle">{{ strtoupper($servicioNombre ?? 'CUIDADO DEL PACIENTE') }}</div>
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
                            <td style="color:#000000;">{{ $texto($valores['fecha_cuidado'] ?? null, now()->format('Y-m-d')) }}</td>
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
                            <td width="30%"><strong>Tipo:</strong> Cuidado del Paciente</td>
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

    <!-- TURNO Y CONFIRMACIÓN -->
    <h3>TURNO Y CONFIRMACIÓN DEL SERVICIO</h3>
    <table>
        <tr>
            <td><strong class="label">Turno:</strong> {{ $tipoTurnoTexto }}</td>
            <td><strong class="label">Fecha:</strong> {{ $texto($valores['fecha_cuidado'] ?? null) }}</td>
            <td><strong class="label">Hora:</strong> {{ $texto($valores['hora_cuidado'] ?? null) }}</td>
        </tr>
        <tr>
            <td colspan="3">
                <strong class="label">Confirmación del servicio:</strong>
                {{ $confirmacionTurnoTexto }}
            </td>
        </tr>
    </table>

    <!-- CUIDADOS BÁSICOS (incluye baño silla/cama) -->
    <h3>CUIDADOS BÁSICOS</h3>
    <table>
        <tr>
            <th style="text-align:left;">Cuidado</th>
            <th style="text-align:left; width:14%;">Realizado</th>
        </tr>
        @forelse($clavesCuidados as $clave => $nombre)
        @php $marcado = !empty($valores[$clave]); @endphp
        <tr>
            <td>{{ $nombre }}</td>
            <td class="check">{{ $marcado ? 'Sí' : 'No' }}</td>
        </tr>
        @empty
        <tr><td colspan="2">Sin cuidados básicos registrados</td></tr>
        @endforelse
        @if(!empty($valores['cuidados_observacion']))
        <tr>
            <td colspan="2"><strong class="label">Observación:</strong> {{ $texto($valores['cuidados_observacion']) }}</td>
        </tr>
        @endif
    </table>

    <!-- ALIMENTACIÓN (oral + suplementos, checklist de la plantilla vigente) -->
    <h3>ALIMENTACIÓN</h3>
    <table>
        <tr>
            <th style="text-align:left;">Ítem</th>
            <th style="text-align:left; width:14%;">Recibido</th>
        </tr>
        @forelse($clavesAlimentacion as $clave => $nombre)
        @php $marcado = !empty($valores[$clave]); @endphp
        <tr>
            <td>{{ $nombre }}</td>
            <td class="check">{{ $marcado ? 'Sí' : 'No' }}</td>
        </tr>
        @empty
        <tr><td colspan="2">Sin alimentación registrada</td></tr>
        @endforelse
    </table>

    <!-- OBSERVACIÓN DEL CUIDADOR -->
    <h3>OBSERVACIÓN DEL CUIDADOR</h3>
    <table>
        <tr>
            <td>{{ $texto($observacionTurno ?? $analisis->observacion ?? null, 'Sin observaciones') }}</td>
        </tr>
    </table>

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
