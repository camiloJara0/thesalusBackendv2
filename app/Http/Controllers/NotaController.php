<?php

namespace App\Http\Controllers;

use App\Models\Nota;
use App\Http\Requests\StoreNotaRequest;
use App\Http\Requests\UpdateNotaRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\Descripcion_nota;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Models\Diagnostico;
use App\Models\Paciente;
use App\Models\Profesional;
use App\Models\InformacionUser;
use App\Models\Analisis;
use App\Services\Clinica\AtencionEscritor;
use App\Support\Acceso;

class NotaController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        $query = Nota::query();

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

        $nota = $query->get();

        return response()->json([
            'success' => true,
            'data' => $nota
        ]);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(StoreNotaRequest $request)
    {
        // Crear la nueva nota
        $nota = new Nota();
        $nota->direccion = $request->direccion;
        $nota->fecha_nota = $request->fecha_nota;
        $nota->hora_nota = $request->hora_nota;
        $nota->tipoAnalisis = $request->tipoAnalisis;
        $nota->save();

        // Retornar respuesta
        return response()->json([
            'success' => true,
            'message' => 'Nota creada exitosamente.',
            'data' => $nota
        ], 201);

    }

    /**
     * Display the specified resource.
     *
     * @param  \App\Models\Nota  $nota
     * @return \Illuminate\Http\Response
     */
    public function show(Nota $nota)
    {
        if (!Acceso::puedeVerAnalisis((int) $nota->id_analisis)) {
            return response()->json([
                'success' => false,
                'message' => 'No autorizado para acceder a este registro',
            ], 403);
        }

        return $nota;
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\Models\Nota  $nota
     * @return \Illuminate\Http\Response
     */
    public function update(UpdateNotaRequest $request, Nota $nota)
    {
        DB::beginTransaction();

        try {
            $data = $request->all();
            $ids = [];

            // Actualizar nota
            $nota = Nota::where('id', $request->id)->first();

            $nota->direccion = $request->direccion;
            $nota->fecha_nota = $request->fecha_nota;
            $nota->hora_nota = $request->hora_nota;
            $nota->tipoAnalisis = $request->tipoAnalisis;
            $nota->save();

            $ids['Descripcion'] = [];

            foreach ($data['Descripcion'] ?? [] as $descripcion) {
                $nuevo = Descripcion_nota::updateOrCreate(
                    ['id' => $descripcion['id'] ?? null], // condición de búsqueda
                    [
                        'hora'        => $descripcion['hora'],
                        'descripcion' => $descripcion['descripcion'],
                        'tipo'        => $descripcion['tipo'],
                        'id_nota'     => $nota->id,
                    ]
                );

                $ids['Descripcion'][] = $nuevo->id;
            }


            // FASE 3: doble escritura (nota editada → sincronizar con diff)
            if ($nota->id_analisis) {
                app(AtencionEscritor::class)->replicar((int) $nota->id_analisis, 'sincronizar');
            }

            DB::commit();

            return response()->json([
                'success' => true, 
                'ids' => $ids,
                'data' => $nota,
            ], 200);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Error al actualizar Nota Médica', ['exception' => $e]);
            return response()->json(['success' => false, 'message' => 'Error al actualizar Notas Médicas'], 500);
        }

    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \App\Models\Nota  $nota
     * @return \Illuminate\Http\Response
     */
    public function destroy(Nota $nota)
    {
        if(!$nota){
            return response()->json([
                'success' => false,
                'message' => 'No se encontró nota.'
            ], 404);
        }

        DB::beginTransaction();

        try {
            $analisis = Analisis::where('id', $nota->id_analisis)->first();
            $analisis->diagnosticos()->delete();
            $analisis->enfermedad()->delete();
            $analisis->examenFisico()->delete();
            $analisis->medicamentos()->delete();
            $analisis->procedimientos()->delete();
            $nota->descripcionNota()->delete();
            $nota->delete();
            $analisis->delete();

            // FASE 3: doble escritura (registro eliminado → anular atención)
            app(AtencionEscritor::class)->replicar((int) $nota->id_analisis, 'anular');

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Reporte de nota medica eliminada exitosamente.'
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Error al eliminar Nota Médica', ['exception' => $e]);
            return response()->json(['success' => false, 'message' => 'Error al eliminar Nota Médica'], 500);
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

        $nota = Nota::where('id_analisis', $id)->first();

        $analisis =DB::table('analises')
            ->join('servicio', 'analises.id_servicio', '=', 'servicio.id')
            ->join('historia__clinicas', 'analises.id_historia', '=', 'historia__clinicas.id')
            ->select(
                'analises.*',
                'servicio.plantilla as servicio',
                'servicio.name as nombreServicio',
                'historia__clinicas.id_paciente as id_paciente'
            )
            ->where('analises.id', $nota->id_analisis)
            ->first();

        // Paciente con su información de usuario
        $paciente = DB::table('pacientes')
            ->join('informacion_users', 'pacientes.id_infoUsuario', '=', 'informacion_users.id')
            ->join('eps', 'pacientes.id_eps', '=', 'eps.id')
            ->where('pacientes.id', $analisis->id_paciente)
            ->select(
                'pacientes.*',
                'informacion_users.*',
                'eps.nombre as Eps' // aquí traes el nombre de la EPS con alias
            )
            ->first();

        // Profesional con su información de usuario
        $profesional = DB::table('profesionals')
            ->join('informacion_users', 'profesionals.id_infoUsuario', '=', 'informacion_users.id')
            ->where('profesionals.id', $analisis->id_medico)
            ->select('profesionals.*', 'informacion_users.*')
            ->first();

        // Diagnósticos que coincidan con el id_analisis
        $diagnosticos = DB::table('diagnosticos')
            ->where('id_analisis', $nota->id_analisis)
            ->get();

        $descripcion = DB::table('descripcion_nota')
            ->where('id_nota', $nota->id)
            ->get();

        $convenios = DB::table('paciente_has_convenios')
            ->where('id_paciente', $analisis->id_paciente)
            ->join('convenios', 'paciente_has_convenios.id_convenio', '=', 'convenios.id')
            ->select('convenios.*')
            ->first();
        $fileName = 'Nota_' . $profesional->name . '_' . $nota->fecha_nota . '.pdf';

        $pdf = Pdf::loadView('pdf.nota', compact('nota','paciente','profesional','diagnosticos','descripcion','analisis', 'convenios'));
        return response($pdf->output(), 200)
            ->header('Content-Type', 'application/pdf')
            ->header('Access-Control-Allow-Origin', '*')
            ->header('Access-Control-Expose-Headers', 'Content-Disposition')
            ->header('Content-Disposition', 'attachment; filename="' . $fileName . '"');

        // return $pdf->stream('nota.pdf'); // mostrar en navegador
        // return $pdf->download('nota.pdf'); // descargar directamente
    }

}
