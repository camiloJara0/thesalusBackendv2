<?php

namespace Database\Seeders;

use App\Models\Plantilla;
use App\Models\PlantillaVersion;
use App\Models\ServicioClinico;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * PLANTILLAS DE CUIDADO DOMICILIARIO — FASE 0 extendida.
 *
 * Siembra 2 plantillas nuevas del modelo híbrido (motor de plantillas) y sus
 * servicios legacy (tabla `servicio` + enlace ServicioClinico):
 *
 *   1. `cuidado_paciente`    → Cuidado del Paciente (turno, confirmación del
 *      servicio, cuidados básicos, baño silla/cama, alimentación oral,
 *      alimentación suplemento, observación del cuidador, diagnóstico).
 *   2. `valoracion_heridas`  → Valoración de Heridas (características, tejido/
 *      exudado/profundidad, signos de infección, piel circundante, olor,
 *      escala de dolor, observaciones, examen físico, plan de manejo y
 *      objetivos, procedimientos, evidencia fotográfica, diagnóstico).
 *
 * Las claves de campo (`clave`) corresponden EXACTAMENTE a los builders
 * estáticos del front (`build/Historial/plantillas/useCuidadoPacienteBuilder.js`
 * y `useValoracionHeridasBuilder.js`) para que la validación del motor
 * (AtencionEscritorMotor::validarPlantilla) y el espejo legacy funcionen.
 *
 * Idempotente: upsert por código (Plantilla / Sección / Campo) y por
 * `id_servicio_legacy` (ServicioClinico).
 */
class PlantillasCuidadoSeeder extends Seeder
{
    public function run(): void
    {
        foreach ($this->definiciones() as $def) {
            $servicioLegacyId = $this->sembrarServicioLegacy($def);

            $plantilla = Plantilla::updateOrCreate(
                ['codigo' => $def['codigo']],
                ['nombre' => $def['nombre'], 'descripcion' => $def['descripcion']]
            );

            $version = PlantillaVersion::firstOrCreate(
                ['id_plantilla' => $plantilla->id, 'version' => 1],
                [
                    'vigencia_desde' => now(),
                    'cambios' => 'Plantilla inicial de '.$def['nombre'],
                    'estado' => 'activa',
                ]
            );

            $this->sembrarSecciones($version, $def['secciones']);

            if ($servicioLegacyId) {
                $catalogo = ServicioClinico::where('id_servicio_legacy', $servicioLegacyId)->first();
                if (!$catalogo) {
                    $catalogo = ServicioClinico::create([
                        'codigo' => $this->codigoDe($def['nombre_servicio'], $def['legacy_plantilla'], $servicioLegacyId),
                        'nombre' => $def['nombre_servicio'],
                        'id_servicio_legacy' => $servicioLegacyId,
                    ]);
                }

                $catalogo->id_plantilla_version_actual = $version->id;
                $catalogo->estado = true;
                $catalogo->save();
            }
        }
    }

