<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\DB;
use Barryvdh\DomPDF\Facade\Pdf;
use Clegginabox\PDFMerger\PDFMerger;
use App\Models\Historia_Clinica;
use App\Models\Analisis;
use App\Models\Plan_manejo_medicamento;
use App\Models\Plan_manejo_equipo;
use App\Models\Plan_manejo_insumo;
use App\Models\Historial_insumoprestado;
use Illuminate\Http\Request;
use App\Models\Movimiento;
use App\Models\Insumo;
use App\Services\Clinica\AtencionEscritor;

class PlanManejoMedicamentoController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        $medicamentos = Plan_manejo_medicamento::get();
        return response()->json([
            'success' => true,
            'data' => $medicamentos
        ]);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */

    public function store(Request $request)
    {
        $data = $request->all();

        $planes        = [];
        $equipos       = [];
        $medicamentos  = [];
        $pdfCOMODATO   = false;
        $pdfMEDICAMENTO= false;
        $pdfCount      = 0; // contador de PDFs agregados

        DB::beginTransaction();

        try {

            if (!empty($data['Plan_manejo_medicamentos'])) {
                $planes['Plan_manejo_medicamentos'] = [];

                foreach ($data['Plan_manejo_medicamentos'] as $item) {
                    $insumo = Insumo::with('infoMedicamento', 'infoInsumo', 'infoEquipo')
                        ->find($item['id_insumo']);
                        
                    if (!$insumo || $insumo->stock < ($item['cantidad'] ?? 0)) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Insumo no encontrado o cantidad superior a stock.',
                        ], 500);
                    }

                    if ($insumo->categoria === 'Medicamento') {
                        $nuevo = Plan_manejo_medicamento::create([
                            $item,
                            'dosis' => 'N/A',
                            'id_paciente' => $data['id_paciente'],
                            'id_medico' => $data['id_medico'],
                        ]);
                        $planes['Plan_manejo_medicamentos'][] = $nuevo;
                        $pdfMEDICAMENTO = true;
                        $medicamentos[] = $nuevo;
                    }

                    $cantidadMovimiento = $item['cantidad'] ?? 0;
                    $movimiento = Movimiento::create([
                        'cantidadMovimiento' => $cantidadMovimiento,
                        'fechaMovimiento'    => now(),
                        'tipoMovimiento'     => $insumo->es_prestable ? 'Prestado' : 'Egreso',
                        'id_medico'          => $item['id_medico'] ?? null,
                        'id_insumo'          => $insumo->id,
                        'id_paciente'        => $item['id_paciente'],
                    ]);

                    $insumo->decrement('stock', $cantidadMovimiento);

                    if ($insumo->es_prestable) {
                        $pdfCOMODATO = true;
                        $equipos[] = array_merge($insumo->toArray(), ['fecha' => now()], $item);

                        Historial_insumoprestado::create([
                            'id_insumo'    => $insumo->id,
                            'id_movimiento'=> $movimiento->id,
                            'fecha_desde'  => $item['fecha_desde'],
                            'fecha_hasta'  => $item['fecha_hasta'],
                            'observacion'  => $item['observacion'],
                            'estado'       => 'Prestado',
                        ]);
                    }
                }
            }

            $paciente = DB::table('pacientes')
                ->join('informacion_users', 'pacientes.id_infoUsuario', '=', 'informacion_users.id')
                ->join('eps', 'pacientes.id_eps', '=', 'eps.id')
                ->where('pacientes.id', $data['id_paciente'])
                ->select('pacientes.*', 'informacion_users.*', 'eps.nombre as Eps')
                ->first();

            $profesional = DB::table('profesionals')
                ->join('informacion_users', 'profesionals.id_infoUsuario', '=', 'informacion_users.id')
                ->join('profesions', 'profesionals.id_profesion', '=', 'profesions.id')
                ->where('profesionals.id', $data['id_medico'] ?? 0)
                ->select('profesionals.*', 'informacion_users.*', 'profesions.nombre as profesion')
                ->first();

            $convenios = DB::table('paciente_has_convenios')
                ->where('id_paciente', $data['id_paciente'])
                ->join('convenios', 'paciente_has_convenios.id_convenio', '=', 'convenios.id')
                ->select('convenios.*')
                ->first();

            $fileName = 'ActaEntrega_' . $paciente->name . '.pdf';
            $merger = new PDFMerger;

            if ($pdfMEDICAMENTO) {
                $pdfActa = Pdf::loadView('pdf.actaEntregaMedicamentos', compact('paciente','profesional','medicamentos','convenios'))->output();
                $pathActa = storage_path('app/temp_acta.pdf');
                file_put_contents($pathActa, $pdfActa);
                $merger->addPDF($pathActa, 'all');
                $pdfCount++;
            }

            if ($pdfCOMODATO) {
                $empresa = DB::table('empresas')->first();
                $totalPages = 1;
                $pdfTemp = Pdf::loadView('pdf.comodato', compact('paciente','profesional','equipos','empresa', 'totalPages', 'convenios'));
                $pdfTemp->render();
                $totalPages = $pdfTemp->getDomPDF()->getCanvas()->get_page_count();

                $pdfComodato = Pdf::loadView('pdf.comodato', compact('paciente','profesional','equipos','empresa', 'totalPages', 'convenios'))->output();
                $pathComodato = storage_path('app/temp_comodato.pdf');
                file_put_contents($pathComodato, $pdfComodato);
                $merger->addPDF($pathComodato, 'all');
                $pdfCount++;

                $pdfConstancia = Pdf::loadView('pdf.constanciaPrestacion', compact('paciente','profesional','equipos','convenios'))->output();
                $pathConstancia = storage_path('app/temp_constancia.pdf');
                file_put_contents($pathConstancia, $pdfConstancia);
                $merger->addPDF($pathConstancia, 'all');
                $pdfCount++;
            }

            // Validar con el contador
            if ($pdfCount === 0) {
                return response()->json([
                    'success' => true,
                    'message' => 'No se generó ningún PDF para este paciente'
                ], 200);
            }

            $finalPath = storage_path('app/' . $fileName);
            $merger->merge('file', $finalPath);

            DB::commit();
            return response()->download($finalPath, $fileName, [
                'Content-Type'                  => 'application/pdf',
                'Access-Control-Allow-Origin'   => '*',
                'Access-Control-Expose-Headers' => 'Content-Disposition'
            ]);
        } catch (\Throwable $e) {

            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Ocurrio un error intentalo de nuevo.',
                'error' => $e->getMessage()
            ], 500);
        }

    }

    /**
     * Display the specified resource.
     *
     * @param  \App\Models\Plan_manejo_medicamento  $plan_manejo_medicamento
     * @return \Illuminate\Http\Response
     */
    public function show(Plan_manejo_medicamento $plan_manejo_medicamento)
    {
        return $plan_manejo_medicamento;
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\Models\Plan_manejo_medicamento  $plan_manejo_medicamento
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, Plan_manejo_medicamento $plan_manejo_medicamento)
    {
        $plan_manejo_medicamento = Plan_manejo_medicamento::where('id', $request->id)->first();

        if($plan_manejo_medicamento){
            $plan_manejo_medicamento->medicamento = $request->medicamento;
            $plan_manejo_medicamento->dosis = $request->dosis;
            $plan_manejo_medicamento->cantidad = $request->cantidad;
            $plan_manejo_medicamento->save();

            // FASE 3: doble escritura (detalle 'medicamentos' editado → sincronizar)
            if ($plan_manejo_medicamento->id_analisis) {
                app(AtencionEscritor::class)->replicar((int) $plan_manejo_medicamento->id_analisis, 'sincronizar');
            }
        }

        // Respuesta
        return response()->json([
            'success' => true,
            'message' => 'Plan de manejo de medicamento actualizado exitosamente.',
            'data' => $plan_manejo_medicamento
        ], 201);
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \App\Models\Plan_manejo_medicamento  $plan_manejo_medicamento
     * @return \Illuminate\Http\Response
     */
    public function destroy(Plan_manejo_medicamento $plan_manejo_medicamento)
    {
        //
    }

    public function imprimirFormulaMedica($id)
    {
        $analisis = Analisis::with('servicio')->find($id);
        if(!$analisis){
            return response()->json([
                'success' => false,
                'message' => 'Analisis no encontrado'
            ], 500);
        }
        $historia = Historia_Clinica::where('id', $analisis->id_historia)->first();

        // Paciente con su información de usuario
        $paciente = DB::table('pacientes')
            ->join('informacion_users', 'pacientes.id_infoUsuario', '=', 'informacion_users.id')
            ->join('eps', 'pacientes.id_eps', '=', 'eps.id')
            ->where('pacientes.id', $historia->id_paciente)
            ->select('pacientes.*', 'informacion_users.*', 'eps.nombre as Eps')
            ->first();

        // Profesional con su información de usuario
        $profesional = DB::table('profesionals')
            ->join('informacion_users', 'profesionals.id_infoUsuario', '=', 'informacion_users.id')
            ->where('profesionals.id', $analisis->id_medico)
            ->select('profesionals.*', 'informacion_users.*')
            ->first();

        $medicamentos = DB::table('plan_manejo_medicamentos')
            ->leftJoin('insumos', 'plan_manejo_medicamentos.medicamento', '=', 'insumos.nombre')
            ->where('plan_manejo_medicamentos.id_analisis', $analisis->id)
            ->select('plan_manejo_medicamentos.*', 'insumos.*')
            ->get();

        // Diagnósticos que coincidan con el id_analisis
        $diagnosticos = DB::table('diagnosticos')
            ->where('id_analisis', $analisis->id)
            ->get();

        $convenios = DB::table('paciente_has_convenios')
            ->where('id_paciente', $historia->id_paciente)
            ->join('convenios', 'paciente_has_convenios.id_convenio', '=', 'convenios.id')
            ->select('convenios.*')
            ->first();


        // Fecha/hora del registro (modelo actual: atenciones.valores).
        // La vista hace fallback a created_at para registros legacy.
        $registroAtencion = \App\Support\FechaRegistro::deAtencion($analisis->id);
        $fechaRegistro = $registroAtencion['fecha'] ?? null;
        $horaRegistro = $registroAtencion['hora'] ?? null;

        $fileName = 'Formula_' . $profesional->name . '_' . $analisis->created_at . '.pdf';

        $pdf = Pdf::loadView('pdf.formulaMedica', compact('paciente','profesional','analisis','medicamentos','convenios','diagnosticos','fechaRegistro','horaRegistro'));
        return response($pdf->output(), 200)
            ->header('Content-Type', 'application/pdf')
            ->header('Access-Control-Allow-Origin', '*')
            ->header('Access-Control-Expose-Headers', 'Content-Disposition')
            ->header('Content-Disposition', 'attachment; filename="' . $fileName . '"');
    }

    public function imprimirTratamiento($id)
    {
        $analisis = Analisis::with('servicio')->find($id);
        if(!$analisis){
            return response()->json([
                'success' => false,
                'message' => 'Analisis no encontrado'
            ], 500);
        }
        $historia = Historia_Clinica::where('id', $analisis->id_historia)->first();

        // Paciente con su información de usuario
        $paciente = DB::table('pacientes')
            ->join('informacion_users', 'pacientes.id_infoUsuario', '=', 'informacion_users.id')
            ->join('eps', 'pacientes.id_eps', '=', 'eps.id')
            ->where('pacientes.id', $historia->id_paciente)
            ->select('pacientes.*', 'informacion_users.*', 'eps.nombre as Eps')
            ->first();

        // Profesional con su información de usuario
        $profesional = DB::table('profesionals')
            ->join('informacion_users', 'profesionals.id_infoUsuario', '=', 'informacion_users.id')
            ->where('profesionals.id', $analisis->id_medico)
            ->select('profesionals.*', 'informacion_users.*')
            ->first();

        $procedimientos = DB::table('plan_manejo_procedimientos')
            ->where('plan_manejo_procedimientos.id_analisis', $analisis->id)
            ->select('plan_manejo_procedimientos.*')
            ->get();

        $convenios = DB::table('paciente_has_convenios')
            ->where('id_paciente', $historia->id_paciente)
            ->join('convenios', 'paciente_has_convenios.id_convenio', '=', 'convenios.id')
            ->select('convenios.*')
            ->first();


        $fileName = 'Tratamiento_' . $profesional->name . '_' . $analisis->created_at . '.pdf';

        $pdf = Pdf::loadView('pdf.planProcedimientos', compact('paciente','profesional','analisis','procedimientos','convenios'));
        return response($pdf->output(), 200)
            ->header('Content-Type', 'application/pdf')
            ->header('Access-Control-Allow-Origin', '*')
            ->header('Access-Control-Expose-Headers', 'Content-Disposition')
            ->header('Content-Disposition', 'attachment; filename="' . $fileName . '"');
    }

    public function imprimirComodato($id)
    {
        $pdfCOMODATO    = false;
        $pdfMEDICAMENTO = false;
        $pdfCount       = 0; // contador de PDFs agregados
        $equipos        = [];
        $medicamentos   = [];

        // Validar que el movimiento existe
        $movimiento = Movimiento::find($id);
        if (!$movimiento) {
            return response()->json([
                'success' => false,
                'message' => 'Movimiento no encontrado'
            ], 404);
        }

        // Validar que el insumo existe
        $insumo = Insumo::find($movimiento->id_insumo);
        if (!$insumo) {
            return response()->json([
                'success' => false,
                'message' => 'El insumo no existe'
            ], 400);
        }

        // Obtener datos del paciente
        $paciente = DB::table('pacientes')
            ->join('informacion_users', 'pacientes.id_infoUsuario', '=', 'informacion_users.id')
            ->join('eps', 'pacientes.id_eps', '=', 'eps.id')
            ->where('pacientes.id', $movimiento->id_paciente)
            ->select('pacientes.*', 'informacion_users.*', 'eps.nombre as Eps')
            ->first();

        if (!$paciente) {
            return response()->json([
                'success' => false,
                'message' => 'Paciente no encontrado'
            ], 404);
        }

        // Obtener datos del profesional
        $profesional = DB::table('profesionals')
            ->join('informacion_users', 'profesionals.id_infoUsuario', '=', 'informacion_users.id')
            ->join('profesions', 'profesionals.id_profesion', '=', 'profesions.id')
            ->where('profesionals.id', $movimiento->id_medico)
            ->select('profesionals.*', 'informacion_users.*', 'profesions.nombre as profesion')
            ->first();

        $convenios = DB::table('paciente_has_convenios')
            ->where('id_paciente', $movimiento->id_paciente)
            ->join('convenios', 'paciente_has_convenios.id_convenio', '=', 'convenios.id')
            ->select('convenios.*')
            ->first();

        if (!$profesional) {
            return response()->json([
                'success' => false,
                'message' => 'Profesional no encontrado'
            ], 404);
        }

        // Verificar si es medicamento no prestable
        if ($insumo->categoria === 'Medicamento' && !$insumo->es_prestable) {
            $pdfMEDICAMENTO = true;
            $medicamentos[] = (object)[
                'created_at' => $movimiento->created_at,
                'medicamento' => $insumo->nombre,
                'observacion' => '',
                'cantidad' => $movimiento->cantidadMovimiento
            ];
        }

        // Verificar si es equipor prestable
        if ($insumo->es_prestable) {
            // Validar que existe un historial de insumo prestado
            $historialInsumoPrestado = Historial_insumoprestado::where('id_movimiento', $id)->first();
            if (!$historialInsumoPrestado) {
                return response()->json([
                    'success' => false,
                    'message' => 'No existe historial de insumo prestado para este movimiento'
                ], 400);
            }

            $pdfCOMODATO = true;
            $equipos[] = array_merge($insumo->toArray(), [
                'fecha' => now(),
                'fecha_desde' => $historialInsumoPrestado->fecha_desde,
                'fecha_hasta' => $historialInsumoPrestado->fecha_hasta,
                'observacion' => $historialInsumoPrestado->observacion,
                'medicamento' => $insumo->nombre,
                'cantidad' => $movimiento->cantidadMovimiento,
                'id_movimiento' => $id
            ]);
        }

        $fileName = 'ActaEntrega_' . $paciente->name . '.pdf';
        $merger = new PDFMerger;

        if ($pdfMEDICAMENTO) {
            $pdfActa = Pdf::loadView('pdf.actaEntregaMedicamentos', compact('paciente','profesional','medicamentos','convenios'))->output();
            $pathActa = storage_path('app/temp_acta.pdf');
            file_put_contents($pathActa, $pdfActa);
            $merger->addPDF($pathActa, 'all');
            $pdfCount++;
        }

        if ($pdfCOMODATO) {
            $empresa = DB::table('empresas')->first();
            $totalPages = 1;
            $pdfTemp = Pdf::loadView('pdf.comodato', compact('paciente','profesional','equipos','empresa', 'totalPages', 'convenios'));
            $pdfTemp->render();
            $totalPages = $pdfTemp->getDomPDF()->getCanvas()->get_page_count();

            $pdfComodato = Pdf::loadView('pdf.comodato', compact('paciente','profesional','equipos','empresa', 'totalPages', 'convenios'))->output();
            $pathComodato = storage_path('app/temp_comodato.pdf');
            file_put_contents($pathComodato, $pdfComodato);
            $merger->addPDF($pathComodato, 'all');
            $pdfCount++;

            $pdfConstancia = Pdf::loadView('pdf.constanciaPrestacion', compact('paciente','profesional','equipos','convenios'))->output();
            $pathConstancia = storage_path('app/temp_constancia.pdf');
            file_put_contents($pathConstancia, $pdfConstancia);
            $merger->addPDF($pathConstancia, 'all');
            $pdfCount++;
        }

        // Validar con el contador
        if ($pdfCount === 0) {
            return response()->json([
                'success' => true,
                'message' => 'No se generó ningún PDF para este paciente'
            ], 200);
        }

        $finalPath = storage_path('app/' . $fileName);
        $merger->merge('file', $finalPath);

        return response()->download($finalPath, $fileName, [
            'Content-Type'                  => 'application/pdf',
            'Access-Control-Allow-Origin'   => '*',
            'Access-Control-Expose-Headers' => 'Content-Disposition'
        ]);
    }
}
