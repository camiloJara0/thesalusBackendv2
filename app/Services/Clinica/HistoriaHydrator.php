<?php

namespace App\Services\Clinica;

use App\Models\Atencion;
use App\Models\AtencionDetalle;
use App\Models\MigracionLog;
use App\Models\ServicioClinico;
use App\Models\Analisis;
use App\Models\Historia_Clinica;
use App\Models\Examen_fisico;
use App\Models\Plan_manejo_medicamento;
use App\Models\Plan_manejo_procedimiento;
use App\Models\Diagnostico;
use App\Models\Enfermedad;
use App\Models\Nota;
use App\Models\Descripcion_nota;
use App\Models\Terapia;
use App\Models\Cita;
use App\Models\Profesional;
use App\Models\Servicio;
use App\Support\Acceso;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * FASE 2 — Adaptador de lectura del modelo híbrido.
 *
 * Sirve los datos desde `atenciones` (espina nueva) hidratándolos a la MISMA
 * forma de respuesta que los endpoints legacy de Analisis, de modo que el
 * frontend no cambie. Estrategia:
 *
 *  - Registros migrados (presentes en migracion_log): espina desde
 *    `atenciones`; detalle reconstruido desde `valores` + `atencion_detalles`.
 *  - Registros aún no migrados (creados en legacy tras el backfill, antes del
 *    corte): fallback directo a `Analisis::with(...)`.
 *  - `diagnosticos` (CIE-10) y `diagnostico_relacionados` (CIF): SIEMPRE desde
 *    sus tablas de primera clase (decisión para RIPS/Facturación).
 */
class HistoriaHydrator
{
    // ══════════════════════════════ LISTADOS ══════════════════════════════

    /**
     * Normaliza un valor de filtro: los multi-select llegan como array;
     * los textos libres como string. Devuelve lista plana de escalares.
     */
    private function valoresFiltro(mixed $v): array
    {
        if ($v === null || $v === '') {
            return [];
        }
        if (!is_array($v)) {
            return [is_scalar($v) ? (string) $v : ''];
        }
        return array_values(array_filter(
            $v,
            fn ($x) => is_scalar($x) && trim((string) $x) !== ''
        ));
    }

    /** Término de búsqueda como texto plano (ignora arrays vacíos y nulos). */
    private function terminoBusqueda(mixed $v): string
    {
        $lista = $this->valoresFiltro($v);
        return trim(implode(' ', $lista));
    }

    /** Filtro de servicio: array → whereIn exacto; escalar → igualdad. */
    private function filtroServicioPorPlantilla($q, mixed $valor, string $columna = 'plantilla'): void
    {
        $valores = $this->valoresFiltro($valor);
        if (empty($valores)) {
            return;
        }
        if (count($valores) === 1) {
            $q->where($columna, $valores[0]);
            return;
        }
        $q->whereIn($columna, $valores);
    }

    /** Filtro de texto (name/profesional): array → whereIn; escalar → like. */
    private function filtroTextoEn($q, mixed $valor, string $columna, string $tabla = ''): void
    {
        $valores = $this->valoresFiltro($valor);
        if (empty($valores)) {
            return;
        }
        $col = $tabla !== '' ? "{$tabla}.{$columna}" : $columna;
        if (count($valores) === 1) {
            $q->where($col, 'like', "%{$valores[0]}%");
            return;
        }
        $q->where(function ($w) use ($col, $valores) {
            foreach ($valores as $v) {
                $w->orWhere($col, 'like', "%{$v}%");
            }
        });
    }

    /**
     * Listado paginado por cursor (equivalente a analisisPaginado).
     * Params: ultimo_id, limite, servicio (plantilla), paciente_id.
     */
    public function paginado(array $p): array
    {
        $limite = (int) ($p['limite'] ?? 20);
        $ultimoId = (int) ($p['ultimo_id'] ?? 0);

        $desdeNuevo = $this->queryNuevo($p)
            ->when($ultimoId > 0, fn ($q) => $q->where('id', '<', $ultimoId))
            ->orderByDesc('id')->limit($limite)->get();

        $idsMapeados = MigracionLog::select('id_analisis');
        $desdeLegacy = Analisis::with($this->cargaLegacy())
            ->whereNotIn('id', $idsMapeados)
            ->when(!empty($this->valoresFiltro($p['servicio'] ?? null)), fn ($q) => $q->whereHas('servicio', fn ($s) => $this->filtroServicioPorPlantilla($s, $p['servicio'])))
            ->when(!empty($p['paciente_id']), fn ($q) => $q->whereHas('historia', fn ($s) => $s->where('id_paciente', $p['paciente_id'])))
            ->when($this->terminoBusqueda($p['busqueda'] ?? '') !== '', fn ($q) => $this->filtroBusquedaTextoLegacy($q, $this->terminoBusqueda($p['busqueda'])))
            ->when($ultimoId > 0, fn ($q) => $q->where('id', '<', $ultimoId))
            ->orderByDesc('id')->limit($limite)->get();

        return $desdeLegacy->toBase()
            ->merge($desdeNuevo->map(fn ($a) => $this->hidratar($a)))
            ->sortByDesc('id')
            ->values()
            ->take($limite)
            ->all();
    }

