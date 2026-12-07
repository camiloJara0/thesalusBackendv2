<?php

namespace App\Http\Controllers;

use App\Models\Servicio;
use App\Models\Plantilla;
use App\Models\PlantillaVersion;
use App\Models\PlantillaSeccion;
use App\Models\PlantillaCampo;
use App\Models\ServicioClinico;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\Cita;

class ServicioController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        $servicio = Servicio::where('estado', 1)->get();

        return response()->json([
            'success' => true,
            'data' => $servicio
        ]);
    }

    /**
     * Store a newly created resource in storage.
     *
     * Crea el servicio legacy Y el catálogo nuevo (`servicios`) vinculado a una
     * VERSIÓN DE PLANTILLA propia: parte de la plantilla base indicada
     * (`plantilla_base`) y oculta las secciones opcionales NO seleccionadas en
     * `secciones_visibles` (mostrar/ocultar secciones opcionales).
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|min:5|max:255',
            'plantilla' => 'required|string',
            'plantilla_base' => 'nullable|integer|exists:plantillas,id',
            'secciones_visibles' => 'nullable|array',
            'secciones_visibles.*' => 'string',
        ]);

        DB::beginTransaction();

        try {
            // 1. Servicio legacy (camino de ejecución actual)
            $servicio = new Servicio();
            $servicio->plantilla = $request->plantilla;
            $servicio->name = $request->name;
            $servicio->save();

            // 2. Versión de plantilla propia del servicio (secciones opcionales recortadas)
            $idVersion = null;

            if ($request->filled('plantilla_base')) {
                $base = Plantilla::with('versionActual.secciones.campos')->find($request->plantilla_base);
                $versionBase = $base?->versionActual;

                if ($base && $versionBase) {
                    $visibles = $request->secciones_visibles ?? [];
                    $secciones = [];

                    foreach ($versionBase->secciones->sortBy('orden') as $seccion) {
                        // Las secciones obligatorias SIEMPRE van; las opcionales
                        // solo si el administrador las marcó como visibles
                        if (!$seccion->requerida && !in_array($seccion->clave, $visibles, true)) {
                            continue;
                        }

                        $secciones[] = [
                            'clave' => $seccion->clave,
                            'nombre' => $seccion->nombre,
                            'requerida' => (bool) $seccion->requerida,
                            'visible_si' => $seccion->visible_si,
                            'campos' => $seccion->campos->map(fn ($c) => [
                                'clave' => $c->clave,
                                'label' => $c->label,
                                'tipo' => $c->tipo,
                                'nivel_extraccion' => $c->nivel_extraccion,
                                'grupo_clave' => $c->grupo_clave,
                                'opciones' => $c->opciones,
                                'validaciones' => $c->validaciones,
                                'valor_defecto' => $c->valor_defecto,
                                'obligatorio' => (bool) $c->obligatorio,
                                'obligatorio_si' => $c->obligatorio_si,
                                'visible_si' => $c->visible_si,
                                'ayuda' => $c->ayuda,
                                'orden' => $c->orden,
                            ])->values()->all(),
                        ];
                    }

                    $siguiente = (int) PlantillaVersion::where('id_plantilla', $base->id)->max('version') + 1;
                    $nuevaVersion = PlantillaVersion::create([
                        'id_plantilla' => $base->id,
                        'id_version_origen' => $versionBase->id,
                        'version' => $siguiente,
                        'vigencia_desde' => now(),
                        'cambios' => "Versión propia del servicio: {$request->name}",
                        'estado' => 'activa',
                    ]);

                    foreach ($secciones as $orden => $s) {
                        $registro = PlantillaSeccion::create([
                            'id_plantilla_version' => $nuevaVersion->id,
                            'clave' => $s['clave'],
                            'nombre' => $s['nombre'],
                            'orden' => $orden,
                            'requerida' => $s['requerida'],
                            'visible_si' => $s['visible_si'],
                        ]);

                        foreach ($s['campos'] as $i => $c) {
                            PlantillaCampo::create([
                                'id_plantilla_version' => $nuevaVersion->id,
                                'id_seccion' => $registro->id,
                                'clave' => $c['clave'],
                                'label' => $c['label'],
                                'tipo' => $c['tipo'],
                                'nivel_extraccion' => $c['nivel_extraccion'],
                                'grupo_clave' => $c['grupo_clave'],
                                'opciones' => $c['opciones'],
                                'validaciones' => $c['validaciones'],
                                'valor_defecto' => $c['valor_defecto'],
                                'obligatorio' => $c['obligatorio'],
                                'obligatorio_si' => $c['obligatorio_si'],
                                'visible_si' => $c['visible_si'],
                                'ayuda' => $c['ayuda'],
                                'orden' => $i,
                            ]);
                        }
                    }

                    $idVersion = $nuevaVersion->id;
                }
            }

            // 3. Catálogo nuevo `servicios` enlazado a la versión
            $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '_', substr($request->name, 0, 30)));
            ServicioClinico::create([
                'codigo' => trim($slug, '_') . '_s' . $servicio->id,
                'nombre' => $request->name,
                'id_plantilla_version_actual' => $idVersion,
                'id_servicio_legacy' => $servicio->id,
                'estado' => true,
            ]);

            DB::commit();

            Audit::log('servicio.creado', [
                'modelo' => 'servicio', 'modelo_id' => $servicio->id,
                'descripcion' => "Servicio {$request->name} creado",
                'datos' => [
                    'plantilla' => $request->plantilla,
                    'plantilla_base' => $request->plantilla_base,
                    'secciones_visibles' => $request->secciones_visibles,
                    'id_plantilla_version' => $idVersion,
                ],
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Servicio creado exitosamente.',
                'data' => $servicio,
                'id_plantilla_version' => $idVersion,
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();
            \Log::error('Error al crear servicio', ['exception' => $e]);
            return response()->json(['success' => false, 'message' => 'Error al crear el servicio'], 500);
        }
    }

    /**
     * Display the specified resource.
     *
     * @param  \App\Models\Servicio  $servicio
     * @return \Illuminate\Http\Response
     */
    public function show(Servicio $servicio)
    {
        return $servicio;
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\Models\Servicio  $servicio
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, Servicio $servicio)
    {
        // Actualizar los campos
        $servicio = Servicio::where('id', $request->id)->first();
        if ($servicio) {
            $servicio->name = $request->name;
            $servicio->save();
        }

        return response()->json([
            'success' => true,
            'message' => 'Servicio actualizado exitosamente.',
            'data' => $servicio
        ], 200);
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \App\Models\Servicio  $servicio
     * @return \Illuminate\Http\Response
     */
    public function destroy(Request $request, Servicio $servicio)
    {
        // Buscar el servicio por ID
        $servicio = Servicio::where('id', $request->id)->first();

        if ($servicio) {
            // Cancelar todas las citas que tengan este servicio
            Cita::where('id_servicio', $servicio->id)
                ->update([
                    'estado' => 'cancelada',
                    'motivo_cancelacion' => 'Servicio eliminado',
                ]);

            // Desactivar también en el catálogo nuevo
            ServicioClinico::where('id_servicio_legacy', $servicio->id)->update(['estado' => false]);

            // Desactivar el servicio
            $servicio->estado = 0;
            $servicio->save();

            return response()->json([
                'success' => true,
                'message' => 'Servicio eliminado exitosamente.',
            ], 200);
        }

        return response()->json([
            'success' => false,
            'message' => 'Servicio no encontrado.',
        ], 404);
    }
}
