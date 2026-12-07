<?php

/**
 * Configuración del motor de historias clínicas (modelo híbrido).
 *
 - CLINICA_LECTURAS_MOTOR=true  → FASE 4 (CORTE): los endpoints legacy de
    lectura (traeDatosHistoria, analisisInicial/Paginado/Filtrado/Paciente,
    analisis/{id}/completa, filtrosAnalisis) se sirven desde `atenciones`
    mediante el adaptador con forma de respuesta idéntica. Rollback instantáneo
    poniendo la variable en false.
 - CLINICA_LECTURAS_MOTOR=false → lecturas por el camino legacy original.
 */
return [
    'lecturas_via_motor' => env('CLINICA_LECTURAS_MOTOR', true),
];