    /** Últimos N registros (equivalente a analisisInicial). */
    public function inicial(int $limite = 200): array
    {
        return $this->paginado(['limite' => $limite]);
    }

    /** Listado por paciente y plantilla (equivalente a analisisPaciente). */
    public function porPaciente(int $idPaciente, array $plantillas = ['Nota', 'Medicina', 'Terapia', 'Evolucion', 'Trabajo Social', 'Cuidado del Paciente', 'Valoración de Heridas'], int $porPlantilla = 30): array
    {
        $salida = [];

        foreach ($plantillas as $plantilla) {
            $salida[] = $this->paginado([
                'limite' => $porPlantilla,
                'servicio' => $plantilla,
                'paciente_id' => $idPaciente,
            ]);
        }

        return $salida;
    }

    /** Listado filtrado (equivalente a analisisFiltrado). */
    public function filtrado(array $p): array
    {
        $nuevo = $this->queryNuevo($p, $p)
            ->when(!empty($p['fecha_inicio']) && !empty($p['fecha_fin']), fn ($q) => $q->whereBetween('created_at', [$p['fecha_inicio'], $p['fecha_fin']]))
            ->when(!empty($p['fecha_mes']), fn ($q) => $q->whereMonth('created_at', $p['fecha_mes']))
            ->when(!empty($p['fecha_año']) || !empty($p['fecha_anio']), fn ($q) => $q->whereYear('created_at', $p['fecha_año'] ?? $p['fecha_anio']))
            ->orderByDesc('id')->limit(100)->get();

        $idsMapeados = MigracionLog::select('id_analisis');
        $legacy = Analisis::with($this->cargaLegacy())
            ->whereNotIn('id', $idsMapeados)
            ->when(!empty($p['paciente_id']), fn ($q) => $q->whereHas('historia', fn ($s) => $s->where('id_paciente', $p['paciente_id'])))
            ->when(!empty($this->valoresFiltro($p['servicio'] ?? null)), fn ($q) => $q->whereHas('servicio', fn ($s) => $this->filtroTextoEn($s, $p['servicio'], 'name')))
            ->when(!empty($this->valoresFiltro($p['plantilla'] ?? null)), fn ($q) => $q->whereHas('servicio', fn ($s) => $this->filtroTextoEn($s, $p['plantilla'], 'plantilla')))
            ->when(!empty($p['fecha_inicio']) && !empty($p['fecha_fin']), fn ($q) => $q->whereBetween('created_at', [$p['fecha_inicio'], $p['fecha_fin']]))
            ->when(!empty($p['fecha_mes']), fn ($q) => $q->whereMonth('created_at', $p['fecha_mes']))
            ->when(!empty($p['fecha_año']) || !empty($p['fecha_anio']), fn ($q) => $q->whereYear('created_at', $p['fecha_año'] ?? $p['fecha_anio']))
            ->when(!empty($this->valoresFiltro($p['profesional'] ?? null)), fn ($q) => $q->whereHas('profesional.infoUsuario', fn ($s) => $this->filtroTextoEn($s, $p['profesional'], 'name')))
            ->when($this->terminoBusqueda($p['busqueda'] ?? '') !== '', fn ($q) => $this->filtroBusquedaTextoLegacy($q, $this->terminoBusqueda($p['busqueda'])))
            ->orderByDesc('id')->limit(100)->get();

        return $legacy->toBase()
            ->merge($nuevo->map(fn ($a) => $this->hidratar($a)))
            ->sortByDesc('id')->values()->take(100)->all();
    }

