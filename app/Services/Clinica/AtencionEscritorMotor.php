<?php

namespace App\Services\Clinica;

use App\Http\Controllers\Controller;
use App\Models\PlantillaCampo;
use App\Models\ServicioClinico;
use App\Models\Atencion;
use App\Models\AtencionDetalle;
use App\Models\AtencionAdjunto;
use App\Services\Clinica\AtencionEscritor;
use App\Support\Acceso;
use App\Support\Audit;
use App\Support\CitaAuditoria;
use App\Models\Historia_Clinica;
use App\Models\Analisis;
use App\Models\Diagnostico;
use App\Models\Diagnostico_relacionado;
use App\Models\Examen_fisico;
use App\Models\Nota;
use App\Models\Descripcion_nota;
use App\Models\Terapia;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * MOTOR DE ESCRITURA DEL MODELO HÍBRIDO (invverso de la Fase 3).
 *
 * POST /v1/atenciones/guardar
 *   { historia:{id_paciente}, id_servicio, id_cita?, valores:{clave:valor},
 *     diagnosticos?:[], diagnosticos_cif?:[], detalles?:{grupo:[filas]}, adjuntos?:[] }
 *
 * Flujo: valida contra la plantilla vigente del servicio → escribe el espejo
 * legacy (analises + hijos según plantilla: notas/terapia/examen/planes) →
 * AtencionEscritor replica al modelo híbrido → inserta grupos no legacy →
 * adjuntos (metadatos S3) → auditoría. Todo en UNA transacción.
 */
class AtencionEscritorMotor
{
    /** Claves de plantilla que mapean a columnas canónicas. */
    public const CANONICAS = [
        'motivo' => 'motivo', 'analisis' => 'analisis', 'observacion' => 'observacion',
        'tratamiento' => 'tratamiento', 'sesion' => 'sesion', 'evolucion' => 'evolucion',
        'fecha_nota' => 'fecha', 'hora_nota' => 'hora',
        'fecha_terapia' => 'fecha', 'hora_terapia' => 'hora',
    ];

