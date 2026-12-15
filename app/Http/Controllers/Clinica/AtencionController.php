<?php

namespace App\Http\Controllers\Clinica;

use App\Http\Controllers\Controller;
use App\Models\Analisis;
use App\Services\Clinica\HistoriaHydrator;
use App\Services\PdfAlmacenService;
use App\Services\PdfExportService;
use App\Support\Acceso;
use Illuminate\Http\Request;

/**
 * FASE 2 — Endpoints de lectura servidos desde el modelo híbrido
 * (`atenciones`), con forma de respuesta idéntica a los endpoints legacy de
 * `HistoriaClinicaController`. Conviven con los legacy hasta el corte (Fase 4).
 */
class AtencionController extends Controller
{
    public function __construct(private HistoriaHydrator $hydrator)
    {
    }

    /** Equivalente a GET /v1/traeDatosHistoria (orden ascendente por id, como legacy) */
    public function traeDatosHistoria()
    {
        $datos = collect($this->hydrator->paginado(['limite' => 20000]))
            ->sortBy('id')
            ->values()
            ->all();

        return response()->json(['success' => true, 'data' => $datos]);
    }

    /** Equivalente a GET /v1/analisisInicial */
    public function analisisInicial()
    {
        return response()->json([
            'success' => true,
            'data' => $this->hydrator->inicial(200),
        ]);
    }

