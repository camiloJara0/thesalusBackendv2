<?php

namespace App\Http\Controllers\Clinica;

use App\Http\Controllers\Controller;
use App\Models\Plantilla;
use App\Models\PlantillaVersion;
use App\Models\PlantillaSeccion;
use App\Models\PlantillaCampo;
use App\Models\ServicioClinico;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Motor de plantillas — administración del catálogo.
 * SOLO DESARROLLADORES (rol SuperAdmin): define/actualiza plantillas,
 * secciones y campos que luego consumen los formularios del frontend.
 *
 * La creación de un SERVICIO (con selección de secciones opcionales) vive en
 * ServicioController; aquí solo se gestiona el catálogo.
 */
class PlantillaController extends Controller
{
    private function autorizar(Request $request)
    {
        if ($request->user()?->rol !== 'SuperAdmin') {
            return response()->json(['success' => false, 'message' => 'Solo desarrolladores (SuperAdmin) pueden gestionar plantillas'], 403);
        }

        return null;
    }

    /** Listado del catálogo con su versión activa. */
    public function index(Request $request)
    {
        // if ($respuesta = $this->autorizar($request)) return $respuesta;

        $plantillas = Plantilla::with('versionActual.secciones.campos')->orderBy('codigo')->get();

        return response()->json(['success' => true, 'data' => $plantillas]);
    }

    /** Definición completa de una plantilla (version activa) para el diseñador/preview. */
    public function show(Request $request, $id)
    {
        // if ($respuesta = $this->autorizar($request)) return $respuesta;

        $plantilla = Plantilla::with(['versiones', 'versionActual.secciones.campos'])->find($id);

        if (!$plantilla) {
            return response()->json(['success' => false, 'message' => 'Plantilla no encontrada'], 404);
        }

        return response()->json(['success' => true, 'data' => $plantilla]);
    }

    /**
     * Definición de la plantilla VIGENTE de un servicio (id legacy `servicio`).
     * Endpoint de lectura para profesionales: alimenta los formularios de
     * registro clínico (uso del motor). NO requiere SuperAdmin.
     */
    public function porServicio(Request $request, $idServicio)
    {
        $servicio = ServicioClinico::with('plantillaVersion.secciones.campos')
            ->where('id_servicio_legacy', $idServicio)
            ->where('estado', true)
            ->first();

        if (!$servicio || !$servicio->plantillaVersion) {
            // Fallback: no fue configurado en el nuevo catálogo
            return response()->json([
                'success' => false,
                'sin_plantilla' => true,
                'message' => 'El servicio no tiene una plantilla configurada',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'servicio' => $servicio->only(['id', 'codigo', 'nombre', 'id_servicio_legacy']),
                'plantilla' => $servicio->plantillaVersion->plantilla,
                'version' => $servicio->plantillaVersion,
                'secciones' => $servicio->plantillaVersion->secciones->map(fn ($s) => [
                    'id' => $s->id,
                    'clave' => $s->clave,
                    'nombre' => $s->nombre,
                    'orden' => $s->orden,
                    'requerida' => (bool) $s->requerida,
                    'visible_si' => $s->visible_si,
                    'campos' => $s->campos,
                ]),
            ],
        ]);
    }