    /** Registro completo (equivalente a analisisCompleta). */
    public function completa(int $idLegacy): ?array
    {
        $mapeo = MigracionLog::where('id_analisis', $idLegacy)->first();

        if (!$mapeo) {
            $legacy = Analisis::with([
                'servicio', 'diagnosticos', 'diagnosticosCIF', 'enfermedad', 'examenFisico',
                'medicamentos', 'procedimientos', 'nota.descripcionNota', 'terapia', 'cita',
                'profesional.infoUsuario', 'historia.paciente.infoUsuario',
                'historia.paciente.eps', 'historia.paciente.antecedente', 'historia.paciente.convenios',
            ])->find($idLegacy);

            return $legacy ? $legacy->toArray() : null;
        }

        $atencion = Atencion::with(['servicioClinico', 'detalles'])->find($mapeo->id_atencion);
        $hidratado = $this->hidratar($atencion, conHistoriaCompleta: true);

        return $hidratado;
    }

    // ══════════════════════════ HIDRATACIÓN ══════════════════════════

    /** Consulta base sobre la espina nueva con filtros compartidos. */
    private function queryNuevo(array $filtros): \Illuminate\Database\Eloquent\Builder
    {
        $termino = $this->terminoBusqueda($filtros['busqueda'] ?? '');

        return Atencion::query()
            ->conAcceso()
            ->when(!empty($this->valoresFiltro($filtros['servicio'] ?? null)), fn ($q) => $q->whereHas('servicioClinico', function ($s) use ($filtros) {
                $valores = $this->valoresFiltro($filtros['servicio']);
                $s->whereIn('id_servicio_legacy', Servicio::query()->where(function ($w) use ($valores) {
                    foreach ($valores as $v) {
                        $w->orWhere('plantilla', $v);
                    }
                })->select('id'));
            }))
            ->when(!empty($filtros['paciente_id']), fn ($q) => $q->where('id_paciente', $filtros['paciente_id']))
            ->when($termino !== '', fn ($q) => $this->filtroBusquedaTexto($q, $termino))
            ->whereNotNull('id_analisis'); // durante la coexistencia solo exponemos migrados
    }

    /**
     * BUSCADOR DE TEXTO LIBRE (análisis/atenciones): respeta los demás filtros
     * (se compone con AND). Busca en columnas clínicas, nombre del paciente,
     * servicio e id de registro.
     */
    private function filtroBusquedaTexto($q, string $termino): void
    {
        $like = '%' . $termino . '%';

        $q->where(function ($w) use ($like, $termino) {
                $w->where('motivo', 'like', $like)
                    ->orWhere('analisis', 'like', $like)
                    ->orWhere('observacion', 'like', $like)
                    ->orWhere('tratamiento', 'like', $like)
                    ->orWhere('resumen', 'like', $like)
                    ->orWhere('id', is_numeric($termino) ? (int) $termino : 0)
                    ->orWhereHas('paciente.infoUsuario', fn ($s) => $s->where('name', 'like', $like))
                    ->orWhereHas('servicioClinico', fn ($s) => $s->where('nombre', 'like', $like));
            });
    }

    /** Buscador de texto libre para el ramo legacy (analises): mismo AND. */
    private function filtroBusquedaTextoLegacy($q, string $termino): void
    {
        $like = '%' . $termino . '%';

        $q->where(function ($w) use ($like, $termino) {
                $w->where('analises.motivo', 'like', $like)
                    ->orWhere('analises.analisis', 'like', $like)
                    ->orWhere('analises.observacion', 'like', $like)
                    ->orWhere('analises.tratamiento', 'like', $like)
                    ->orWhere('analises.id', is_numeric($termino) ? (int) $termino : 0)
                    ->orWhereHas('historia.paciente.infoUsuario', fn ($s) => $s->where('name', 'like', $like))
                    ->orWhereHas('servicio', fn ($s) => $s->where('name', 'like', $like));
            });
    }

    private function cargaLegacy(): array
    {
        return ['servicio', 'historia', 'diagnosticos', 'enfermedad', 'examenFisico',
            'medicamentos', 'procedimientos', 'nota.descripcionNota', 'terapia', 'profesional.infoUsuario'];
    }