    /** Equivalente a POST /v1/analisisPaciente */
    public function analisisPaciente(Request $request)
    {
        if ($request->filled('id') && !Acceso::puedeVerPaciente((int) $request->id)) {
            return response()->json([
                'success' => false,
                'message' => 'No autorizado para acceder a este paciente',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'data' => $this->hydrator->porPaciente((int) $request->id),
        ]);
    }

    /** Equivalente a POST /v1/analisisPaginado */
    public function analisisPaginado(Request $request)
    {
        $paciente = $request->input('paciente_id');

        if (!empty($paciente) && !Acceso::puedeVerPaciente((int) $paciente)) {
            return response()->json([
                'success' => false,
                'message' => 'No autorizado para acceder a este paciente',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'data' => $this->hydrator->paginado($request->all()),
        ]);
    }

    /** Equivalente a POST /v1/analisisFiltrado */
    public function analisisFiltrado(Request $request)
    {
        if ($request->filled('paciente_id') && !Acceso::puedeVerPaciente((int) $request->paciente_id)) {
            return response()->json([
                'success' => false,
                'message' => 'No autorizado para acceder a este paciente',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'data' => $this->hydrator->filtrado($request->all()),
        ]);
    }

    /** Equivalente a GET /v1/analisis/{id}/completa */
    public function analisisCompleta($id)
    {
        $datos = $this->hydrator->completa((int) $id);

        if (!$datos) {
            return response()->json([
                'success' => false,
                'message' => 'Registro clinico no encontrado',
            ], 404);
        }

        if (!Acceso::puedeVerAnalisis((int) $id)) {
            return response()->json([
                'success' => false,
                'message' => 'No autorizado para acceder a este registro clinico',
            ], 403);
        }

        return response()->json(['success' => true, 'data' => $datos]);
    }

    /** Equivalente a GET /v1/filtrosAnalisis (años por created_at, paridad exacta con legacy) */
    public function filtrosAnalisis()
    {
        $años = \App\Models\Atencion::query()
            ->whereNotNull('id_analisis')
            ->selectRaw('YEAR(created_at) as anio')
            ->distinct()->orderBy('anio')->pluck('anio');

        $profesionales = \Illuminate\Support\Facades\DB::table('profesionals')
            ->join('informacion_users', 'profesionals.id_infoUsuario', '=', 'informacion_users.id')
            ->select('informacion_users.name')
            ->distinct()
            ->pluck('name');

        return response()->json([
            'success' => true,
            'data' => ['años' => $años, 'profesionales' => $profesionales],
        ]);
    }

    /**
     * BORRADORES: atenciones en estado 'borrador' (sin id_analisis, no
     * aparecen en consultas/exportaciones actuales). Un Profesional solo ve
     * los suyos (created_by); Admin/SuperAdmin pueden revisarlos todos.
     */
    public function borradores(Request $request)
    {
        $usuario = $request->user();

        $consulta = \App\Models\Atencion::query()
            ->whereNull('id_analisis')
            ->where('estado', 'borrador')
            ->with(['paciente.infoUsuario', 'servicioClinico.plantillaVersion.plantilla']);

        if (Acceso::esProfesional()) {
            $consulta->where('created_by', $usuario->id);
        }

        if ($request->filled('id_paciente')) {
            $consulta->where('id_paciente', (int) $request->id_paciente);
        }

        $borradores = $consulta->orderByDesc('updated_at')->limit(50)->get()->map(fn ($a) => [
            'id' => $a->id,
            'id_paciente' => $a->id_paciente,
            'name_paciente' => $a->paciente?->infoUsuario?->name ?? '',
            'No_document_paciente' => $a->paciente?->infoUsuario?->No_document ?? '',
            'id_servicio' => $a->servicioClinico?->id_servicio_legacy,
            'servicio' => $a->servicioClinico?->nombre ?? '',
            // Nombre legacy de la plantilla (servicio.plantilla), clave con la
            // que el front resuelve el builder de registro (RenderizadorPlantillas).
            'plantilla' => $a->servicioClinico?->id_servicio_legacy
                ? (\App\Models\Servicio::where('id', $a->servicioClinico->id_servicio_legacy)->value('plantilla') ?? '')
                : '',
            'resumen' => $a->resumen,
            'valores' => $a->valores,
            'detalles' => $a->detalles->map(fn ($d) => [
                'grupo' => $d->grupo, 'clave' => $d->clave, 'orden' => $d->orden,
                'texto' => $d->texto, 'texto_largo' => $d->texto_largo,
                'numero' => $d->numero, 'fecha' => $d->fecha, 'hora' => $d->hora,
                'booleano' => $d->booleano,
                ...(is_array($d->extras) ? $d->extras : (json_decode($d->extras ?? '[]', true) ?: [])),
            ])->groupBy('grupo')->toArray(),
            'id_cita' => $a->id_cita,
            'fecha_atencion' => $a->fecha_atencion,
            'created_by' => $a->created_by,
            'created_at' => $a->created_at,
            'updated_at' => $a->updated_at,
        ]);

        return response()->json(['success' => true, 'data' => $borradores]);
    }

    /**
     * ANULAR BORRADOR: usado al FINALIZAR un borrador de plantilla legacy
     * (Terapia/Nota) por el flujo normal de registrarHistoria, que no conoce
     * el borrador: el front anula el borrador tras el registro exitoso para
     * que no queden duplicados en el listado de borradores.
     * Solo el creador (Profesional) o Admin/SuperAdmin.
     */
    public function anularBorrador(Request $request, $id)
    {
        $atencion = \App\Models\Atencion::where('estado', 'borrador')
            ->whereNull('id_analisis')
            ->find($id);

        if (!$atencion) {
            return response()->json(['success' => false, 'message' => 'Borrador no encontrado'], 404);
        }

        if ($request->user()->rol === 'Profesional'
            && (int) $atencion->created_by !== (int) $request->user()->id) {
            return response()->json(['success' => false, 'message' => 'Solo el profesional que creó el borrador puede anularlo'], 403);
        }

        \DB::transaction(function () use ($atencion) {
            $atencion->estado = 'anulado';
            $atencion->save();
            $atencion->delete();
        });

        \App\Support\Audit::log('atencion.motor.borrador_anulado', [
            'modelo' => 'atenciones', 'modelo_id' => (int) $id,
            'descripcion' => 'Borrador anulado al finalizar el registro',
        ]);

        return response()->json(['success' => true], 200);
    }

    /**
     * MOTOR DE ESCRITURA (registro cl��nico v��a plantilla dinǭmica).
     * Delega en AtencionEscritorMotor: valida contra la plantilla vigente del
     * servicio, escribe el espejo legacy y replica al modelo h��brido.
     */
    public function guardar(Request $request)
    {
        $resultado = \App\Services\Clinica\AtencionEscritorMotor::guardar($request);

        if (isset($resultado['error'])) {
            [$mensaje, $codigo] = $resultado['error'];
            $body = is_array($mensaje) ? ['success' => false, 'message' => 'Datos incompletos', 'errores' => $mensaje] : ['success' => false, 'message' => $mensaje];
            return response()->json($body, $codigo);
        }

        return response()->json($resultado['data'], 201);
    }

    /**
     * PDF individual de las plantillas del motor (Cuidado del Paciente y
     * Valoración de Heridas). Mismo mecanismo que {Servicio}/{id}/pdf de los
     * demás servicios: reutiliza el PDF almacenado en S3 y, si no existe,
     * lo genera con la lógica ÚNICA (PdfExportService::renderizarDocumento)
     * y lo sube al repositorio para futuras exportaciones.
     */
    public function imprimir($id)
    {
        $analisis = Analisis::with('servicio')->find($id);

        if (!$analisis) {
            return response()->json(['success' => false, 'message' => 'Registro clinico no encontrado'], 404);
        }

        $plantilla = $analisis->servicio->plantilla ?? null;

        if (!in_array($plantilla, ['Cuidado del Paciente', 'Valoración de Heridas'], true)) {
            return response()->json(['success' => false, 'message' => 'Servicio no válido para este endpoint'], 400);
        }

        if (!Acceso::puedeVerAnalisis((int) $analisis->id)) {
            return response()->json(['success' => false, 'message' => 'No autorizado para acceder a este registro clinico'], 403);
        }

        $exportador = app(PdfExportService::class);
        $almacen = app(PdfAlmacenService::class);

        $bytes = null;
        $nombre = $exportador->construirNombre($plantilla, $analisis);

        // 1) Reutilizar el PDF almacenado en el repositorio (S3)
        if ($almacen->disponible() && $almacen->existe($analisis)) {
            $tmp = tempnam(sys_get_temp_dir(), 'pdf');
            if ($tmp && $almacen->descargarA($analisis, $tmp)) {
                $bytes = @file_get_contents($tmp);
                @unlink($tmp);
            }
        }

        // 2) Generar con la lógica única y almacenar para futuras exportaciones
        if ($bytes === null || $bytes === false) {
            $lista = $exportador->cargarAnalisis([$analisis->id]);
            $documento = $lista->isNotEmpty()
                ? $exportador->renderizarDocumento($lista->first(), $exportador->construirContexto($lista))
                : null;

            if ($documento === null) {
                return response()->json(['success' => false, 'message' => 'No fue posible generar el PDF'], 500);
            }

            $bytes = $documento['bytes'];
            $nombre = $documento['nombre'];

            if ($almacen->disponible()) {
                $almacen->almacenarBytes($analisis, $bytes);
            }
        }

        return response($bytes, 200)
            ->header('Content-Type', 'application/pdf')
            ->header('Access-Control-Allow-Origin', '*')
            ->header('Access-Control-Expose-Headers', 'Content-Disposition')
            ->header('Content-Disposition', 'attachment; filename="' . $nombre . '"');
    }
}
