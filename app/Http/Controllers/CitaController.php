<?php

namespace App\Http\Controllers;

use App\Models\Cita;
use App\Models\Plan_manejo_procedimiento;
use App\Http\Requests\StoreCitaRequest;
use App\Http\Requests\UpdateCitaRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use App\Models\Profesional;
use App\Support\Acceso;
use App\Support\CitaAuditoria;

class CitaController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        $query = Cita::with(['paciente.infoUsuario', 'profesional.infoUsuario', 'servicio', 'analisis']);

        if (Acceso::esProfesional()) {
            $query->where('id_medico', Acceso::idProfesional());
        }

        $cita = $query->orderBy('id', 'desc')->limit(200)->get();

        return response()->json([
            'success' => true,
            'data' => $cita
        ]);
    }

    public function infoCitas()
    {
        $authUser = Auth::user();

        $citasTotal;
        $citasPendientes;
        $citasVencidas;
        $citasRealizadas;

        if ($authUser->rol !== 'Profesional') { 
            $citasTotal = Cita::get()->count();
            $citasPendientes = Cita::where('estado', 'inactiva')->get()->count();
            $citasVencidas = Cita::where('estado', 'inactiva')
                ->whereRaw('COALESCE(fechaHasta, fecha) < ?', [now()->toDateString()])
                ->count();
            $citasRealizadas = Cita::where('estado', 'Realizada')->count();

        } else {
            // profesional
            $profesional = Profesional::where('id_infoUsuario', $authUser->id_infoUsuario)->first();

            $citasTotal = Cita::where('id_medico', $profesional->id)
                ->get()->count();
            $citasPendientes = Cita::where('id_medico', $profesional->id)
                ->where('estado', 'inactiva')
                ->get()->count();
            $citasVencidas = Cita::where('id_medico', $profesional->id)->where('estado', 'inactiva')
                ->whereRaw('COALESCE(fechaHasta, fecha) < ?', [now()->toDateString()])
                ->count();
            $citasRealizadas = Cita::where('id_medico', $profesional->id)->where('estado', 'Realizada')->count();
        }


        return response()->json([
            'success' => true,
            'data' => [
                'citas_total' => $citasTotal,
                'citas_vencidas' => $citasVencidas,
                'citas_pendientes' => $citasPendientes,
                'citas_realizadas' => $citasRealizadas,
            ]
        ]);
    }

    public function citasHoy()
    {
        $inicio = now()->startOfMonth()->toDateString();
        $fin = now()->endOfMonth()->toDateString();

        $citas = Cita::with(['paciente.infoUsuario', 'profesional.infoUsuario', 'servicio'])
            ->whereBetween('fecha', [$inicio, $fin]);

        if (Acceso::esProfesional()) {
            $citas->where('id_medico', Acceso::idProfesional());
        }

        $citas = $citas->limit(200)->get();

        return response()->json(['success' => true, 'data' => $citas]);
    }

    public function citasPorRango(Request $request)
    {
        $authUser = Auth::user();
        $inicio = $request->input('inicio'); // ej: 2026-03-01
        $fin = $request->input('fin');       // ej: 2026-03-31

        $citas;
        if ($authUser->rol == 'Profesional'){
            $profesional = Profesional::where('id_infoUsuario', $authUser->id_infoUsuario)->first();

            $citas = Cita::with(['paciente.infoUsuario', 'profesional.infoUsuario', 'servicio'])
                ->where('id_medico', $profesional->id)
                ->whereBetween('fecha', [$inicio, $fin])
                ->limit(500)
                ->get();
        } else {
            $citas = Cita::with(['paciente.infoUsuario', 'profesional.infoUsuario', 'servicio'])
                ->whereBetween('fecha', [$inicio, $fin])
                ->limit(500)
                ->get();
        }

        return response()->json(['success' => true, 'data' => $citas]);
    }

    public function citasPaginadas(Request $request)
    {
        $authUser = Auth::user();
        $ultimoId  = $request->input('ultimo_id', 0);
        $porPagina = $request->input('por_pagina', 50);

        $query = Cita::with([
            'paciente.infoUsuario',
            'profesional.infoUsuario',
            'servicio'
        ]);

        if ($ultimoId > 0) {
            $query->where('id', '<', $ultimoId);
        }

        if ($authUser->rol == 'Profesional'){
            $profesional = Profesional::where('id_infoUsuario', $authUser->id_infoUsuario)->first();
            $query->where('id_medico', $profesional->id);
        }

        $citas = $query
            ->orderBy('id', 'desc')
            ->limit($porPagina)
            ->get();

        return response()->json([
            'success' => true, 
            'data' => $citas,
        ]);
    }

    public function citasFiltradas(Request $request)
    {
        $query = Cita::with(['paciente.infoUsuario', 'profesional.infoUsuario', 'servicio']);

        if (Acceso::esProfesional()) {
            $query->where('id_medico', Acceso::idProfesional());
        }

        if ($request->filled('estado')) {
            $query->where(function ($w) use ($request) {
                $this->filtroTextoMulti($w, (array) $request->estado, 'estado', 'citas');
            });
        }
        if ($request->filled('name_medico')) {
            $query->whereHas('profesional.infoUsuario', function ($q) use ($request) {
                $this->filtroTextoMulti($q, (array) $request->name_medico, 'name');
            });
        }
        if ($request->filled('servicio')) {
            $query->whereHas('servicio', function ($q) use ($request) {
                $this->filtroTextoMulti($q, (array) $request->servicio, 'name');
            });
        }

        // BUSCADOR de texto libre: se compone con AND sobre los demǭs filtros
        $terminoBusqueda = $this->terminoBusquedaTexto($request->busqueda);
        if ($terminoBusqueda !== '') {
            $like = '%' . $terminoBusqueda . '%';
            $termino = $terminoBusqueda;
            $query->where(function ($w) use ($like, $termino) {
                $w->where('citas.motivo', 'like', $like)
                    ->orWhere('citas.estado', 'like', $like)
                    ->orWhere('citas.id', is_numeric($termino) ? (int) $termino : 0)
                    ->orWhereHas('paciente.infoUsuario', fn ($s) => $s->where('name', 'like', $like))
                    ->orWhereHas('paciente.infoUsuario', fn ($s) => $s->where('No_document', 'like', $like))
                    ->orWhereHas('profesional.infoUsuario', fn ($s) => $s->where('name', 'like', $like))
                    ->orWhereHas('servicio', fn ($s) => $s->where('name', 'like', $like));
            });
        }
        if ($request->filled('fecha_inicio') && $request->filled('fecha_fin')) {
            $query->whereBetween('citas.fecha', [$request->fecha_inicio, $request->fecha_fin]);
        }
        if ($request->filled('fecha_mes')) {
            $query->whereMonth('citas.fecha', $request->fecha_mes);
        }

        if ($request->filled('fecha_año')) {
            $query->whereYear('citas.fecha', $request->fecha_año);
        }

        $citas = $query->limit(200)->get(); // carga moderada

        return response()->json(['success' => true, 'data' => $citas]);
    }

    public function filtrosCitas()
    {
        $años = DB::table('citas')
            ->select(DB::raw('YEAR(fecha) as año'))
            ->distinct()
            ->pluck('año');
        $medicos = DB::table('profesionals')
            ->join('informacion_users', 'profesionals.id_infoUsuario', '=', 'informacion_users.id')
            ->select('informacion_users.name')
            ->distinct()
            ->pluck('name');
        $servicios = DB::table('servicio')->select('name')->distinct()->pluck('name');

        return response()->json([
            'success' => true,
            'data' => [
                'años' => $años,
                'medicos' => $medicos,
                'servicios' => $servicios,
            ]
        ]);
    }
    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(StoreCitaRequest $request)
    {
        DB::beginTransaction();

        try {
            $plan = null;

            // SEGURIDAD (incidente de autoría nov-2026): un Profesional agenda
            // con su propio id_medico (Auth::user()); el valor del frontend se
            // ignora. Admin/SuperAdmin deben indicar un profesional existente.
            $idMedico = Acceso::idMedicoRegistro($request->id_medico);
            if (!$idMedico) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'codigo'  => 'validacion',
                    'accion'  => 'Verifique el profesional de la cita.',
                    'message' => 'Debe indicar un profesional válido (id_medico) para la cita',
                ], 422);
            }

            if ($request->procedimiento) {
                $plan = Plan_manejo_procedimiento::where('id_paciente', $request->id_paciente)
                    ->where('codigo', $request->codigo)
                    ->first();

                if ($plan) {
                    $plan->dias_asignados += 1;
                    $plan->save();
                } else {
                    $plan = Plan_manejo_procedimiento::create([
                        'id_paciente'    => $request->id_paciente,
                        'id_medico'      => $idMedico,
                        'procedimiento'  => $request->procedimiento,
                        'codigo'         => $request->codigo,
                        'dias_asignados' => $request->dias_asignados ?? 1,
                    ]);
                }
            }

            $cita = new Cita();
            $cita->id_paciente        = $request->id_paciente;
            $cita->id_medico          = $idMedico;
            $cita->id_analisis        = null;
            $cita->id_servicio        = $request->id_servicio;
            $cita->motivo             = $request->motivo;
            $cita->fecha              = $request->fecha;
            $cita->fechaHasta         = $request->fechaHasta;
            $cita->hora               = $request->hora ?? '00:00:00';
            $cita->estado             = 'Inactiva';
            $cita->motivo_cancelacion = null;
            $cita->id_procedimiento   = $plan ? $plan->id : $request->id_procedimiento;
            $cita->save();

            CitaAuditoria::registrar($cita, 'creada', null, $cita->estado);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Cita registrada exitosamente.',
                'data'    => $cita
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error al registrar Cita', ['exception' => $e]);
            return response()->json([
                'success' => false,
                'codigo'  => 'servidor',
                'accion'  => 'Intente nuevamente; si persiste contacte al administrador.',
                'message' => 'Error al registrar la cita. Verifique que los datos del servicio y del paciente sean correctos.',
            ], 500);
        }
    }

    public function variasCitas(Request $request)
    {
        $plan = null;
        $citas = [];

        try {
            DB::beginTransaction();

        // SEGURIDAD (incidente de autoría nov-2026): un Profesional agenda
        // con su propio id_medico (Auth::user()); el valor del frontend se ignora.
        $idMedico = Acceso::idMedicoRegistro($request->Cita['id_medico'] ?? null);
        if (!$idMedico) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'codigo'  => 'validacion',
                'accion'  => 'Verifique el profesional de las citas.',
                'message' => 'Debe indicar un profesional válido (id_medico) para las citas',
            ], 422);
        }

        if ($request->procedimiento) {
            // Validar si ya existe el procedimiento para el paciente
            $plan = Plan_manejo_procedimiento::where('id_paciente', $request->Cita['id_paciente'])
                ->where('codigo', $request->Cita['codigo'])
                ->first();

            if ($plan) {
                // Si existe, sumar los días_asignados
                $plan->dias_asignados += 1;
                $plan->save();
            } else {
                // Si no existe, crear nuevo
                $plan = Plan_manejo_procedimiento::create([
                    'id_paciente'    => $request->Cita['id_paciente'],
                    'id_medico'      => $idMedico,
                    'procedimiento'  => $request->Cita['procedimiento'],
                    'codigo'         => $request->Cita['codigo'],
                    'dias_asignados' => $request->Cita['dias_asignados'] ?? 1,
                ]);
            }
        }
        $cantidad = intval($request->Cita['cantidadCitas']) ?? 1;
        $intervalo = intval($request->Cita['intervaloCitas']) ?? 1;

        $fechaInicial = new \DateTime($request->Cita['fecha']);

        for ($i = 0; $i < $cantidad; $i++) {
            // Clonar la fecha inicial
            $fechaCita = clone $fechaInicial;
            // Sumar intervalo en días multiplicado por el índice
            $fechaCita->modify("+".($i * $intervalo)." days");

            $cita = new Cita();
            $cita->id_paciente        = $request->Cita['id_paciente'];
            $cita->id_medico          = $idMedico;
            $cita->id_analisis        = null;
            $cita->id_servicio        = $request->Cita['id_servicio'];
            $cita->motivo             = $request->Cita['motivo'];
            $cita->fecha              = $fechaCita->format('Y-m-d');
            $cita->fechaHasta         = $request->Cita['fechaHasta'];
            $cita->hora               = $request->Cita['hora'] ?? '00:00:00';
            $cita->estado             = 'Inactiva';
            $cita->motivo_cancelacion = null;
            $cita->id_procedimiento   = $plan ? $plan->id : $request->Cita['id_procedimiento'];
            $cita->save();

            CitaAuditoria::registrar($cita, 'creada', null, $cita->estado);

            $citas[] = $cita;
        }
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'codigo'  => 'servidor',
                'accion'  => 'Intente nuevamente; si persiste contacte al administrador.',
                'message' => 'Error al registrar las citas. Verifique los datos del paciente y del servicio.',
            ], 500);
        }
        DB::commit();

        // Respuesta
        return response()->json([
            'success' => true,
            'message' => 'Citas registradas exitosamente.',
            'data'    => $citas
        ], 201);
    }
    /**
     * Display the specified resource.
     *
     * @param  \App\Models\Cita  $cita
     * @return \Illuminate\Http\Response
     */
    public function show(Cita $cita)
    {
        return $cita;
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\Models\Cita  $cita
     * @return \Illuminate\Http\Response
     */
    public function update(UpdateCitaRequest $request, Cita $cita)
    {
        $cita = Cita::where('id', $request->id)->first();

        if(!$cita){
            return response()->json([
                'success' => false,
                'codigo'  => 'no_encontrado',
                'accion'  => 'El registro puede haber sido eliminado por otro usuario. Actualice la agenda.',
                'message' => 'Cita no encontrada',
            ], 404);
        }

        // SEGURIDAD: un Profesional solo puede editar sus propias citas.
        if (Acceso::esProfesional() && (int) $cita->id_medico !== (int) Acceso::idProfesional()) {
            return response()->json([
                'success' => false,
                'codigo'  => 'permiso',
                'accion'  => 'Solo puede editar sus propias citas.',
                'message' => 'Esta cita pertenece a otro profesional',
            ], 403);
        }

        $cita->id_servicio = $request->id_servicio;
        $cita->motivo = $request->motivo;
        $cita->fecha = $request->fecha;
        $cita->fechaHasta = $request->fechaHasta;
        $cita->hora = $request->hora;
        $cita->motivo_edicion = $request->motivo_edicion;
        $cita->save();

        CitaAuditoria::registrar($cita, 'editada', $cita->estado, $cita->estado, $request->motivo_edicion);

        // Respuesta
            return response()->json([
                'success' => true,
                'message' => 'Cita actualizada exitosamente.',
                'data' => $cita
            ], 200);
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \App\Models\Cita  $cita
     * @return \Illuminate\Http\Response
     */
    public function destroy(Request $request, Cita $cita)
    {
        $cita = Cita::where('id', $request->id)->first();

        if(!$cita){
            return response()->json([
                'success' => false,
                'codigo'  => 'no_encontrado',
                'accion'  => 'El registro puede haber sido eliminado por otro usuario. Actualice la agenda.',
                'message' => 'Cita no encontrada',
            ], 404);
        }

        // SEGURIDAD: un Profesional solo puede cancelar sus propias citas.
        if (Acceso::esProfesional() && (int) $cita->id_medico !== (int) Acceso::idProfesional()) {
            return response()->json([
                'success' => false,
                'codigo'  => 'permiso',
                'accion'  => 'Solo puede cancelar sus propias citas.',
                'message' => 'Esta cita pertenece a otro profesional',
            ], 403);
        }

        $estadoAnterior = $cita->estado;
        $cita->estado = $request->estado;
        $cita->motivo_cancelacion = $request->motivo_cancelacion;
        $cita->save();

        CitaAuditoria::registrar($cita, 'cancelada', $estadoAnterior, $cita->estado, $request->motivo_cancelacion);

        // Respuesta
        return response()->json([
            'success' => true,
            'message' => 'Cita cancelada exitosamente.',
            'data' => $cita
        ], 200);
    }

    /**
     * Detalle completo de una cita: datos, contexto clinico asociado
     * e historial de auditoria/estados.
     */
    public function detalle(Request $request, $id)
    {
        $cita = Cita::with([
            'paciente.infoUsuario',
            'profesional.infoUsuario',
            'servicio',
            'analisis',
            'auditorias',
        ])->find($id);

        if (!$cita) {
            return response()->json([
                'success' => false,
                'codigo'  => 'no_encontrado',
                'accion'  => 'La cita no existe o fue eliminada. Actualice la agenda.',
                'message' => 'Cita no encontrada',
            ], 404);
        }

        if (Acceso::esProfesional() && $cita->id_medico !== Acceso::idProfesional()) {
            return response()->json([
                'success' => false,
                'codigo'  => 'permiso',
                'accion'  => 'Solo puede consultar el detalle de sus propias citas.',
                'message' => 'No tiene acceso a esta cita',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'data'    => $cita
        ]);
    }

    /** Filtro de texto tolerante a arrays (multi-select): like por valor. */
    private function filtroTextoMulti($q, array $valores, string $columna, string $tabla = ''): void
    {
        $valores = array_values(array_filter($valores, fn ($v) => is_scalar($v) && trim((string) $v) !== ''));
        $col = $tabla !== '' ? "{$tabla}.{$columna}" : $columna;

        if (count($valores) === 1) {
            $q->where($col, 'like', '%' . $valores[0] . '%');
            return;
        }

        if (count($valores) > 1) {
            $q->where(function ($w) use ($col, $valores) {
                foreach ($valores as $v) {
                    $w->orWhere($col, 'like', '%' . $v . '%');
                }
            });
        }
    }

    /** Término de búsqueda como texto plano (tolera arrays y vacíos). */
    private function terminoBusquedaTexto(mixed $v): string
    {
        if (is_array($v)) {
            $v = implode(' ', array_filter($v, fn ($x) => is_scalar($x)));
        }
        return trim((string) $v);
    }
}
