<?php

namespace App\Http\Controllers;

use App\Models\Paciente;
use App\Models\InformacionUser;
use App\Models\Eps;
use App\Models\Plan_manejo_procedimiento;
use App\Models\Paciente_has_convenio;
use App\Models\Antecedente;
use App\Models\Cita;
use App\Models\Analisis;
use App\Models\Diagnostico;
use App\Models\Kardex;
use App\Models\KardexPlantilla;
use App\Models\KardexRegistro;
use App\Http\Requests\StorePacienteRequest;
use App\Http\Requests\UpdatePacienteRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use App\Support\Acceso;
use Carbon\Carbon;


class PacienteController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        $query = Paciente::with('infoUsuario', 'eps', 'antecedente', 'convenios', 'planManejoProcedimientos')->where('estado', 1);
        Acceso::scopePacientes($query);
        $pacientes = $query->get();

        foreach ($pacientes as $p) {
            $convenio = $p->convenios->first(); // devuelve el primer convenio o null
        }
        return response()->json([
            'success' => true,
            'data' => $pacientes
        ], 200);
    }

    public function pacientesInactivos()
    {
        $query = Paciente::with('infoUsuario', 'eps', 'antecedente', 'convenios', 'planManejoProcedimientos')->where('estado', 0);
        Acceso::scopePacientes($query);
        $paciente = $query->get();
        foreach ($paciente as $p) {
            $convenio = $p->convenios->first(); // devuelve el primer convenio o null
        }
        return response()->json([
            'success' => true,
            'data' => $paciente
        ], 200);
    }

    public function traePacientes(Request $request)
    {
        $authUser = Auth::user();
        if(!$authUser) {
           return response()->json([
            'message' => 'no se econtro usuario'
           ]);
        };

        $query = Paciente::with('infoUsuario', 'eps', 'antecedente', 'convenios', 'planManejoProcedimientos')->where('estado', 1);
        Acceso::scopePacientes($query);
        $pacientes = $query->get();

        foreach ($pacientes as $p) {
            $convenio = $p->convenios->first(); // devuelve el primer convenio o null
        }
        return response()->json([
            'success' => true,
            'data' => $pacientes,
        ], 200);
    }

    /**
     * Perfil integral del paciente: composición clínica en una sola
     * respuesta (datos generales, kardex, citas programadas, última
     * nota, diagnósticos y resumen de atención) para la ficha del
     * profesional. Guard de acceso programático (Acceso).
     */
    public function perfil(Request $request, $id)
    {
        $paciente = Paciente::with('infoUsuario', 'eps', 'convenios', 'antecedente', 'planManejoProcedimientos')
            ->find($id);

        if (!$paciente) {
            return response()->json([
                'success' => false,
                'codigo'  => 'no_encontrado',
                'accion'  => 'El paciente no existe o fue eliminado. Actualice la lista de pacientes.',
                'message' => 'Paciente no encontrado',
            ], 404);
        }

        if (!Acceso::puedeVerPaciente((int) $id)) {
            return response()->json([
                'success' => false,
                'codigo'  => 'permiso',
                'accion'  => 'Solo puede consultar la ficha de pacientes con los que tiene atención asignada.',
                'message' => 'No tiene acceso a este paciente',
            ], 403);
        }

        $hoy = now()->toDateString();

        $analisisQuery = Analisis::whereHas('historia', function ($q) use ($id) {
            $q->where('id_paciente', $id);
        });

        // Kardex dinámico vigente (EAV): plantilla activa + campos + registros
        $plantillaKardex = KardexPlantilla::where('activo', 1)->orderBy('id')->first();
        $camposKardex = $plantillaKardex
            ? $plantillaKardex->campos()
                ->where('kardex_campos.activo', 1)
                ->orderBy('kardex_plantilla_campos.orden')
                ->get()
            : collect();
        $registrosKardex = KardexRegistro::where('id_paciente', $id)
            ->get()
            ->mapWithKeys(fn ($r) => [$r->id_campo => $r->valor]);

        // Kardex legacy (kits, traqueo, oxígeno): datos registrados
        $kardexLegacy = Kardex::where('id_paciente', $id)->first();

        // Próximas citas programadas del paciente
        $citasProximas = Cita::with('profesional.infoUsuario', 'servicio')
            ->where('id_paciente', $id)
            ->where('estado', 'Inactiva')
            ->whereRaw('COALESCE(fechaHasta, fecha) >= ?', [$hoy])
            ->orderBy('fecha')
            ->orderBy('hora')
            ->limit(5)
            ->get();

        // Resumen de atención por servicio + última atención
        $resumenServicios = (clone $analisisQuery)
            ->join('servicio', 'analises.id_servicio', '=', 'servicio.id')
            ->selectRaw("servicio.plantilla as plantilla, servicio.name as nombre, COUNT(*) as total")
            ->groupBy('servicio.plantilla', 'servicio.name')
            ->get();

        $ultimaAtencion = (clone $analisisQuery)
            ->with('servicio', 'profesional.infoUsuario')
            ->orderByDesc('id')
            ->first();

        $totalAnalisis = (clone $analisisQuery)->count();

        // Diagnósticos más recientes (CIE-10)
        $ultimosAnalisisIds = (clone $analisisQuery)
            ->latest('id')
            ->limit(50)
            ->pluck('id');

        $diagnosticos = Diagnostico::whereIn(
            'id_analisis',
            $ultimosAnalisisIds
        )
        ->latest('id_analisis')
        ->get();

        // Última nota clínica registrada (con descripciones SOAP)
        $ultimaNota = (clone $analisisQuery)
            ->whereHas('servicio', function ($q) {
                $q->where('plantilla', 'Nota');
            })
            ->with('nota.descripcionNota', 'servicio', 'profesional.infoUsuario', 'diagnosticos')
            ->orderByDesc('id')
            ->first();

        // Análisis recientes (historia clínica en la ficha)
        $analisisRecientes = (clone $analisisQuery)
            ->with('servicio', 'profesional.infoUsuario', 'nota', 'terapia', 'diagnosticos')
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'paciente' => $paciente,
                'kardex' => [
                    'plantilla' => $plantillaKardex,
                    'campos' => $camposKardex,
                    'registros' => $registrosKardex,
                ],
                'kardex_legacy' => $kardexLegacy,
                'citas_proximas' => $citasProximas,
                'ultima_atencion' => $ultimaAtencion,
                'total_analisis' => $totalAnalisis,
                'resumen_servicios' => $resumenServicios,
                'diagnosticos' => $diagnosticos,
                'ultima_nota' => $ultimaNota,
                'analisis_recientes' => $analisisRecientes,
            ],
        ]);
    }

    public function traeKardex()
    {
        $query = DB::table('pacientes')
            ->where('pacientes.estado', 1)
            ->join('informacion_users', 'pacientes.id_infoUsuario', '=', 'informacion_users.id')
            ->join('eps', 'pacientes.id_eps', '=', 'eps.id')
            ->leftJoin('kardex', 'pacientes.id', '=', 'kardex.id_paciente')
            ->select(
                'pacientes.*',
                'informacion_users.*',
                'eps.nombre as Eps',
                'pacientes.id as paciente_id',
                'kardex.*'
            );

        if (!Acceso::puedeVerTodosPacientes()) {
            $idMedico = Acceso::idProfesional();
            $query->whereIn('pacientes.id', function ($sub) use ($idMedico) {
                $sub->select('id_paciente')->from('citas')->where('id_medico', $idMedico);
            });
        }

        $pacientes = $query->get();

        
        $kardex = [];

        foreach ($pacientes as $paciente) {
            // id_historia
            $idHistoria = DB::table('historia__clinicas')
                ->where('id_paciente', $paciente->id_paciente)
                ->value('id');

            // Todos los análisis del paciente
            $analisisList = DB::table('analises')
                ->where('id_historia', $idHistoria)
                ->orderBy('created_at', 'asc')
                ->get();

            // Diagnósticos de todos los análisis
            $diagnosticos = DB::table('diagnosticos')
                ->whereIn('id_analisis', $analisisList->pluck('id'))
                ->pluck('descripcion');

            // Equipos de todos los análisis
            $equipos = DB::table('plan_manejo_equipos')
                ->whereIn('id_analisis', $analisisList->pluck('id'))
                ->pluck('descripcion');

            // $flagsEquipos = [
            //     'kit_cateterismo'   => $equipos->contains(fn($d) => str_contains(strtolower($d), 'cateterismo')) ? 'Si' : 'No',
            //     'kit_sonda'         => $equipos->contains(fn($d) => str_contains(strtolower($d), 'sonda')) ? 'Si' : 'No',
            //     'kit_gastro'        => $equipos->contains(fn($d) => str_contains(strtolower($d), 'gastro')) ? 'Si' : 'No',
            //     'traqueo'           => $equipos->contains(fn($d) => str_contains(strtolower($d), 'traqueo')) ? 'Si' : 'No',
            //     'oxigeno'           => $equipos->contains(fn($d) => str_contains(strtolower($d), 'oxigeno')) ? 'Si' : 'No',
            //     'vm'                => $equipos->contains(fn($d) => str_contains(strtolower($d), 'ventilador')) ? 'Si' : 'No',
            //     'equipos_biomedicos'=> $equipos->contains(fn($d) => str_contains(strtolower($d), 'equipos biomedicos')) ? 'Si' : 'No',
            // ];

            // Servicios de todos los análisis
            $serviciosAnalisis = DB::table('analises')
                ->join('servicio', 'analises.id_servicio', '=', 'servicio.id')
                ->join('informacion_users', 'analises.id_medico', '=', 'informacion_users.id')
                ->whereIn('analises.id', $analisisList->pluck('id'))
                ->select('servicio.name as servicio', 'informacion_users.name as medico', 'analises.created_at as created_at')
                ->get();

            // Buscar el último análisis con servicio de nutrición
            $ultimaNutricion = $serviciosAnalisis
                ->filter(fn($s) => str_contains(strtolower($s->servicio), 'nutricion'))
                ->last();

            // Si existe, formatear el mes; si no, devolver "N/A"
            $nutricionistaMes = $ultimaNutricion
                ? Carbon::parse($ultimaNutricion->created_at)->locale('es')->translatedFormat('F')
                : 'N/A';

            // Buscar el último análisis con servicio de nutrición
            $ultimaPsicologia = $serviciosAnalisis
                ->filter(fn($s) => str_contains(strtolower($s->servicio), 'psicologia'))
                ->last();

            // Si existe, formatear el mes; si no, devolver "N/A"
            $psicologiaMes = $ultimaPsicologia
                ? Carbon::parse($ultimaPsicologia->created_at)->locale('es')->translatedFormat('F')
                : 'N/A';

            $flagsServicios = [
                // Respiratoria
                'terapia_respiratoria' => $serviciosAnalisis
                    ->filter(fn($s) => str_contains(strtolower($s->servicio), 'respiratoria'))
                    ->count(),
                'terapeuta_respiratoria' => $serviciosAnalisis
                    ->filter(fn($s) => str_contains(strtolower($s->servicio), 'respiratoria'))
                    ->pluck('medico')
                    ->unique()
                    ->implode(', ') ?: 'N/A',

                // Física
                'terapia_fisica' => $serviciosAnalisis
                    ->filter(fn($s) => str_contains(strtolower($s->servicio), 'fisica'))
                    ->count(),
                'terapeuta_fisica' => $serviciosAnalisis
                    ->filter(fn($s) => str_contains(strtolower($s->servicio), 'fisica'))
                    ->pluck('medico')
                    ->unique()
                    ->implode(', ') ?: 'N/A',

                // Fonoaudiología
                'terapia_fonoaudiologia' => $serviciosAnalisis
                    ->filter(fn($s) => str_contains(strtolower($s->servicio), 'fonoaudiologia'))
                    ->count(),
                'terapeuta_fonoaudiologia' => $serviciosAnalisis
                    ->filter(fn($s) => str_contains(strtolower($s->servicio), 'fonoaudiologia'))
                    ->pluck('medico')
                    ->unique()
                    ->implode(', ') ?: 'N/A',

                // Ocupacional
                'terapia_ocupacional' => $serviciosAnalisis
                    ->filter(fn($s) => str_contains(strtolower($s->servicio), 'ocupacional'))
                    ->count(),
                'terapeuta_ocupacional' => $serviciosAnalisis
                    ->filter(fn($s) => str_contains(strtolower($s->servicio), 'ocupacional'))
                    ->pluck('medico')
                    ->unique()
                    ->implode(', ') ?: 'N/A',

                // Nutricionista
                'nutricionista' => $nutricionistaMes,
                'profesional_nutricionista' => $serviciosAnalisis
                    ->filter(fn($s) => str_contains(strtolower($s->servicio), 'nutricion'))
                    ->pluck('medico')
                    ->unique()
                    ->implode(', ') ?: 'N/A',

                // Psicología
                'psicologia' => $psicologiaMes,
                'profesional_psicologia' => $serviciosAnalisis
                    ->filter(fn($s) => str_contains(strtolower($s->servicio), 'psicologia'))
                    ->pluck('medico')
                    ->unique()
                    ->implode(', ') ?: 'N/A',

                // Trabajo social
                'trabajo_social' => $serviciosAnalisis
                    ->filter(fn($s) => str_contains(strtolower($s->servicio), 'social'))
                    ->count(),
                'profesional_trabajo_social' => $serviciosAnalisis
                    ->filter(fn($s) => str_contains(strtolower($s->servicio), 'social'))
                    ->pluck('medico')
                    ->unique()
                    ->implode(', ') ?: 'N/A',

                // Guía espiritual
                'guia_espiritual' => $serviciosAnalisis
                    ->filter(fn($s) => str_contains(strtolower($s->servicio), 'espiritual'))
                    ->count(),
                'profesional_guia_espiritual' => $serviciosAnalisis
                    ->filter(fn($s) => str_contains(strtolower($s->servicio), 'espiritual'))
                    ->pluck('medico')
                    ->unique()
                    ->implode(', ') ?: 'N/A',
            ];


            // Fecha última visita médica = último análisis
            $fechaUltimaVisita = optional($analisisList->last())->created_at;
            $pacienteArray = (array) $paciente;
            // Transformar los valores booleanos de kardex en "SI"/"NO"
            foreach ($pacienteArray as $key => $value) {
                if (is_bool($value)) {
                    $pacienteArray[$key] = $value ? 'SI' : 'NO';
                }
            }


            $kardex[] = [
                ...$pacienteArray,
                'diagnostico' => $diagnosticos->implode(', '),
                ...$flagsServicios,
                'fecha_ultima_visita' => Carbon::parse($fechaUltimaVisita)->locale('es')->translatedFormat('d F Y'),
            ];
        }


        return response()->json([
            'success' => true,
            'data' => $kardex,
        ], 200);

    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(StorePacienteRequest $request)
    {
        $data = $request->all();

        $informacionUser = InformacionUser::where('No_document', $request->info_usuario['No_document'])->first();

        if($informacionUser){
            return response()->json([
                'success' => true,
                'message' => 'Cédula ya registrada.',
            ], 409);
        }

        DB::beginTransaction();

        try {
            $info = $request->info_usuario;

            // Registro rápido: los campos no obligatorios llegan como null
            // (columnas de informacion_users nullable) o con '' en las
            // columnas NOT NULL de pacientes.
            $informacionUser = InformacionUser::create([
                'name' => $info['name'],
                'No_document' => $info['No_document'],
                // Registro rápido: type_doc con valor por defecto, contacto
                // y datos clínicos opcionales (columnas nullable)
                'type_doc' => $info['type_doc'] ?? 'CC',
                'celular' => $info['celular'] ?? null,
                'telefono' => $info['telefono'] ?? null,
                'nacimiento' => $info['nacimiento'] ?? null,
                'direccion' => $info['direccion'] ?? null,
                'municipio' => $info['municipio'] ?? null,
                'departamento' => $info['departamento'] ?? null,
                'barrio' => $info['barrio'] ?? null,
                'zona' => $info['zona'] ?? null,
            ]);

            $paciente = new Paciente();
            $paciente->id_infoUsuario = $informacionUser->id;
            $paciente->id_eps = $request->id_eps;
            $paciente->genero = $request->genero ?? '';
            $paciente->sexo = $request->sexo ?? '';
            $paciente->regimen = $request->regimen ?? '';
            $paciente->vulnerabilidad = $request->vulnerabilidad ?? '';
            $paciente->save();

            $idsEnviados = collect($data['plan_manejo_procedimientos'] ?? [])->pluck('id')->filter()->toArray();
            Plan_manejo_procedimiento::where('id_paciente', $paciente->id)
                ->whereNotIn('id', $idsEnviados)
                ->delete();
            foreach ($data['plan_manejo_procedimientos'] ?? [] as $item) {
                Plan_manejo_procedimiento::updateOrCreate(
                    ['id' => $item['id'] ?? null],
                    [
                        ...$item,
                        'id_paciente' => $paciente->id
                    ]
                );
            }

            $idsAntecedentes = collect($data['antecedente'] ?? [])->pluck('id')->filter()->toArray();
            Antecedente::where('id_paciente', $paciente->id)
                ->whereNotIn('id', $idsAntecedentes)
                ->delete();
            foreach ($data['antecedente'] ?? [] as $item) {
                Antecedente::updateOrCreate(
                    ['id' => $item['id'] ?? null],
                    [
                        ...$item,
                        'id_paciente' => $paciente->id
                    ]
                );
            }

            if (!empty($request->convenio_id)) {
                DB::table('paciente_has_convenios')->insert([
                    'id_paciente' => $paciente->id,
                    'id_convenio' => $request->convenio_id
                ]);
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Paciente registrado exitosamente.',
                'informacion' => $informacionUser,
                'paciente' => $paciente
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Error al registrar Paciente', ['exception' => $e]);
            return response()->json(['success' => false, 'message' => 'Error al registrar Paciente'], 500);
        }
    }

    /**
     * Display the specified resource.
     *
     * @param  \App\Models\Paciente  $paciente
     * @return \Illuminate\Http\Response
     */
    public function show(Paciente $paciente)
    {
        if (!Acceso::puedeVerPaciente((int) $paciente->id)) {
            return response()->json(['success' => false, 'message' => 'No autorizado para acceder a este paciente'], 403);
        }

        return $paciente;
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\Models\Paciente  $paciente
     * @return \Illuminate\Http\Response
     */
    public function update(UpdatePacienteRequest $request, Paciente $paciente)
    {
        if ($request->filled('id') && !Acceso::puedeVerPaciente((int) $request->id)) {
            return response()->json(['success' => false, 'message' => 'No autorizado para modificar este paciente'], 403);
        }

        $data = $request->all();

        $informacionUser = InformacionUser::where('No_document', $request->info_usuario['No_document'])->first();

        DB::beginTransaction();

        try {
            $informacionUser->update([
                'name' => $request->info_usuario['name'],
                'No_document' => $request->info_usuario['No_document'],
                'type_doc' => $request->info_usuario['type_doc'],
                'celular' => $request->info_usuario['celular'],
                'telefono' => $request->info_usuario['telefono'],
                'nacimiento' => $request->info_usuario['nacimiento'],
                'direccion' => $request->info_usuario['direccion'],
                'municipio' => $request->info_usuario['municipio'],
                'departamento' => $request->info_usuario['departamento'],
                'barrio' => $request->info_usuario['barrio'],
                'zona' => $request->info_usuario['zona'],
            ]);

            $paciente = Paciente::where('id', $request->id)->first();

            $paciente->id_eps = $request->id_eps;
            $paciente->genero = $request->genero;
            $paciente->sexo = $request->sexo;
            $paciente->regimen = $request->regimen;
            $paciente->vulnerabilidad = $request->vulnerabilidad;
            $paciente->estado = $request->estado;
            $paciente->save();

            $idsEnviados = collect($data['plan_manejo_procedimientos'] ?? [])->pluck('id')->filter()->toArray();
            Plan_manejo_procedimiento::where('id_paciente', $paciente->id)
                ->whereNotIn('id', $idsEnviados)
                ->delete();
            foreach ($data['plan_manejo_procedimientos'] ?? [] as $item) {
                Plan_manejo_procedimiento::updateOrCreate(
                    ['id' => $item['id'] ?? null],
                    [
                        ...$item,
                        'id_paciente' => $paciente->id
                    ]
                );
            }

            $idsAntecedentes = collect($data['antecedente'] ?? [])->pluck('id')->filter()->toArray();
            Antecedente::where('id_paciente', $paciente->id)
                ->whereNotIn('id', $idsAntecedentes)
                ->delete();
            foreach ($data['antecedente'] ?? [] as $item) {
                Antecedente::updateOrCreate(
                    ['id' => $item['id'] ?? null],
                    [
                        ...$item,
                        'id_paciente' => $paciente->id
                    ]
                );
            }

            if (!empty($request->convenio_id)) {
                if($request->convenio_id === 'Sin convenio') {
                    DB::table('paciente_has_convenios')->where('id_paciente', $paciente->id)->delete();
                } else {
                    $convenio = Paciente_has_convenio::where('id_paciente', $paciente->id)->first();
                    if($convenio){
                        $convenio->id_convenio = $request->convenio_id;
                        $convenio->save();
                    } else {
                        DB::table('paciente_has_convenios')->insert([
                            'id_paciente' => $paciente->id,
                            'id_convenio' => $request->convenio_id
                        ]);
                    }
                }
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Paciente actualizado exitosamente.',
                'informacion' => $informacionUser,
                'paciente' => $paciente
            ], 200);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Error al actualizar Paciente', ['exception' => $e]);
            return response()->json(['success' => false, 'message' => 'Error al actualizar Paciente'], 500);
        }
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \App\Models\Paciente  $paciente
     * @return \Illuminate\Http\Response
     */
    public function destroy(Request $request, Paciente $paciente)
    {
        // Actualizar información del usuario
        $paciente = Paciente::find($request->id);

        if($paciente && !Acceso::puedeVerPaciente((int) $paciente->id)) {
            return response()->json(['success' => false, 'message' => 'No autorizado para deshabilitar este paciente'], 403);
        }

        if($paciente){
            $paciente->estado = 0;
            $paciente->save();

            // Cancelar citas inactivas del paciente
            Cita::where('id_paciente', $paciente->id)
                ->where('estado', 'Inactiva')
                ->update([
                    'estado' => 'cancelada',
                    'motivo_cancelacion' => 'Paciente eliminado',
                ]);
        }

        // Respuesta
        return response()->json([
            'success' => true,
            'message' => 'Paciente deshabilitado exitosamente.',
            'data' => $paciente
        ], 200);
    }
}