    /**
     * Convierte una Atención (modelo nuevo) al shape legacy de Analisis,
     * reconstruyendo los modelos hijos con Eloquent para que la serialización
     * (nombres de claves, formatos de fecha, casts) sea idéntica.
     *
     * $perfil: 'lista' (traeDatosHistoria/Inicial/Paginado/Filtrado/Paciente)
     *          'completa' (analisisCompleta: + cita, diagnosticosCIF, paciente anidado)
     */
    public function hidratar(Atencion $at, bool $conHistoriaCompleta = false): array
    {
        $perfilCompleto = $conHistoriaCompleta;
        $valores = $at->valores ?? [];
        $servicioLegacy = Servicio::find($at->servicioClinico?->id_servicio_legacy);

        $espejo = new Analisis();
        $espejo->forceFill([
            'id' => $at->id_analisis ?? $at->id,
            'id_historia' => $at->id_historia,
            'id_medico' => $at->id_profesional,
            'id_servicio' => $servicioLegacy?->id,
            'motivo' => $at->motivo,
            'analisis' => $at->analisis,
            'observacion' => $at->observacion,
            'tipoAnalisis' => $valores['tipo_analisis'] ?? null,
            'tratamiento' => $at->tratamiento,
            'pdf_almacenado' => $valores['_pdf']['pdf_almacenado'] ?? null,
            'pdf_almacenado_at' => $valores['_pdf']['pdf_almacenado_at'] ?? null,
            'created_at' => $at->created_at,
            'updated_at' => $at->updated_at,
        ]);

        // Orden de relaciones idéntico al orden del with() legacy para
        // paridad exacta de claves en la serialización JSON:
        // servicio, historia, diagnosticos, enfermedad, examenFisico,
        // medicamentos, procedimientos, nota, terapia, profesional.
        $espejo->setRelation('servicio', $servicioLegacy);
        $espejo->setRelation('historia', $perfilCompleto
            ? Historia_Clinica::with(['paciente.infoUsuario', 'paciente.eps', 'paciente.antecedente', 'paciente.convenios'])->find($at->id_historia)
            : Historia_Clinica::find($at->id_historia));

        // ── detalle reconstruido desde el modelo nuevo ──
        $detalles = $at->detalles->groupBy('grupo');

        // nota + actividades (descripcion_nota)
        $nota = null;
        if (isset($valores['_origen']['nota_id']) || isset($valores['direccion'])) {
            $notaId = $valores['_origen']['nota_id'] ?? null;
            $nota = new Nota();
            $nota->forceFill([
                'id' => $notaId,
                'id_analisis' => $at->id_analisis,
                'direccion' => $valores['direccion'] ?? null,
                'fecha_nota' => $at->fecha_atencion?->toDateString(),
                'hora_nota' => $at->hora_atencion,
                'tipoAnalisis' => $valores['tipo_analisis'] ?? null,
                'created_at' => $at->created_at,
                'updated_at' => $at->updated_at,
            ]);

            $actividades = collect(($detalles['actividades'] ?? collect())->values())->map(function (AtencionDetalle $d, $i) use ($nota, $at) {
                $hija = new Descripcion_nota();
                $hija->forceFill([
                    'id' => $d->extras['id_origen'] ?? null,
                    'id_nota' => $nota->id,
                    'descripcion' => $d->texto_largo ?? $d->texto,
                    'hora' => $d->hora,
                    'tipo' => $d->extras['tipo'] ?? null,
                    'created_at' => $at->created_at,
                    'updated_at' => $at->updated_at,
                ]);
                return $hija;
            });
            $nota->setRelation('descripcionNota', $actividades);
        }

        // terapia
        $terapia = null;
        if (isset($valores['_origen']['terapia_id'])) {
            $terapia = new Terapia();
            $terapia->forceFill([
                'id' => $valores['_origen']['terapia_id'],
                'id_analisis' => $at->id_analisis,
                'id_procedimiento' => $valores['id_procedimiento'] ?? null,
                'objetivos' => $valores['objetivos'] ?? null,
                'fecha' => $at->fecha_atencion?->toDateString(),
                'hora' => $at->hora_atencion,
                'sesion' => $at->sesion,
                'evolucion' => $at->evolucion,
                'created_at' => $at->created_at,
                'updated_at' => $at->updated_at,
            ]);
        }

        // examen físico (signosVitales cast a array en el modelo legacy;
        // peso/altura se devuelven como string "60.00" para paridad con el
        // formato DECIMAL de la tabla legacy)
        $examen = null;
        if (isset($valores['examen_fisico'])) {
            $ef = $valores['examen_fisico'];
            $examen = new Examen_fisico();
            $examen->forceFill([
                'id' => $ef['_origen_id'] ?? null,
                'id_analisis' => $at->id_analisis,
                'peso' => $ef['peso'] !== null ? number_format((float) $ef['peso'], 2, '.', '') : null,
                'altura' => $ef['altura'] !== null ? number_format((float) $ef['altura'], 2, '.', '') : null,
                'otros' => $ef['otros'] ?? null,
                'signosVitales' => $ef['signosVitales'] ?? null,
                'created_at' => $at->created_at,
                'updated_at' => $at->updated_at,
            ]);
        }

        // medicamentos (plan_manejo_medicamentos)
        $medicamentos = collect(($detalles['medicamentos'] ?? collect())->values())->map(function (AtencionDetalle $d) use ($at) {
            $m = new Plan_manejo_medicamento();
            $m->forceFill([
                'id' => $d->extras['id_origen'] ?? null,
                'id_analisis' => $at->id_analisis,
                'medicamento' => $d->texto_largo ?? $d->texto,
                'codigo' => $d->extras['codigo'] ?? null,
                'dosis' => $d->extras['dosis'] ?? null,
                'cantidad' => $d->extras['cantidad'] ?? null,
                'observacion' => $d->extras['observacion'] ?? null,
                'id_paciente' => $d->extras['id_paciente'] ?? null,
                'id_medico' => $d->extras['id_medico'] ?? null,
                'created_at' => $at->created_at,
                'updated_at' => $at->updated_at,
            ]);
            return $m;
        });

        // procedimientos (plan_manejo_procedimientos)
        $procedimientos = collect(($detalles['procedimientos'] ?? collect())->values())->map(function (AtencionDetalle $d) use ($at) {
            $pr = new Plan_manejo_procedimiento();
            $pr->forceFill([
                'id' => $d->extras['id_origen'] ?? null,
                'id_analisis' => $at->id_analisis,
                'procedimiento' => $d->texto_largo ?? $d->texto,
                'codigo' => $d->extras['codigo'] ?? null,
                'observacion' => $d->extras['observacion'] ?? null,
                'dias_asignados' => $d->extras['dias_asignados'] ?? 0,
                'id_medico' => $d->extras['id_medico'] ?? null,
                'id_paciente' => $d->extras['id_paciente'] ?? null,
                'created_at' => $at->created_at,
                'updated_at' => $at->updated_at,
            ]);
            return $pr;
        });

        $diagnosticos = $at->id_analisis
            ? Diagnostico::where('id_analisis', $at->id_analisis)->get()
            : Diagnostico::where('id_atencion', $at->id)->get();

        $enfermedad = $at->id_analisis
            ? Enfermedad::where('id_analisis', $at->id_analisis)->first()
            : null;

        $profesional = Profesional::with('infoUsuario')->find($at->id_profesional);

        // Asignación en el orden EXACTO del with() legacy para paridad de claves:
        // servicio, historia, diagnosticos, enfermedad, examenFisico,
        // medicamentos, procedimientos, nota, terapia, profesional.
        $espejo->setRelation('diagnosticos', $diagnosticos);
        $espejo->setRelation('enfermedad', $enfermedad);
        $espejo->setRelation('examenFisico', $examen);
        $espejo->setRelation('medicamentos', $medicamentos);
        $espejo->setRelation('procedimientos', $procedimientos);
        $espejo->setRelation('nota', $nota);
        $espejo->setRelation('terapia', $terapia);
        $espejo->setRelation('profesional', $profesional);

        // Relaciones adicionales SOLO en el perfil 'completa' (analisisCompleta):
        // el perfil 'lista' no las serializa (paridad exacta con legacy).
        if ($perfilCompleto) {
            $espejo->setRelation('cita', $at->id_cita ? Cita::find($at->id_cita) : null);
            $espejo->setRelation('diagnosticosCIF', $at->id_analisis
                ? \App\Models\Diagnostico_relacionado::where('id_analisis', $at->id_analisis)->get()
                : \App\Models\Diagnostico_relacionado::where('id_atencion', $at->id)->get());
        }

        // Datos propios del MOTOR DE PLANTILLAS (valores JSON + filas de
        // atencion_detalles): las plantillas nuevas (Cuidado del Paciente,
        // Valoración de Heridas) viven aquí. Claves EXTRA (no rompen la
        // paridad legacy que consumen las pantallas existentes).
        $valoresPlantilla = collect($valores)->except(['_origen', '_pdf'])->all();
        if (!empty($valoresPlantilla)) {
            $espejo->valores_plantilla = $valoresPlantilla;
        }
        if ($detalles->isNotEmpty()) {
            $espejo->detalles_plantilla = $detalles->map(fn ($filas) => $filas->values())->all();
        }

        return $espejo->toArray();
    }
}
