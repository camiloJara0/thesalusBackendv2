<?php

namespace Database\Seeders;

use App\Models\Plantilla;
use App\Models\PlantillaVersion;
use App\Models\ServicioClinico;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * FASE 0 — Siembra del catálogo de plantillas y servicios.
 *
 * Crea las 5 plantillas espejo de la estructura actual (Nota, Terapia,
 * Medicina, Evolución, Trabajo Social) con mapeo campo-a-campo de las columnas
 * vigentes, y siembra el catálogo `servicios` desde la tabla legacy `servicio`.
 * Idempotente: puede re-ejecutarse sin duplicar (upsert por código).
 */
class ClinicaCatalogoSeeder extends Seeder
{
    public function run(): void
    {
        // 1) Catálogo de servicios desde la tabla legacy (trazable por id_servicio_legacy)
        $this->sembrarServiciosDesdeLegacy();

        // 2) Plantillas + enlace a servicios
        $plantillas = $this->definiciones();

        foreach ($plantillas as $def) {
            $plantilla = Plantilla::updateOrCreate(
                ['codigo' => $def['codigo']],
                ['nombre' => $def['nombre'], 'descripcion' => $def['descripcion']]
            );

            $version = PlantillaVersion::firstOrCreate(
                ['id_plantilla' => $plantilla->id, 'version' => 1],
                [
                    'vigencia_desde' => now(),
                    'cambios' => 'Espejo inicial de la estructura legacy (migración Fase 0)',
                    'estado' => 'activa',
                ]
            );

            $this->sembrarSecciones($version, $def['secciones']);

            // Enlaza los servicios legacy de esta plantilla con la versión sembrada
            ServicioClinico::where('id_plantilla_version_actual', null)
                ->whereIn('id_servicio_legacy', function ($q) use ($def) {
                    $q->select('id')->from('servicio')->where('plantilla', $def['legacy_plantilla']);
                })
                ->update(['id_plantilla_version_actual' => $version->id]);
        }
    }

    /** Siembra el catálogo `servicios` desde la tabla legacy `servicio` (idempotente). */
    public function sembrarServiciosDesdeLegacy(): void
    {
        $existentes = ServicioClinico::pluck('id_servicio_legacy')->filter()->all();

        $legacy = DB::table('servicio')->when($existentes, function ($q, $e) {
            return $q->whereNotIn('id', $e);
        })->get();

        foreach ($legacy as $row) {
            ServicioClinico::firstOrCreate(
                ['codigo' => $this->codigoDe($row->name, $row->plantilla, $row->id)],
                [
                    'nombre' => $row->name,
                    'id_servicio_legacy' => $row->id,
                    'estado' => (bool) $row->estado,
                ]
            );
        }
    }

    private function sembrarSecciones(PlantillaVersion $version, array $secciones): void
    {
        foreach ($secciones as $ordenSeccion => $seccion) {
            $registro = \App\Models\PlantillaSeccion::updateOrCreate(
                ['id_plantilla_version' => $version->id, 'clave' => $seccion['clave']],
                [
                    'nombre' => $seccion['nombre'],
                    'orden' => $ordenSeccion,
                    'requerida' => $seccion['requerida'] ?? true,
                    'visible_si' => $seccion['visible_si'] ?? null,
                ]
            );

            foreach ($seccion['campos'] as $orden => $campo) {
                \App\Models\PlantillaCampo::updateOrCreate(
                    ['id_plantilla_version' => $version->id, 'clave' => $campo['clave']],
                    [
                        'id_seccion' => $registro->id,
                        'label' => $campo['label'],
                        'tipo' => $campo['tipo'],
                        'nivel_extraccion' => $campo['nivel'] ?? 'json',
                        'grupo_clave' => $campo['grupo'] ?? null,
                        'opciones' => $campo['opciones'] ?? null,
                        'validaciones' => $campo['validaciones'] ?? null,
                        'valor_defecto' => $campo['valor_defecto'] ?? null,
                        'obligatorio' => $campo['obligatorio'] ?? false,
                        'obligatorio_si' => $campo['obligatorio_si'] ?? null,
                        'visible_si' => $campo['visible_si'] ?? null,
                        'ayuda' => $campo['ayuda'] ?? null,
                        'orden' => $orden,
                    ]
                );
            }
        }
    }

