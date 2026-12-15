<?php

namespace App\Http\Controllers;

use App\Models\Analisis;
use App\Models\Atencion;
use App\Models\Examen_fisico;
use App\Http\Requests\StoreAnalisisRequest;
use App\Http\Requests\UpdateAnalisisRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Request;
use App\Services\Clinica\AtencionEscritor;

class AnalisisController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        $analisis = DB::table('analises')
        ->join('servicio', 'analises.id_servicio', '=', 'servicio.id')
        ->join('historia__clinicas', 'analises.id_historia', '=', 'historia__clinicas.id')
        ->select(
            'analises.*',
            'servicio.plantilla as servicio',
            'servicio.name as nombreServicio',
            'historia__clinicas.id_paciente as id_paciente'
        )
        ->get();
        // $analisis = Analisis::with('servicio', 'historia', 'diagnosticos', 'enfermedad', 'examenFisico', 'medicamentos', 'procedimientos', 'nota', 'terapia')->get();
        
        return response()->json([
            'success' => true,
            'data' => $analisis
        ]);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(StoreAnalisisRequest $request)
    {
        // Crear el registro campo por campo
        // $analisis = new Analisis();
        // $analisis->id_historia = $request->id_historia;
        // $analisis->id_medico = $request->id_medico;
        // $analisis->analisis = $request->analisis;
        // $analisis->observacion = $request->observacion;
        // $analisis->motivo = $request->motivo;
        // $analisis->tipoAnalisis = $request->tipoAnalisis;
        // $analisis->tratamiento = $request->tratamiento;
        // $analisis->save();

        // FASE 3: doble escritura al modelo híbrido (atenciones)
        // app(AtencionEscritor::class)->replicar($analisis->id, 'crear');

        // Respuesta
        // return response()->json([
        //     'message' => 'Análisis registrado exitosamente.',
        //     'data' => $analisis
        // ], 201);

    }

    /**
     * Display the specified resource.
     *
     * @param  \App\Models\Analisis  $analisis
     * @return \Illuminate\Http\Response
     */
    public function show(Analisis $analisis)
    {
        return $analisis;
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\Models\Analisis  $analisis
     * @return \Illuminate\Http\Response
     */
    public function update(UpdateAnalisisRequest $request, Analisis $analisis)
    {
        $analisis = Analisis::where('id', $request->id)->first();
        if($analisis){
            // Valores previos de la atención: base del merge extendido (la
            // doble escritura reconstruye `valores` desde el legacy y las
            // claves no replicadas del motor se perderían)
            $previos = Atencion::where('id_analisis', $analisis->id)->value('valores');
            $valoresPrevios = is_array($previos)
                ? $previos
                : (json_decode((string) ($previos ?? 'null'), true) ?: []);

            $analisis->analisis = $request->analisis;
            $analisis->observacion = $request->observacion;
            $analisis->motivo = $request->motivo;
            $analisis->tipoAnalisis = $request->tipoAnalisis;
            $analisis->tratamiento = $request->tratamiento;
            $analisis->save();

            // FASE 3: doble escritura (sincronización con diff de revisión)
            app(AtencionEscritor::class)->replicar($analisis->id, 'sincronizar');

            // Actualización extendida del formulario de actualizar: campos
            // propios de la plantilla (valores JSON), fecha/hora de registro
            // y examen físico. VA DESPUÉS del replicar: la doble escritura
            // reconstruye `valores` desde el legacy y sobrescribiría estos cambios.
            $this->sincronizarAtencion($analisis->id, $request, $valoresPrevios);
        }

        // Respuesta
        return response()->json([
            'success' => true,
            'message' => 'Análisis actualizado exitosamente.',
            'data' => $analisis
        ], 200);
    }

    /**
     * Sincroniza en la atención (modelo híbrido) los campos editables del
     * formulario de ACTUALIZAR: `valores_plantilla` (JSON de atenciones.valores,
     * con claves aplanadas `grupo__sub` que se re-ensamblan anidadas) y el
     * examen físico (tabla examen_fisicos). La fecha/hora del registro se
     * espeja desde las claves canónicas (fecha_cuidado/fecha_valoracion/
     * fecha_registro) al columns fecha_atencion/hora_atencion.
     */
    private function sincronizarAtencion(int $idAnalisis, Request $request, array $valoresPrevios = []): void
    {
        try {
            $atencion = Atencion::where('id_analisis', $idAnalisis)
                ->where('estado', 'final')
                ->first();

            if (!$atencion) {
                return;
            }

            $extra = $request->input('valores_plantilla');
            $examen = $request->input('ExamenFisico');

            if (!is_array($extra) && !is_array($examen)) {
                return;
            }

            // Base: valores previos del registro (conserva claves del motor
            // que la reconstrucción del legacy no replica)
            $valores = $valoresPrevios ?: ($atencion->valores ?? []);

            if (is_array($extra)) {
                foreach ($extra as $clave => $valor) {
                    if (is_string($clave) && str_contains($clave, '__')) {
                        [$grupo, $sub] = explode('__', $clave, 2);
                        $valores[$grupo] = is_array($valores[$grupo] ?? null) ? $valores[$grupo] : [];
                        $valores[$grupo][$sub] = $valor;
                    } else {
                        $valores[$clave] = $valor;
                    }
                }
            }

            $atencion->valores = $valores;

            // Fecha/hora del registro: claves canónicas (prioridad FechaRegistro)
            foreach (['fecha_cuidado', 'fecha_valoracion', 'fecha_registro'] as $clave) {
                if (!empty($valores[$clave])) {
                    $atencion->fecha_atencion = $valores[$clave];
                    if (!empty($valores['hora_' . ($clave === 'fecha_cuidado' ? 'cuidado' : ($clave === 'fecha_valoracion' ? 'valoracion' : 'registro'))])) {
                        $atencion->hora_atencion = $valores['hora_cuidado']
                            ?? $valores['hora_valoracion']
                            ?? $valores['hora_registro'];
                    }
                    break;
                }
            }

            $atencion->save();

            // Examen físico (tabla legacy, espejo del motor)
            if (is_array($examen)) {
                $registro = Examen_fisico::where('id_analisis', $idAnalisis)->first();
                if ($registro) {
                    $registro->peso = $examen['peso'] ?? $registro->peso;
                    $registro->altura = $examen['altura'] ?? $registro->altura;
                    $registro->otros = $examen['otros'] ?? $registro->otros;
                    if (!empty($examen['signosVitales'])) {
                        $registro->signosVitales = $examen['signosVitales'];
                    }
                    $registro->save();
                }
            }
        } catch (\Throwable $e) {
            // No rompe la actualización legacy si la sincronización híbrida falla
            Log::warning('sincronizarAtencion falló (actualización de análisis)', [
                'id_analisis' => $idAnalisis,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \App\Models\Analisis  $analisis
     * @return \Illuminate\Http\Response
     */
    public function destroy(Analisis $analisis)
    {
        if(!$analisis){
            return response()->json([
                'success' => false,
                'message' => 'No se encontró análisis.'
            ], 404);
        }

        DB::beginTransaction();

        try {
            // REGLA: una cita NO puede quedar 'Realizada' sin el análisis que
            // la justifica. La FK citas.id_analisis es ON DELETE SET NULL:
            // al eliminar el análisis, la cita vinculada debe volver a
            // 'Inactiva' (pendiente) y auditar la reversión.
            Cita::where('id_analisis', $analisis->id)
                ->where('estado', 'Realizada')
                ->get()
                ->each(function ($cita) {
                    $cita->estado = 'Inactiva';
                    $cita->id_analisis = null;
                    $cita->save();
                    CitaAuditoria::registrar($cita, 'cancelada', 'Realizada', 'Inactiva', 'Análisis eliminado: la cita vuelve a pendiente');
                });

            $analisis->diagnosticos()->delete();
            $analisis->enfermedad()->delete();
            $analisis->examenFisico()->delete();
            $analisis->medicamentos()->delete();
            $analisis->procedimientos()->delete();
            $analisis->nota()->delete();
            $analisis->terapia()->delete();
            $analisis->delete();

            // FASE 3: doble escritura (registro eliminado → anular atención)
            app(AtencionEscritor::class)->replicar($analisis->id, 'anular');

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Análisis eliminado exitosamente.'
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Error al eliminar Análisis', ['exception' => $e]);
            return response()->json(['success' => false, 'message' => 'Error al eliminar Análisis'], 500);
        }
    }
}