    public static function guardar(Request $request): array
    {
        $datos = $request->validate([
            'historia.id_paciente' => 'required|exists:pacientes,id',
            'id_servicio' => 'required|exists:servicio,id',
            'id_cita' => 'nullable|exists:citas,id',
            'valores' => 'required|array',
            'diagnosticos' => 'nullable|array',
            'diagnosticos_cif' => 'nullable|array',
            'detalles' => 'nullable|array',
            'adjuntos' => 'nullable|array',
            'motivo_edicion' => 'nullable|string|max:255',
            // BORRADORES: una atención puede guardarse incompleta (estado
            // 'borrador', sin espejo legacy ni id_analisis) y finalizarse
            // después; solo el profesional que la creó puede editarla.
            'estado' => 'nullable|in:borrador,final',
            'id_atencion' => 'nullable|integer|exists:atenciones,id',
        ]);

        $pacienteId = (int) $datos['historia']['id_paciente'];

        if (!Acceso::puedeVerPaciente($pacienteId)) {
            return ['error' => ['No autorizado para atender a este paciente', 403]];
        }

        $servicioClinico = ServicioClinico::with('plantillaVersion.secciones.campos')
            ->where('id_servicio_legacy', $datos['id_servicio'])->first();

        if (!$servicioClinico || !$servicioClinico->plantillaVersion) {
            return ['error' => ['El servicio no tiene una plantilla configurada', 404]];
        }

        $valores = $datos['valores'];
        $detalles = $datos['detalles'] ?? [];

        // Resolución del profesional: los Profesionales atienden con su propio
        // id (Auth::user(), NUNCA el valor del frontend); los Admin/SuperAdmin
        // deben indicarlo explícitamente.
        if ($request->user()->rol === 'Profesional') {
            $idProfesional = Acceso::idProfesional();
        } else {
            $idProfesional = $valores['id_profesional'] ?? null;
        }

        if (!$idProfesional || !DB::table('profesionals')->where('id', $idProfesional)->exists()) {
            return ['error' => ['Debe indicar un profesional válido (id_profesional) para la atención', 422]];
        }

        // SEGURIDAD DE AUTORÍA: la cita debe estar asignada al profesional que
        // registra (Admin/SuperAdmin pasan sin restricción).
        if (!empty($datos['id_cita']) && !Acceso::puedeAtenderCita((int) $datos['id_cita'], $pacienteId)) {
            return ['error' => ['La cita no está asignada a usted; no puede registrar en ella', 403]];
        }

        // ── Borrador en edición / finalización desde borrador ──
        $borrador = null;
        if (!empty($datos['id_atencion'])) {
            $borrador = Atencion::withTrashed()->find($datos['id_atencion']);

            if (!$borrador) {
                return ['error' => ['El borrador indicado no existe', 404]];
            }
            if ($borrador->estado !== 'borrador') {
                return ['error' => ['Solo se pueden editar atenciones en borrador', 422]];
            }
            if ($borrador->id_analisis) {
                return ['error' => ['El borrador ya fue finalizado', 422]];
            }
            if ($request->user()->rol === 'Profesional'
                && (int) $borrador->created_by !== (int) $request->user()->id) {
                return ['error' => ['Solo el profesional que creó el borrador puede editarlo', 403]];
            }
        }

        \Log::debug('DEBUG borrador guard', ['id_atencion' => $datos['id_atencion'] ?? null, 'borrador_created_by' => $borrador?->created_by, 'request_user_id' => $request->user()?->id, 'rol' => $request->user()?->rol]);
        $estado = $datos['estado'] ?? 'final';

        // ── GUARDAR COMO BORRADOR: sin validación de cierre, sin espejo legacy ──
        if ($estado === 'borrador') {
            return self::guardarBorrador($datos, $valores, $detalles, $servicioClinico, $idProfesional, $borrador);
        }

        // ── Validación contra la plantilla ──
        $campos = $servicioClinico->plantillaVersion->secciones->flatMap(fn ($s) => $s->campos ?? collect());
        $errores = self::validarPlantilla($campos, $valores, $detalles);
        if ($errores) {
            return ['error' => [$errores, 422]];
        }

        DB::beginTransaction();
        try {
            $historia = Historia_Clinica::firstOrCreate(
                ['id_paciente' => $pacienteId],
                ['fecha_historia' => substr((string) ($valores['fecha_nota'] ?? $valores['fecha_terapia'] ?? now()->toDateString()), 0, 10)]
            );

            $plantilla = $servicioClinico->plantillaVersion->plantilla->codigo;

            // ── 1. Espejo legacy: analises ──
            $analisis = Analisis::create([
                'motivo' => $valores['motivo'] ?? $plantilla ?? null,
                'analisis' => $valores['analisis'] ?? null,
                'observacion' => $valores['observacion'] ?? null,
                'tratamiento' => $valores['tratamiento'] ?? null,
                'tipoAnalisis' => $valores['tipo_analisis'] ?? null,
                'id_historia' => $historia->id,
                'id_medico' => $idProfesional,
                'id_servicio' => $datos['id_servicio'],
            ]);

            // ── 2. Hijos legacy según la plantilla ──
            $fecha = $valores['fecha_nota'] ?? $valores['fecha_terapia'] ?? $historia->fecha_historia;
            $hora = $valores['hora_nota'] ?? $valores['hora_terapia'] ?? null;

            if ($plantilla === 'nota_enfermeria') {
                $nota = Nota::create([
                    'direccion' => $valores['direccion'] ?? 'n/a',
                    'fecha_nota' => $fecha,
                    'hora_nota' => $hora,
                    'tipoAnalisis' => $valores['tipo_analisis'] ?? null,
                    'id_analisis' => $analisis->id,
                ]);

                foreach ($detalles['actividades'] ?? [] as $i => $act) {
                    Descripcion_nota::create([
                        'id_nota' => $nota->id,
                        'descripcion' => $act['texto_largo'] ?? $act['texto'] ?? '',
                        'hora' => $act['hora'] ?? null,
                        'tipo' => $act['tipo'] ?? 'actividades',
                    ]);
                }
            }

            if ($plantilla === 'terapia_fisica') {
                Terapia::create([
                    'objetivos' => $valores['objetivos'] ?? null,
                    'fecha' => $fecha,
                    'hora' => $hora,
                    'sesion' => $valores['sesion'] ?? null,
                    'evolucion' => $valores['evolucion'] ?? null,
                    'id_procedimiento' => $valores['id_procedimiento'] ?? null,
                    'id_analisis' => $analisis->id,
                ]);
            }

            if (in_array($plantilla, ['medicina_general', 'evolucion_clinica']) && isset($valores['examen_fisico'])) {
                Examen_fisico::create([
                    'peso' => $valores['examen_fisico']['peso'] ?? 0,
                    'altura' => $valores['examen_fisico']['altura'] ?? 0,
                    'otros' => $valores['examen_fisico']['otros'] ?? null,
                    'signosVitales' => $valores['examen_fisico']['signosVitales'] ?? [],
                    'id_analisis' => $analisis->id,
                ]);
            }

            foreach ($datos['diagnosticos'] ?? [] as $dx) {
                Diagnostico::create([
                    'descripcion' => $dx['descripcion'],
                    'codigo' => $dx['codigo'],
                    'id_analisis' => $analisis->id,
                    'id_paciente' => $pacienteId,
                ]);
            }

            foreach ($datos['diagnosticos_cif'] ?? [] as $dx) {
                Diagnostico_relacionado::create([
                    'descripcion' => $dx['descripcion'],
                    'codigo' => $dx['codigo'],
                    'id_analisis' => $analisis->id,
                ]);
            }

            // Medicamentos/procedimientos legacy (tablas de primera clase)
            foreach ($detalles['medicamentos'] ?? [] as $m) {
                DB::table('plan_manejo_medicamentos')->insert([
                    'id_analisis' => $analisis->id,
                    'medicamento' => $m['texto_largo'] ?? $m['texto'] ?? '',
                    'codigo' => $m['codigo'] ?? null,
                    'dosis' => $m['dosis'] ?? 'N/A',
                    'cantidad' => $m['cantidad'] ?? null,
                    'observacion' => $m['observacion'] ?? null,
                    'id_paciente' => $pacienteId,
                    'id_medico' => $analisis->id_medico,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            foreach ($detalles['procedimientos'] ?? [] as $p) {
                DB::table('plan_manejo_procedimientos')->insert([
                    'id_analisis' => $analisis->id,
                    'procedimiento' => $p['texto_largo'] ?? $p['texto'] ?? '',
                    'codigo' => $p['codigo'] ?? null,
                    'observacion' => $p['observacion'] ?? null,
                    'dias_asignados' => $p['dias_asignados'] ?? 0,
                    'id_medico' => $analisis->id_medico,
                    'id_paciente' => $pacienteId,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            // ── 3. Cita ──
            CitaAuditoria::marcarRealizada($datos['id_cita'] ?? null, $analisis->id);

            // ── 4. Réplica al modelo híbrido (Fase 3, inversa) ──
            $escritor = app(AtencionEscritor::class);
            $atencion = $escritor->crear($analisis->id);

            if (!$atencion) {
                throw new \RuntimeException('La réplica al modelo híbrido falló');
            }

            // Fusionar los valores del motor (grupos JSON sin espejo legacy:
            // escalas, checklists, campos propios de la plantilla) sobre los
            // que el escritor reconstruyó desde las tablas legacy.
            $canonicas = array_flip(['motivo', 'analisis', 'observacion', 'tratamiento',
                'sesion', 'evolucion', 'fecha_nota', 'hora_nota', 'fecha_terapia',
                'hora_terapia', 'tipo_analisis', 'id_profesional']);
            $extras = array_diff_key($valores, $canonicas);
            if ($extras) {
                $atencion->refresh();
                $atencion->valores = array_merge($atencion->valores ?? [], $extras);
                $atencion->save();
            }

            // ── 5. Grupos NO legacy (escalas, checklists, etc.): solo en el modelo nuevo ──
            $gruposEstandar = AtencionEscritor::GRUPOS;
            $filas = [];
            $ts = now();

            foreach ($detalles as $grupo => $rows) {
                if (in_array($grupo, $gruposEstandar)) continue;

                foreach ($rows as $i => $row) {
                    $filas[] = [
                        'id_atencion' => $atencion->id,
                        'grupo' => $grupo,
                        'clave' => $row['clave'] ?? $grupo,
                        'orden' => $i,
                        'texto' => isset($row['texto']) ? mb_substr((string) $row['texto'], 0, 255) : null,
                        'texto_largo' => $row['texto_largo'] ?? null,
                        'numero' => $row['numero'] ?? null,
                        'fecha' => $row['fecha'] ?? null,
                        'hora' => $row['hora'] ?? null,
                        'booleano' => $row['booleano'] ?? null,
                        'extras' => json_encode(array_diff_key($row, array_flip([
                            'texto', 'texto_largo', 'numero', 'fecha', 'hora', 'booleano', 'clave',
                        ])), JSON_UNESCAPED_UNICODE),
                        'created_at' => $ts, 'updated_at' => $ts,
                    ];
                }
            }

            // ── Finalización desde borrador: se descarta el borrador previo ──
            if ($borrador) {
                DB::table('atencion_detalles')->where('id_atencion', $borrador->id)->delete();
                $borrador->estado = 'anulado';
                $borrador->save();
                $borrador->delete();
            }

            DB::commit();

            // ── 6. Adjuntos (metadatos; el binario ya está en S3) ──
            foreach ($datos['adjuntos'] ?? [] as $adj) {
                AtencionAdjunto::create([
                    'id_atencion' => $atencion->id,
                    'tipo' => $adj['tipo'] ?? 'archivo',
                    'ruta' => $adj['ruta'],
                    'nombre_original' => $adj['nombre_original'] ?? null,
                    'mime' => $adj['mime'] ?? null,
                    'tamano_bytes' => $adj['tamano_bytes'] ?? null,
                    'descripcion' => $adj['descripcion'] ?? null,
                ]);
            }

            DB::commit();

            Audit::log($borrador ? 'atencion.motor.borrador_finalizado' : 'atencion.motor.creada', [
                'modelo' => 'atenciones', 'modelo_id' => $atencion->id,
                'descripcion' => "Atención registrada vía motor de plantillas ({$servicioClinico->nombre})",
                'datos' => [
                    'plantilla' => $plantilla,
                    'id_analisis' => $analisis->id,
                    'borrador_id' => $borrador?->id,
                ],
            ]);

            return ['data' => [
                'success' => true,
                'message' => 'Atención registrada correctamente',
                'ids' => [
                    'Historia' => $historia->id,
                    'Analisis' => $analisis->id,
                    'Atencion' => $atencion->id,
                    'Plantilla' => "{$servicioClinico->plantillaVersion->plantilla->codigo} v{$servicioClinico->plantillaVersion->version}",
                ],
            ]];
        } catch (\Throwable $e) {
            DB::rollBack();
            \Log::error('Error en el motor de atenciones', ['exception' => $e]);
            return ['error' => ['No se pudo registrar la atención', 500]];
        }
    }

    // ══════════════ Borradores ══════════════

    /**
     * GUARDAR BORRADOR: la atención queda en `atenciones` con estado 'borrador'
     * y SIN id_analisis (no genera espejo legacy ni marca la cita Realizada),
     * por lo que NO aparece en consultas/exportaciones actuales (que parten de
     * analises / atenciones con id_analisis). Solo el profesional que lo creó
     * (created_by) puede editarlo o finalizarlo.
     */
    private static function guardarBorrador(array $datos, array $valores, array $detalles, ServicioClinico $servicioClinico, int $idProfesional, ?Atencion $borrador = null): array
    {
        DB::beginTransaction();
        try {
            $pacienteId = (int) $datos['historia']['id_paciente'];

            $historia = Historia_Clinica::firstOrCreate(
                ['id_paciente' => $pacienteId],
                ['fecha_historia' => substr((string) ($valores['fecha_nota'] ?? $valores['fecha_terapia'] ?? now()->toDateString()), 0, 10)]
            );

            $fecha = $valores['fecha_nota'] ?? $valores['fecha_terapia'] ?? $valores['fecha_cuidado'] ?? $valores['fecha_herida'] ?? null;
            $hora = $valores['hora_nota'] ?? $valores['hora_terapia'] ?? null;

            // Borradores de plantillas LEGACY (Terapia/Nota): el frontend guarda
            // el espejo del formulario en valores._legacy (fecha/hora anidadas)
            $legacy = $valores['_legacy'] ?? [];
            $fecha ??= $legacy['Terapia']['fecha'] ?? $legacy['Nota']['fecha_nota'] ?? null;
            $hora ??= $legacy['Terapia']['hora'] ?? $legacy['Nota']['hora_nota'] ?? null;

            // Diagnósticos se conservan dentro de valores._borrador para
            // pre-llenar el formulario al editar (se reenvían al finalizar).
            $valoresBorrador = array_diff_key($valores, array_flip(['id_profesional']));
            if (!empty($datos['diagnosticos']) || !empty($datos['diagnosticos_cif'])) {
                $valoresBorrador['_borrador'] = [
                    'diagnosticos' => $datos['diagnosticos'] ?? [],
                    'diagnosticos_cif' => $datos['diagnosticos_cif'] ?? [],
                ];
            }

            $resumen = self::construirResumenBorrador($valores, $servicioClinico);

            if ($borrador) {
                // EDITAR borrador existente (solo el creador llegó hasta aquí)
                $borrador->fill([
                    // id_servicio apunta al catálogo `servicios` (ServicioClinico);
                    // el frontend envía el id LEGACY (`servicio`), que ya fue
                    // resuelto arriba en $servicioClinico.
                    'id_servicio' => $servicioClinico->id,
                    'id_plantilla_version' => $servicioClinico->id_plantilla_version_actual,
                    'id_cita' => $datos['id_cita'] ?? $borrador->id_cita,
                    'fecha_atencion' => $fecha,
                    'hora_atencion' => $hora,
                    'motivo' => $valores['motivo'] ?? $borrador->motivo,
                    'observacion' => $valores['observacion'] ?? $borrador->observacion,
                    'resumen' => $resumen,
                    'valores' => $valoresBorrador,
                    'updated_by' => auth()->id(),
                ])->save();

                $atencion = $borrador;
                $accion = 'atencion.motor.borrador_actualizado';
            } else {
                $atencion = Atencion::create([
                    'id_historia' => $historia->id,
                    'id_paciente' => $pacienteId,
                    'id_profesional' => $idProfesional,
                    // Catálogo `servicios` (ServicioClinico), no el id legacy
                    'id_servicio' => $servicioClinico->id,
                    'id_plantilla_version' => $servicioClinico->id_plantilla_version_actual,
                    'id_cita' => $datos['id_cita'] ?? null,
                    'fecha_atencion' => $fecha,
                    'hora_atencion' => $hora,
                    'motivo' => $valores['motivo'] ?? null,
                    'observacion' => $valores['observacion'] ?? null,
                    'resumen' => $resumen,
                    'valores' => $valoresBorrador,
                    'estado' => 'borrador',
                    'created_by' => auth()->id(),
                    'updated_by' => auth()->id(),
                ]);
                $accion = 'atencion.motor.borrador_creado';
            }

            // Detalles no legacy: se reconstruyen por completo en cada guardado
            AtencionDetalle::where('id_atencion', $atencion->id)
                ->whereNotIn('grupo', AtencionEscritor::GRUPOS)
                ->delete();

            $gruposEstandar = AtencionEscritor::GRUPOS;
            $filas = [];
            $ts = now();

            foreach ($detalles as $grupo => $rows) {
                if (in_array($grupo, $gruposEstandar)) continue;

                foreach ($rows as $i => $row) {
                    $filas[] = [
                        'id_atencion' => $atencion->id,
                        'grupo' => $grupo,
                        'clave' => $row['clave'] ?? $grupo,
                        'orden' => $i,
                        'texto' => isset($row['texto']) ? mb_substr((string) $row['texto'], 0, 255) : null,
                        'texto_largo' => $row['texto_largo'] ?? null,
                        'numero' => $row['numero'] ?? null,
                        'fecha' => $row['fecha'] ?? null,
                        'hora' => $row['hora'] ?? null,
                        'booleano' => $row['booleano'] ?? null,
                        'extras' => json_encode(array_diff_key($row, array_flip([
                            'texto', 'texto_largo', 'numero', 'fecha', 'hora', 'booleano', 'clave',
                        ])), JSON_UNESCAPED_UNICODE),
                        'created_at' => $ts, 'updated_at' => $ts,
                    ];
                }
            }

            foreach (array_chunk($filas, 500) as $lote) {
                DB::table('atencion_detalles')->insert($lote);
            }

            DB::commit();

            Audit::log($accion, [
                'modelo' => 'atenciones', 'modelo_id' => $atencion->id,
                'descripcion' => "Borrador de atención del motor de plantillas ({$servicioClinico->nombre})",
                'datos' => ['plantilla' => $servicioClinico->plantillaVersion->plantilla->codigo],
            ]);

            return ['data' => [
                'success' => true,
                'message' => 'Borrador guardado correctamente',
                'borrador' => true,
                'ids' => [
                    'Historia' => $historia->id,
                    'Atencion' => $atencion->id,
                    'Plantilla' => "{$servicioClinico->plantillaVersion->plantilla->codigo} v{$servicioClinico->plantillaVersion->version}",
                ],
            ]];
        } catch (\Throwable $e) {
            DB::rollBack();
            \Log::error('Error guardando borrador de atención', ['exception' => $e]);
            return ['error' => ['No se pudo guardar el borrador de la atención', 500]];
        }
    }

    private static function construirResumenBorrador(array $valores, ServicioClinico $servicioClinico): ?string
    {
        $base = $valores['evolucion'] ?? $valores['observacion'] ?? $valores['cuidados_observacion']
            ?? $valores['observaciones'] ?? $valores['motivo'] ?? $servicioClinico->nombre;

        return $base ? mb_substr(strip_tags((string) $base), 0, 500) : null;
    }

    // ══════════════ Validación contra la plantilla ══════════════

    public static function validarPlantilla($campos, array $valores, array $detalles): array
    {
        $errores = [];

        foreach ($campos as $campo) {
            if (self::evaluar($campo->visible_si ?? [], $valores) === false) {
                continue; // campo oculto: no obligatorio
            }

            $obligatorio = $campo->obligatorio
                || (self::evaluar($campo->obligatorio_si ?? [], $valores) === true);

            $valor = $campo->nivel_extraccion === 'detalle'
                ? ($detalles[$campo->grupo_clave ?? ''] ?? null)
                : ($valores[$campo->clave] ?? null);

            $vacio = self::valorVacio($valor);

            if ($obligatorio && $vacio) {
                $errores[] = "{$campo->label} es obligatorio";
                continue;
            }

            if ($vacio) continue;

            // Validaciones declarativas
            $val = $campo->validaciones ?? [];
            if ($campo->tipo === 'number') {
                if (!is_numeric($valor)) $errores[] = "{$campo->label} debe ser numérico";
                elseif (isset($val['min']) && $valor < $val['min']) $errores[] = "{$campo->label} no puede ser menor a {$val['min']}";
                elseif (isset($val['max']) && $valor > $val['max']) $errores[] = "{$campo->label} no puede ser mayor a {$val['max']}";
            }

            if (in_array($campo->tipo, ['text', 'textarea']) && isset($val['longitud']) && mb_strlen((string) $valor) > $val['longitud']) {
                $errores[] = "{$campo->label} supera la longitud máxima ({$val['longitud']})";
            }

            if (in_array($campo->tipo, ['select', 'radio']) && !empty($val['items'])) {
                $permitidos = array_map(fn ($i) => $i['valor'] ?? $i['value'] ?? null, $val['items']);
                if ($permitidos && !in_array($valor, $permitidos, true)) {
                    $errores[] = "{$campo->label} tiene un valor no permitido";
                }
            }
        }

        return $errores;
    }

    /** Evaluador de reglas declarativas (visible_si / obligatorio_si). */
    public static function evaluar(array $regla, array $valores): ?bool
    {
        if (empty($regla) || !isset($regla['campo'])) return null;

        $valor = $valores[$regla['campo']] ?? null;

        return match ($regla['op'] ?? 'es_verdadero') {
            'es_verdadero' => (bool) $valor,
            'igual' => $valor == ($regla['valores'] ?? $regla['valor'] ?? null),
            'no_igual' => $valor != ($regla['valores'] ?? $regla['valor'] ?? null),
            'en' => in_array($valor, (array) ($regla['valores'] ?? []), false),
            'mayor_que' => is_numeric($valor) && $valor > ($regla['valor'] ?? 0),
            'menor_que' => is_numeric($valor) && $valor < ($regla['valor'] ?? 0),
            'no_vacio' => !self::valorVacio($valor),
            'entre' => is_numeric($valor) && $valor >= ($regla['desde'] ?? -INF) && $valor <= ($regla['hasta'] ?? INF),
            default => null,
        };
    }

    private static function valorVacio($valor): bool
    {
        if (is_array($valor)) {
            return count($valor) === 0;
        }
        return $valor === null || $valor === '' || $valor === false;
    }
}