    private function codigoDe(string $nombre, string $plantilla, int $id): string
    {
        $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '_', substr($nombre, 0, 30)));
        return trim($slug, '_').'_'.$plantilla.'_'.$id;
    }

    /**
     * Definiciones espejo del esquema legacy.
     * `nivel`: columna | json | detalle (cómo escribe/lee el motor híbrido).
     */
    private function definiciones(): array
    {
        $sv = ['items' => []]; // placeholder; los servicios reales usan el catálogo

        return [
            // ── NOTA DE ENFERMERÍA (espejo de notas + descripcion_nota) ──
            [
                'codigo' => 'nota_enfermeria', 'legacy_plantilla' => 'Nota',
                'nombre' => 'Nota de Enfermería', 'descripcion' => 'Nota de enfermería con actividades por hora',
                'secciones' => [
                    ['clave' => 'datos', 'nombre' => 'Datos', 'campos' => [
                        ['clave' => 'fecha_nota', 'label' => 'Fecha de la nota', 'tipo' => 'date', 'nivel' => 'columna', 'obligatorio' => true],
                        ['clave' => 'hora_nota', 'label' => 'Hora', 'tipo' => 'time', 'nivel' => 'columna'],
                        ['clave' => 'direccion', 'label' => 'Dirección', 'tipo' => 'text', 'nivel' => 'json'],
                        ['clave' => 'tipo_analisis', 'label' => 'Tipo', 'tipo' => 'select', 'nivel' => 'json', 'opciones' => $sv],
                    ]],
                    ['clave' => 'actividades', 'nombre' => 'Actividades', 'campos' => [
                        ['clave' => 'actividad', 'label' => 'Actividad realizada', 'tipo' => 'text', 'nivel' => 'detalle', 'grupo' => 'actividades', 'obligatorio' => true],
                        ['clave' => 'hora_actividad', 'label' => 'Hora', 'tipo' => 'time', 'nivel' => 'detalle', 'grupo' => 'actividades'],
                        ['clave' => 'tipo_actividad', 'label' => 'Tipo de actividad', 'tipo' => 'select', 'nivel' => 'detalle', 'grupo' => 'actividades', 'opciones' => $sv],
                    ]],
                ],
            ],

            // ── TERAPIA (espejo de terapia) ──
            [
                'codigo' => 'terapia_fisica', 'legacy_plantilla' => 'Terapia',
                'nombre' => 'Terapia Física', 'descripcion' => 'Sesión de terapia con evolución y plan de manejo',
                'secciones' => [
                    ['clave' => 'datos', 'nombre' => 'Datos', 'campos' => [
                        ['clave' => 'fecha_terapia', 'label' => 'Fecha', 'tipo' => 'date', 'nivel' => 'columna', 'obligatorio' => true],
                        ['clave' => 'hora_terapia', 'label' => 'Hora', 'tipo' => 'time', 'nivel' => 'columna'],
                        ['clave' => 'id_procedimiento', 'label' => 'Procedimiento asociado', 'tipo' => 'procedimiento', 'nivel' => 'json'],
                    ]],
                    ['clave' => 'sesion', 'nombre' => 'Sesión', 'campos' => [
                        ['clave' => 'objetivos', 'label' => 'Objetivos', 'tipo' => 'textarea', 'nivel' => 'json'],
                        ['clave' => 'sesion', 'label' => 'Sesión', 'tipo' => 'textarea', 'nivel' => 'columna', 'obligatorio' => true],
                        ['clave' => 'evolucion', 'label' => 'Evolución', 'tipo' => 'textarea', 'nivel' => 'columna', 'obligatorio' => true],
                    ]],
                    ['clave' => 'diagnosticos', 'nombre' => 'Diagnósticos', 'requerida' => false, 'campos' => [
                        ['clave' => 'diagnostico', 'label' => 'Diagnóstico CIE-10', 'tipo' => 'diagnostico', 'nivel' => 'detalle', 'grupo' => 'diagnosticos'],
                    ]],
                ],
            ],

            // ── MEDICINA GENERAL (espejo de analises + examen_fisicos + planes) ──
            [
                'codigo' => 'medicina_general', 'legacy_plantilla' => 'Medicina',
                'nombre' => 'Consulta Médica General', 'descripcion' => 'Consulta médica con examen físico, diagnósticos y plan de manejo',
                'secciones' => [
                    ['clave' => 'datos', 'nombre' => 'Consulta', 'campos' => [
                        ['clave' => 'motivo', 'label' => 'Motivo de consulta', 'tipo' => 'textarea', 'nivel' => 'columna', 'obligatorio' => true],
                        ['clave' => 'analisis', 'label' => 'Análisis', 'tipo' => 'textarea', 'nivel' => 'columna'],
                        ['clave' => 'observacion', 'label' => 'Observación', 'tipo' => 'textarea', 'nivel' => 'columna'],
                        ['clave' => 'tratamiento', 'label' => 'Tratamiento', 'tipo' => 'textarea', 'nivel' => 'columna'],
                    ]],
                    ['clave' => 'examen_fisico', 'nombre' => 'Examen físico', 'requerida' => false, 'campos' => [
                        ['clave' => 'peso', 'label' => 'Peso (kg)', 'tipo' => 'number', 'nivel' => 'json', 'validaciones' => ['min' => 0, 'max' => 400]],
                        ['clave' => 'altura', 'label' => 'Altura (cm)', 'tipo' => 'number', 'nivel' => 'json', 'validaciones' => ['min' => 0, 'max' => 250]],
                        ['clave' => 'signos_vitales', 'label' => 'Signos vitales', 'tipo' => 'checklist', 'nivel' => 'json',
                            'opciones' => ['campos' => ['tas' => 'TA Sistólica', 'tad' => 'TA Diastólica', 'fc' => 'Frecuencia cardíaca', 'fr' => 'Frecuencia respiratoria', 'temp' => 'Temperatura', 'spo2' => 'Saturación O2']]],
                        ['clave' => 'otros', 'label' => 'Otros hallazgos', 'tipo' => 'textarea', 'nivel' => 'json'],
                    ]],
                    ['clave' => 'medicamentos', 'nombre' => 'Medicamentos', 'requerida' => false, 'campos' => [
                        ['clave' => 'medicamento', 'label' => 'Medicamento', 'tipo' => 'medicamento', 'nivel' => 'detalle', 'grupo' => 'medicamentos', 'obligatorio' => true],
                        ['clave' => 'codigo', 'label' => 'Código', 'tipo' => 'text', 'nivel' => 'detalle', 'grupo' => 'medicamentos'],
                        ['clave' => 'dosis', 'label' => 'Dosis', 'tipo' => 'text', 'nivel' => 'detalle', 'grupo' => 'medicamentos', 'obligatorio' => true],
                        ['clave' => 'cantidad', 'label' => 'Cantidad', 'tipo' => 'number', 'nivel' => 'detalle', 'grupo' => 'medicamentos'],
                        ['clave' => 'observacion', 'label' => 'Observación', 'tipo' => 'text', 'nivel' => 'detalle', 'grupo' => 'medicamentos'],
                    ]],
                    ['clave' => 'procedimientos', 'nombre' => 'Procedimientos', 'requerida' => false, 'campos' => [
                        ['clave' => 'procedimiento', 'label' => 'Procedimiento', 'tipo' => 'procedimiento', 'nivel' => 'detalle', 'grupo' => 'procedimientos', 'obligatorio' => true],
                        ['clave' => 'codigo_proc', 'label' => 'Código', 'tipo' => 'text', 'nivel' => 'detalle', 'grupo' => 'procedimientos'],
                        ['clave' => 'observacion_proc', 'label' => 'Observación', 'tipo' => 'text', 'nivel' => 'detalle', 'grupo' => 'procedimientos'],
                        ['clave' => 'dias_asignados', 'label' => 'Días asignados', 'tipo' => 'number', 'nivel' => 'detalle', 'grupo' => 'procedimientos'],
                    ]],
                    ['clave' => 'diagnosticos', 'nombre' => 'Diagnósticos', 'requerida' => false, 'campos' => [
                        ['clave' => 'diagnostico', 'label' => 'Diagnóstico CIE-10', 'tipo' => 'diagnostico', 'nivel' => 'detalle', 'grupo' => 'diagnosticos'],
                    ]],
                ],
            ],

            // ── EVOLUCIÓN (Nutrición / Fonoaudiología — espejo de analises + examen físico) ──
            [
                'codigo' => 'evolucion_clinica', 'legacy_plantilla' => 'Evolucion',
                'nombre' => 'Evolución Clínica', 'descripcion' => 'Evolución profesional (nutrición, fonoaudiología) con examen físico opcional',
                'secciones' => [
                    ['clave' => 'datos', 'nombre' => 'Datos', 'campos' => [
                        ['clave' => 'motivo', 'label' => 'Motivo', 'tipo' => 'textarea', 'nivel' => 'columna', 'obligatorio' => true],
                        ['clave' => 'analisis', 'label' => 'Análisis', 'tipo' => 'textarea', 'nivel' => 'columna'],
                        ['clave' => 'observacion', 'label' => 'Observación', 'tipo' => 'textarea', 'nivel' => 'columna'],
                        ['clave' => 'tratamiento', 'label' => 'Tratamiento', 'tipo' => 'textarea', 'nivel' => 'columna'],
                    ]],
                    ['clave' => 'examen_fisico', 'nombre' => 'Examen físico', 'requerida' => false, 'campos' => [
                        ['clave' => 'peso', 'label' => 'Peso (kg)', 'tipo' => 'number', 'nivel' => 'json', 'validaciones' => ['min' => 0, 'max' => 400]],
                        ['clave' => 'altura', 'label' => 'Altura (cm)', 'tipo' => 'number', 'nivel' => 'json', 'validaciones' => ['min' => 0, 'max' => 250]],
                        ['clave' => 'signos_vitales', 'label' => 'Signos vitales', 'tipo' => 'checklist', 'nivel' => 'json',
                            'opciones' => ['campos' => ['tas' => 'TA Sistólica', 'tad' => 'TA Diastólica', 'fc' => 'Frecuencia cardíaca', 'fr' => 'Frecuencia respiratoria', 'temp' => 'Temperatura', 'spo2' => 'Saturación O2']]],
                        ['clave' => 'otros', 'label' => 'Otros hallazgos', 'tipo' => 'textarea', 'nivel' => 'json'],
                    ]],
                ],
            ],

            // ── TRABAJO SOCIAL (espejo de analises) ──
            [
                'codigo' => 'trabajo_social', 'legacy_plantilla' => 'Trabajo Social',
                'nombre' => 'Trabajo Social', 'descripcion' => 'Intervención de trabajo social',
                'secciones' => [
                    ['clave' => 'datos', 'nombre' => 'Datos', 'campos' => [
                        ['clave' => 'motivo', 'label' => 'Motivo', 'tipo' => 'textarea', 'nivel' => 'columna', 'obligatorio' => true],
                        ['clave' => 'analisis', 'label' => 'Análisis', 'tipo' => 'textarea', 'nivel' => 'columna'],
                        ['clave' => 'observacion', 'label' => 'Observación', 'tipo' => 'textarea', 'nivel' => 'columna'],
                        ['clave' => 'tratamiento', 'label' => 'Tratamiento', 'tipo' => 'textarea', 'nivel' => 'columna'],
                    ]],
                ],
            ],
        ];
    }
}
