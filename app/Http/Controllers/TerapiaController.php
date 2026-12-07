<?php

namespace App\Http\Controllers;
use Illuminate\Support\Facades\DB;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Models\Cita;
use App\Models\Terapia;
use App\Models\Diagnostico;
use App\Models\Diagnostico_relacionado;
use App\Models\Analisis;
use App\Models\Historia_Clinica;
use App\Http\Requests\StoreTerapiaRequest;
use App\Http\Requests\UpdateTerapiaRequest;

use Illuminate\Http\Request;
use App\Support\Acceso;
use App\Support\CitaAuditoria;
use App\Services\Clinica\AtencionEscritor;

class TerapiaController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        $query = Terapia::query();

        if (!Acceso::puedeVerTodosPacientes()) {
            $idMedico = Acceso::idProfesional();
            $query->whereIn('id_analisis', function ($sub) use ($idMedico) {
                $sub->select('analises.id')
                    ->from('analises')
                    ->join('historia__clinicas', 'analises.id_historia', '=', 'historia__clinicas.id')
                    ->join('citas', 'citas.id_paciente', '=', 'historia__clinicas.id_paciente')
                    ->where('citas.id_medico', $idMedico);
            });
        }

        $terapia = $query->get();

        return response()->json([
            'success' => true,
            'data' => $terapia
        ]);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(StoreTerapiaRequest $request)
    {
        DB::beginTransaction();

        try {
            $ids = [];
            $data = $request->all();

            // SEGURIDAD (incidente de autoría nov-2026): el profesional solo
            // escribe con su propio id (Auth::user()) y sobre pacientes/citas
            // que le están asignadas.
            $pacienteId = (int) ($data['historia']['id_paciente'] ?? 0);
            if (!$pacienteId || !Acceso::puedeVerPaciente($pacienteId)) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'No autorizado para atender a este paciente',
                ], 403);
            }
            $idMedico = Acceso::idMedicoRegistro($data['id_medico'] ?? null);
            if (!$idMedico) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Debe indicar un profesional válido (id_medico) para el registro',
                ], 422);
            }

            $historia = Historia_Clinica::where('id_paciente', $request->historia['id_paciente'])->first();
            
            // 1️⃣ Guardar Historia Clínica
            if(!$historia){
                $historia = Historia_Clinica::create($data['historia']);
            }
            
            // 2️⃣ Guardar Análisis con id_historia
            $data['Analisis']['id_historia'] = $historia->id;
            
            $analisis = Analisis::create([
                'motivo' => 'Terapia',
                'observacion' => null,
                'tratamiento' => null,
                'analisis' => null,
                'tipoAnalisis' => null,
                'id_historia' => $historia->id,
                'id_medico' => $idMedico,
                'id_servicio' => $data['id_servicio'],
            ]);
            $ids['Analisis'] = $analisis->id;
            
            $data['Terapia']['id_analisis'] = $analisis->id;
            if (!empty($data['Terapia'])) {
                $terapia = Terapia::create($data['Terapia']);
                $ids['Terapia'] = $terapia->id;
            }

            $ids['Diagnosticos'] = [];
            foreach ($data['Diagnosticos'] ?? [] as $diagnostico) {
                $nuevo = Diagnostico::create([...$diagnostico, 'id_analisis' => $analisis->id]);
                $ids['Diagnosticos'][] = $nuevo->id;
            }

            $ids['DiagnosticosCIF'] = [];
            foreach ($data['DiagnosticosCIF'] ?? [] as $diagnosticoCIF) {
                $nuevo = Diagnostico_relacionado::create([...$diagnosticoCIF, 'id_analisis' => $analisis->id]);
                $ids['DiagnosticosCIF'][] = $nuevo->id;
            }

            // 4️⃣ Actualizar estado de la Cita
            if (!empty($data['Cita'])) {
                $idCita = $data['Cita']['id'] ?? null;
                $idCita = $idCita ? (int) $idCita : null;
                if ($idCita && !Acceso::puedeAtenderCita($idCita, $pacienteId)) {
                    \Log::warning('Cita NO marcada como realizada: pertenece a otro profesional', [
                        'id_cita' => $idCita, 'usuario_id' => auth()->id(),
                    ]);
                    $idCita = null;
                }
                CitaAuditoria::marcarRealizada($idCita, $analisis->id);
            }

            // FASE 3: doble escritura al modelo híbrido (atenciones)
            app(AtencionEscritor::class)->replicar($analisis->id, 'crear');

            DB::commit();

            return response()->json([
                'success' => true, 
                'ids' => $ids,
                'data' => $terapia
            ], 200);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Error al guardar Terapia', ['exception' => $e]);
            return response()->json(['success' => false, 'message' => 'Error al guardar Terapia'], 500);
        }

    }

    /**
     * Display the specified resource.
     *
     * @param  \App\Models\Terapia  $terapia
     * @return \Illuminate\Http\Response
     */
    public function show(Terapia $terapia)
    {
        if (!Acceso::puedeVerAnalisis((int) $terapia->id_analisis)) {
            return response()->json([
                'success' => false,
                'message' => 'No autorizado para acceder a este registro',
            ], 403);
        }

        return $terapia;
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\Models\Terapia  $terapia
     * @return \Illuminate\Http\Response
     */
    public function update(UpdateTerapiaRequest $request, Terapia $terapia)
    {
        $terapia = Terapia::find($request->input('id'));

       if($terapia) {
           $terapia->objetivos = $request->objetivos;
           $terapia->fecha = $request->fecha;
           $terapia->hora = $request->hora;
           $terapia->sesion = $request->sesion;
           $terapia->evolucion = $request->evolucion;
           $terapia->save();

           // FASE 3: doble escritura (terapia editada → sincronizar con diff)
           if ($terapia->id_analisis) {
               app(AtencionEscritor::class)->replicar((int) $terapia->id_analisis, 'sincronizar');
           }

           return response()->json([
            'success' => true,
            'message' => 'Terapia actualizada exitosamente.',
            'data' => $terapia
           ]);
        };
        
        return response()->json([
            'success' => false,
            'message' => 'Terapia no valida.'
        ]);
    }


    /**
     * Remove the specified resource from storage.
     *
     * @param  \App\Models\Terapia  $terapia
     * @return \Illuminate\Http\Response
     */
    public function destroy(Terapia $terapia)
    {
        if(!$terapia){
            return response()->json([
                'success' => false,
                'message' => 'No se encontró terapia.'
            ], 404);
        }

        DB::beginTransaction();

        try {
            $analisis = Analisis::where('id', $terapia->id_analisis)->first();
            $analisis->diagnosticos()->delete();
            $analisis->enfermedad()->delete();
            $analisis->examenFisico()->delete();
            $analisis->medicamentos()->delete();
            $analisis->procedimientos()->delete();
            $terapia->delete();
            $analisis->delete();

            // FASE 3: doble escritura (registro eliminado → anular atención)
            app(AtencionEscritor::class)->replicar((int) $terapia->id_analisis, 'anular');

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Reporte de terapia eliminada exitosamente.'
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Error al eliminar Terapia', ['exception' => $e]);
            return response()->json(['success' => false, 'message' => 'Error al eliminar Terapia'], 500);
        }
    }

    public function imprimir($id)
    {
        if (!Acceso::puedeVerAnalisis((int) $id)) {
            return response()->json([
                'success' => false,
                'message' => 'No autorizado para acceder a este registro',
            ], 403);
        }

        $terapia = Terapia::where('id_analisis', $id)->first();

        $analisis = DB::table('analises')
            ->join('servicio', 'analises.id_servicio', '=', 'servicio.id')
            ->join('historia__clinicas', 'analises.id_historia', '=', 'historia__clinicas.id')
            ->select(
                'analises.*',
                'servicio.plantilla as servicio',
                'servicio.name as nombreServicio',
                'historia__clinicas.id_paciente as id_paciente'
            )
            ->where('analises.id', $terapia->id_analisis)
            ->first();

        // Paciente con su información de usuario
        $paciente = DB::table('pacientes')
            ->join('informacion_users', 'pacientes.id_infoUsuario', '=', 'informacion_users.id')
            ->join('eps', 'pacientes.id_eps', '=', 'eps.id')
            ->where('pacientes.id', $analisis->id_paciente)
            ->select('pacientes.*', 'informacion_users.*', 'eps.nombre as Eps')
            ->first();

        // Profesional con su información de usuario
        $profesional = DB::table('profesionals')
            ->join('informacion_users', 'profesionals.id_infoUsuario', '=', 'informacion_users.id')
            ->where('profesionals.id', $analisis->id_medico)
            ->select('profesionals.*', 'informacion_users.*')
            ->first();

        // Diagnósticos que coincidan con el id_analisis
        $diagnosticos = DB::table('diagnosticos')
            ->where('id_analisis', $terapia->id_analisis)
            ->get();

        $diagnosticosCIF = DB::table('diagnostico_relacionados')
            ->where('id_analisis', $terapia->id_analisis)
            ->get();

        $convenios = DB::table('paciente_has_convenios')
            ->where('id_paciente', $analisis->id_paciente)
            ->join('convenios', 'paciente_has_convenios.id_convenio', '=', 'convenios.id')
            ->select('convenios.*')
            ->first();

        $fileName = 'Terapia_' . $profesional->name . '_' . $terapia->fecha . '.pdf';

        $pdf = Pdf::loadView('pdf.terapia', compact('terapia','paciente','profesional','diagnosticos','diagnosticosCIF','analisis', 'convenios'));
        return response($pdf->output(), 200)
            ->header('Content-Type', 'application/pdf')
            ->header('Access-Control-Allow-Origin', '*')
            ->header('Access-Control-Expose-Headers', 'Content-Disposition')
            ->header('Content-Disposition', 'attachment; filename="' . $fileName . '"');
    }
}