    /**
     * Crea una plantilla nueva (versión 1) a partir de la definición enviada
     * por el diseñador del Backoffice.
     *
     * Payload: { codigo, nombre, descripcion, secciones: [{clave, nombre, requerida, campos: [...]}] }
     */
    public function store(Request $request)
    {
        if ($respuesta = $this->autorizar($request)) return $respuesta;

        $datos = $request->validate([
            'codigo' => 'required|string|max:50|regex:/^[a-z0-9_]+$/|unique:plantillas,codigo',
            'nombre' => 'required|string|max:150',
            'descripcion' => 'nullable|string|max:1000',
            'secciones' => 'required|array|min:1',
            'secciones.*.clave' => 'required|string|max:50|regex:/^[a-z0-9_]+$/',
            'secciones.*.nombre' => 'required|string|max:100',
            'secciones.*.requerida' => 'boolean',
            'secciones.*.campos' => 'required|array|min:1',
            'secciones.*.campos.*.clave' => 'required|string|max:60|regex:/^[a-z0-9_]+$/',
            'secciones.*.campos.*.label' => 'required|string|max:150',
            'secciones.*.campos.*.tipo' => 'required|string|max:30',
            'secciones.*.campos.*.nivel_extraccion' => 'required|in:columna,json,detalle',
            'secciones.*.campos.*.grupo_clave' => 'nullable|string|max:60',
            'secciones.*.campos.*.opciones' => 'nullable|array',
            'secciones.*.campos.*.validaciones' => 'nullable|array',
            'secciones.*.campos.*.valor_defecto' => 'nullable',
            'secciones.*.campos.*.obligatorio' => 'boolean',
            'secciones.*.campos.*.obligatorio_si' => 'nullable|array',
            'secciones.*.campos.*.visible_si' => 'nullable|array',
            'secciones.*.campos.*.ayuda' => 'nullable|string|max:500',
            'secciones.*.campos.*.orden' => 'integer',
        ]);

        DB::beginTransaction();
        try {
            $plantilla = Plantilla::create([
                'codigo' => $datos['codigo'],
                'nombre' => $datos['nombre'],
                'descripcion' => $datos['descripcion'] ?? null,
            ]);

            $version = PlantillaVersion::create([
                'id_plantilla' => $plantilla->id,
                'version' => 1,
                'vigencia_desde' => now(),
                'cambios' => 'Versión inicial (diseñador)',
                'estado' => 'activa',
            ]);

            $this->guardarSecciones($version, $datos['secciones']);

            DB::commit();

            Audit::log('plantilla.creada', [
                'modelo' => 'plantillas', 'modelo_id' => $plantilla->id,
                'descripcion' => "Plantilla {$plantilla->codigo} creada por el diseñador",
                'datos' => ['secciones' => count($datos['secciones'])],
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Plantilla creada',
                'data' => Plantilla::with('versionActual.secciones.campos')->find($plantilla->id),
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();
            \Log::error('Error creando plantilla', ['exception' => $e]);
            return response()->json(['success' => false, 'message' => 'No se pudo crear la plantilla'], 500);
        }
    }

    /**
     * Crea una NUEVA VERSIÓN de la plantilla clonada desde una versión base,
     * conservando/aplicando las secciones enviadas (inmutabilidad de versiones).
     * Payload: { version_base?: id, secciones: [...] }
     */
    public function crearVersion(Request $request, $id)
    {
        if ($respuesta = $this->autorizar($request)) return $respuesta;

        $plantilla = Plantilla::find($id);

        if (!$plantilla) {
            return response()->json(['success' => false, 'message' => 'Plantilla no encontrada'], 404);
        }

        $datos = $request->validate([
            'version_base' => 'nullable|integer',
            'cambios' => 'nullable|string|max:1000',
            'secciones' => 'required|array|min:1',
        ]);

        DB::beginTransaction();
        try {
            $base = PlantillaVersion::where('id_plantilla', $plantilla->id)
                ->when($datos['version_base'] ?? null, fn ($q, $v) => $q->where('id', $v))
                ->orderByDesc('version')->first();

            $nueva = PlantillaVersion::create([
                'id_plantilla' => $plantilla->id,
                'version' => $base ? $base->version + 1 : 1,
                'vigencia_desde' => now(),
                'cambios' => $datos['cambios'] ?? 'Actualización desde el diseñador',
                'estado' => 'activa',
            ]);

            $this->guardarSecciones($nueva, $datos['secciones']);

            // Retirar la versión anterior y actualizar el catálogo de servicios
            if ($base) {
                $base->estado = 'retirada';
                $base->vigencia_hasta = now();
                $base->save();
            }

            ServicioClinico::where('id_plantilla_version_actual', $base->id ?? 0)
                ->update(['id_plantilla_version_actual' => $nueva->id]);

            DB::commit();

            Audit::log('plantilla.version_creada', [
                'modelo' => 'plantillas', 'modelo_id' => $plantilla->id,
                'descripcion' => "Nueva versión {$nueva->version} de {$plantilla->codigo}",
            ]);

            return response()->json([
                'success' => true,
                'message' => "Versión {$nueva->version} creada",
                'data' => Plantilla::with('versionActual.secciones.campos')->find($plantilla->id),
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();
            \Log::error('Error creando versión de plantilla', ['exception' => $e]);
            return response()->json(['success' => false, 'message' => 'No se pudo crear la versión'], 500);
        }
    }

    private function guardarSecciones(PlantillaVersion $version, array $secciones): void
    {
        // Reconstrucción total de la versión (idempotente por clave)
        $idsSecciones = PlantillaSeccion::where('id_plantilla_version', $version->id)->pluck('id');
        PlantillaCampo::whereIn('id_seccion', $idsSecciones)->delete();
        PlantillaSeccion::where('id_plantilla_version', $version->id)->delete();

        foreach ($secciones as $orden => $seccion) {
            $registro = PlantillaSeccion::create([
                'id_plantilla_version' => $version->id,
                'clave' => $seccion['clave'],
                'nombre' => $seccion['nombre'],
                'orden' => $orden,
                'requerida' => $seccion['requerida'] ?? true,
                'visible_si' => $seccion['visible_si'] ?? null,
            ]);

            foreach ($seccion['campos'] as $i => $campo) {
                PlantillaCampo::create([
                    'id_plantilla_version' => $version->id,
                    'id_seccion' => $registro->id,
                    'clave' => $campo['clave'],
                    'label' => $campo['label'],
                    'tipo' => $campo['tipo'],
                    'nivel_extraccion' => $campo['nivel_extraccion'],
                    'grupo_clave' => $campo['grupo_clave'] ?? null,
                    'opciones' => $campo['opciones'] ?? null,
                    'validaciones' => $campo['validaciones'] ?? null,
                    'valor_defecto' => $campo['valor_defecto'] ?? null,
                    'obligatorio' => $campo['obligatorio'] ?? false,
                    'obligatorio_si' => $campo['obligatorio_si'] ?? null,
                    'visible_si' => $campo['visible_si'] ?? null,
                    'ayuda' => $campo['ayuda'] ?? null,
                    'orden' => $campo['orden'] ?? $i,
                ]);
            }
        }
    }
}