    /** Crea (o trae) el servicio legacy y devuelve su id. */
    private function sembrarServicioLegacy(array $def): ?int
    {
        $existente = DB::table('servicio')->where('plantilla', $def['legacy_plantilla'])->first();
        if ($existente) {
            return (int) $existente->id;
        }

        $id = DB::table('servicio')->insertGetId([
            'name' => $def['nombre_servicio'],
            'plantilla' => $def['legacy_plantilla'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        ServicioClinico::firstOrCreate(
            ['codigo' => $this->codigoDe($def['nombre_servicio'], $def['legacy_plantilla'], $id)],
            [
                'nombre' => $def['nombre_servicio'],
                'id_servicio_legacy' => $id,
                'estado' => true,
            ]
        );

        return (int) $id;
    }

    private function codigoDe(string $nombre, string $plantilla, int $id): string
    {
        $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '_', substr($nombre, 0, 30)));

        return trim($slug, '_').'_'.$plantilla.'_'.$id;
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

    /**
     * Definiciones de las plantillas nuevas.
     * `nivel`: columna | json | detalle (motor híbrido).
     */
    private function definiciones(): array
    {
        return [
            // ══════════════ CUIDADO DEL PACIENTE (cuidador domiciliario) ══════════════
            // SINCRONIZADO con la estructura vigente en BD (plantilla_versiones
            // v9, diseñada en el diseñador de plantillas). Claves/tipos/niveles
            // idénticos: turno/confirmación son grupo detalle 'turno', baño y
            // alimentación son checkboxes de valores.
            [
                'codigo' => 'cuidado_paciente',
                'legacy_plantilla' => 'Cuidado del Paciente',
                'nombre' => 'Cuidado del Paciente',
                'nombre_servicio' => 'CUIDADO DEL PACIENTE',
                'descripcion' => 'Registro del cuidador domiciliario: cuidados básicos (incluye baño silla/cama), turno y confirmación del servicio, alimentación (oral y suplementos) y diagnóstico',
                'secciones' => [
                    ['clave' => 'datos', 'nombre' => 'Datos', 'campos' => [
                        ['clave' => 'fecha_cuidado', 'label' => 'Fecha', 'tipo' => 'date', 'nivel' => 'columna', 'obligatorio' => true],
                        ['clave' => 'hora_cuidado', 'label' => 'Hora', 'tipo' => 'time', 'nivel' => 'columna'],
                    ]],
                    ['clave' => 'cuidados_basicos', 'nombre' => 'Cuidados básicos', 'campos' => [
                        // Checklist de 20 cuidados + baño silla/cama (checkboxes
                        // individuales valores.cuidado_{slug}) + observación
                        ['clave' => 'cuidado_peinado', 'label' => 'Peinado', 'tipo' => 'checkbox', 'nivel' => 'json'],
                        ['clave' => 'cuidado_desodorante', 'label' => 'Aplicación de desodorante', 'tipo' => 'checkbox', 'nivel' => 'json'],
                        ['clave' => 'cuidado_afeitado', 'label' => 'Realizar afeitado', 'tipo' => 'checkbox', 'nivel' => 'json'],
                        ['clave' => 'cuidado_vestirse', 'label' => 'Apoyo para vestirse o desvestirse', 'tipo' => 'checkbox', 'nivel' => 'json'],
                        ['clave' => 'cuidado_supervision', 'label' => 'Supervisión y acompañamiento', 'tipo' => 'checkbox', 'nivel' => 'json'],
                        ['clave' => 'cuidado_cateterismo', 'label' => 'Realización de cateterismo', 'tipo' => 'checkbox', 'nivel' => 'json'],
                        ['clave' => 'cuidado_traslado_bano', 'label' => 'Traslado al baño', 'tipo' => 'checkbox', 'nivel' => 'json'],
                        ['clave' => 'cuidado_tendido_cama', 'label' => 'Tendido de cama', 'tipo' => 'checkbox', 'nivel' => 'json'],
                        ['clave' => 'cuidado_limpieza_elementos', 'label' => 'Limpieza de elementos básicos', 'tipo' => 'checkbox', 'nivel' => 'json'],
                        ['clave' => 'cuidado_cambios_posicion', 'label' => 'Cambios de posición', 'tipo' => 'checkbox', 'nivel' => 'json'],
                        ['clave' => 'cuidado_masajes', 'label' => 'Masajes', 'tipo' => 'checkbox', 'nivel' => 'json'],
                        ['clave' => 'cuidado_cambios_panal', 'label' => 'Cambios de pañal', 'tipo' => 'checkbox', 'nivel' => 'json'],
                        ['clave' => 'cuidado_higiene_oral', 'label' => 'Higiene oral', 'tipo' => 'checkbox', 'nivel' => 'json'],
                        ['clave' => 'cuidado_hidratacion_labios', 'label' => 'Hidratación de labios', 'tipo' => 'checkbox', 'nivel' => 'json'],
                        ['clave' => 'cuidado_cuidados_sueno', 'label' => 'Cuidados del sueño', 'tipo' => 'checkbox', 'nivel' => 'json'],
                        ['clave' => 'cuidado_actividad_fisica', 'label' => 'Actividad física', 'tipo' => 'checkbox', 'nivel' => 'json'],
                        ['clave' => 'cuidado_arreglo_unas', 'label' => 'Arreglo de uñas', 'tipo' => 'checkbox', 'nivel' => 'json'],
                        ['clave' => 'cuidado_actividades_ludicas', 'label' => 'Actividades lúdicas', 'tipo' => 'checkbox', 'nivel' => 'json'],
                        ['clave' => 'cuidado_hidratacion_piel', 'label' => 'Hidratación de piel', 'tipo' => 'checkbox', 'nivel' => 'json'],
                        ['clave' => 'cuidado_traslado_silla', 'label' => 'Traslado en silla de ruedas', 'tipo' => 'checkbox', 'nivel' => 'json'],
                        ['clave' => 'cuidados_observacion', 'label' => 'Observación de los cuidados', 'tipo' => 'textarea', 'nivel' => 'json'],
                        ['clave' => 'cuidado_bano_silla', 'label' => 'Baño Silla', 'tipo' => 'checkbox', 'nivel' => 'json'],
                        ['clave' => 'cuidado_bano_cama', 'label' => 'Baño Cama', 'tipo' => 'checkbox', 'nivel' => 'json'],
                    ]],
                    ['clave' => 'turno', 'nombre' => 'Turno', 'campos' => [
                        // Grupo detalle 'turno' (filas atencion_detalles)
                        ['clave' => 'tipo_turno', 'label' => 'Tipo de turno', 'tipo' => 'radio', 'nivel' => 'detalle', 'grupo' => 'turno',
                            'opciones' => ['items' => [
                                ['label' => 'Dia', 'valor' => 'dia'],
                                ['label' => 'Noche', 'valor' => 'noche'],
                            ]]],
                        ['clave' => 'confirmacion_turno', 'label' => 'Confirmación del servicio', 'tipo' => 'select', 'nivel' => 'detalle', 'grupo' => 'turno',
                            'opciones' => ['items' => [
                                ['label' => 'Servicio confirmado', 'valor' => 'servicio_confirmado'],
                                ['label' => 'Servicio no confirmado', 'valor' => 'servicio_no_confirmado'],
                            ]]],
                        ['clave' => 'observacion', 'label' => 'Observación del cuidador', 'tipo' => 'textarea', 'nivel' => 'detalle', 'grupo' => 'turno',
                            'validaciones' => ['min' => 5]],
                    ]],
                    ['clave' => 'diagnosticos', 'nombre' => 'Diagnósticos', 'requerida' => false, 'campos' => [
                        ['clave' => 'diagnostico', 'label' => 'Diagnóstico CIE-10', 'tipo' => 'diagnostico', 'nivel' => 'detalle', 'grupo' => 'diagnosticos'],
                    ]],
                    // Clave 'alimetacion' (con la grafía usada en la BD) —
                    // alimentación oral y suplementos en un solo checklist
                    ['clave' => 'alimetacion', 'nombre' => 'Alimentacion', 'campos' => [
                        ['clave' => 'alimentacion_desayuno', 'label' => 'Desayuno', 'tipo' => 'checkbox', 'nivel' => 'json'],
                        ['clave' => 'alimentacion_almuerzo', 'label' => 'Almuerzo', 'tipo' => 'checkbox', 'nivel' => 'json'],
                        ['clave' => 'alimentacion_comida', 'label' => 'Comida', 'tipo' => 'checkbox', 'nivel' => 'json'],
                        ['clave' => 'alimentacion_polvo', 'label' => 'Polvo', 'tipo' => 'checkbox', 'nivel' => 'json'],
                        ['clave' => 'alimentacion_liquido', 'label' => 'Liquido', 'tipo' => 'checkbox', 'nivel' => 'json'],
                        ['clave' => 'alimentacion_preparacion', 'label' => 'Preparacion', 'tipo' => 'checkbox', 'nivel' => 'json'],
                        ['clave' => 'alimentacion_casera', 'label' => 'Alimentación casera', 'tipo' => 'checkbox', 'nivel' => 'json'],
                        ['clave' => 'alimentacion_gastronomia', 'label' => 'Alimentacion por gastronomia', 'tipo' => 'checkbox', 'nivel' => 'json'],
                    ]],
                ],
            ],

            // ══════════════ VALORACIÓN DE HERIDAS ══════════════
            [
                'codigo' => 'valoracion_heridas',
                'legacy_plantilla' => 'Valoración de Heridas',
                'nombre' => 'Valoración de Heridas',
                'nombre_servicio' => 'VALORACIÓN DE HERIDAS',
                'descripcion' => 'Valoración integral de heridas: características, tejido/exudado/profundidad, signos de infección, piel circundante, olor, escala de dolor, plan de manejo y evidencia fotográfica',
                'secciones' => [
                    ['clave' => 'datos', 'nombre' => 'Datos', 'campos' => [
                        ['clave' => 'fecha_valoracion', 'label' => 'Fecha', 'tipo' => 'date', 'nivel' => 'json', 'obligatorio' => true],
                        ['clave' => 'hora_valoracion', 'label' => 'Hora', 'tipo' => 'time', 'nivel' => 'json'],
                    ]],
                    ['clave' => 'caracteristicas_herida', 'nombre' => 'Características de la herida', 'campos' => [
                        ['clave' => 'tipo_herida', 'label' => 'Tipo de herida / ubicación', 'tipo' => 'text', 'nivel' => 'json', 'obligatorio' => true],
                        ['clave' => 'complejidad', 'label' => 'Complejidad', 'tipo' => 'select', 'nivel' => 'json', 'obligatorio' => true,
                            'opciones' => ['items' => [
                                ['valor' => 'alta', 'label' => 'Alta'],
                                ['valor' => 'media', 'label' => 'Media'],
                                ['valor' => 'baja', 'label' => 'Baja'],
                            ]]],
                        ['clave' => 'dimension', 'label' => 'Dimensión (longitud, cm)', 'tipo' => 'number', 'nivel' => 'json', 'obligatorio' => true,
                            'validaciones' => ['min' => 0, 'max' => 200]],
                        ['clave' => 'secrecion_cantidad', 'label' => 'Cantidad de secreción', 'tipo' => 'select', 'nivel' => 'json',
                            'opciones' => ['items' => [
                                ['valor' => 'leve', 'label' => 'Leve'],
                                ['valor' => 'moderada', 'label' => 'Moderada'],
                                ['valor' => 'abundante', 'label' => 'Abundante'],
                            ]]],
                        ['clave' => 'compromiso', 'label' => 'Compromiso', 'tipo' => 'select', 'nivel' => 'json',
                            'opciones' => ['items' => [
                                ['valor' => 'grado_ii', 'label' => 'Grado II'],
                                ['valor' => 'grado_iii', 'label' => 'Grado III'],
                                ['valor' => 'grado_iv', 'label' => 'Grado IV'],
                                ['valor' => 'indefinido', 'label' => 'Indefinido'],
                            ]]],
                    ]],
                    ['clave' => 'tejido_exudado', 'nombre' => 'Tejido, exudado y profundidad', 'requerida' => false, 'campos' => [
                        ['clave' => 'tejido', 'label' => 'Tejido', 'tipo' => 'textarea', 'nivel' => 'json'],
                        ['clave' => 'exudado', 'label' => 'Exudado', 'tipo' => 'textarea', 'nivel' => 'json'],
                        ['clave' => 'profundidad', 'label' => 'Profundidad (cm)', 'tipo' => 'number', 'nivel' => 'json',
                            'validaciones' => ['min' => 0, 'max' => 100]],
                    ]],
                    ['clave' => 'infeccion', 'nombre' => 'Signos de infección y piel circundante', 'requerida' => false, 'campos' => [
                        ['clave' => 'signos_infeccion', 'label' => 'Signos de infección', 'tipo' => 'multiselect', 'nivel' => 'json',
                            'opciones' => ['items' => [
                                ['valor' => 'eritema', 'label' => 'Eritema'],
                                ['valor' => 'calor', 'label' => 'Calor local'],
                                ['valor' => 'edema', 'label' => 'Edema'],
                                ['valor' => 'dolor', 'label' => 'Dolor'],
                                ['valor' => 'exudado_purulento', 'label' => 'Exudado purulento'],
                                ['valor' => 'ninguno', 'label' => 'Sin signos de infección'],
                            ]]],
                        ['clave' => 'piel_circundante', 'label' => 'Piel circundante', 'tipo' => 'textarea', 'nivel' => 'json'],
                    ]],
                    ['clave' => 'olor', 'nombre' => 'Olor', 'requerida' => false, 'campos' => [
                        ['clave' => 'olor', 'label' => 'Olor de la herida', 'tipo' => 'radio', 'nivel' => 'json',
                            'opciones' => ['items' => [
                                ['valor' => 'sin_olor', 'label' => 'Sin olor'],
                                ['valor' => 'leve', 'label' => 'Con olor leve'],
                                ['valor' => 'fetido', 'label' => 'Fétido'],
                            ]]],
                    ]],
                    ['clave' => 'dolor', 'nombre' => 'Escala de dolor', 'requerida' => false, 'campos' => [
                        ['clave' => 'escala_dolor', 'label' => 'Escala de dolor (0-10)', 'tipo' => 'escala', 'nivel' => 'json',
                            'validaciones' => ['min' => 0, 'max' => 10]],
                    ]],
                    ['clave' => 'observaciones', 'nombre' => 'Observaciones', 'requerida' => false, 'campos' => [
                        ['clave' => 'observacion', 'label' => 'Observaciones', 'tipo' => 'textarea', 'nivel' => 'columna'],
                    ]],
                    ['clave' => 'examen_fisico', 'nombre' => 'Examen físico', 'requerida' => false, 'campos' => [
                        ['clave' => 'examen_fisico', 'label' => 'Examen físico', 'tipo' => 'textarea', 'nivel' => 'json'],
                    ]],
                    ['clave' => 'plan_manejo', 'nombre' => 'Plan de manejo y objetivos', 'campos' => [
                        ['clave' => 'tratamiento', 'label' => 'Plan de manejo', 'tipo' => 'textarea', 'nivel' => 'columna', 'obligatorio' => true],
                        ['clave' => 'objetivos', 'label' => 'Objetivos', 'tipo' => 'textarea', 'nivel' => 'json'],
                    ]],
                    ['clave' => 'procedimientos', 'nombre' => 'Procedimientos', 'requerida' => false, 'campos' => [
                        ['clave' => 'texto_largo', 'label' => 'Procedimiento', 'tipo' => 'text', 'nivel' => 'detalle', 'grupo' => 'procedimientos', 'obligatorio' => true],
                        ['clave' => 'codigo', 'label' => 'Código', 'tipo' => 'text', 'nivel' => 'detalle', 'grupo' => 'procedimientos'],
                        ['clave' => 'dias_asignados', 'label' => 'Días asignados', 'tipo' => 'number', 'nivel' => 'detalle', 'grupo' => 'procedimientos'],
                        ['clave' => 'observacion', 'label' => 'Observación', 'tipo' => 'text', 'nivel' => 'detalle', 'grupo' => 'procedimientos'],
                    ]],
                    ['clave' => 'evidencia', 'nombre' => 'Evidencia fotográfica', 'requerida' => false, 'campos' => [
                        ['clave' => 'evidencia_fotografica', 'label' => 'Evidencia fotográfica (se adjunta al guardar)', 'tipo' => 'imagen', 'nivel' => 'json'],
                    ]],
                    ['clave' => 'diagnosticos', 'nombre' => 'Diagnósticos', 'requerida' => false, 'campos' => [
                        ['clave' => 'diagnostico', 'label' => 'Diagnóstico CIE-10', 'tipo' => 'diagnostico', 'nivel' => 'detalle', 'grupo' => 'diagnosticos'],
                    ]],
                ],
            ],
        ];
    }
}
