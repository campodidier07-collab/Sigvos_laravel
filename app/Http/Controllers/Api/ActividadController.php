<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ActividadResource;
use App\Models\Actividad;
use App\Models\Cultivo;
use App\Models\Notificacion;
use App\Models\Usuario;
use App\Services\RecordatorioService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ActividadController extends Controller
{
    /**
     * Listar actividades con filtros de estado, cultivo, tipo, búsqueda y paginación.
     */
    public function index(Request $request): JsonResponse
    {
        $usuario = $request->user();

        if ($usuario->isAdmin()) {
            app(RecordatorioService::class)->evaluarAlertasYRecordatorios();
        }

        $query = Actividad::with([
            'cultivo.lote',
            'cultivo.variedad',
            'tipoActividad',
            'asignadoA',
            'ejecutadoPor',
            'creadoPor',
        ]);

        if ($usuario->esTrabajador()) {
            $query->where('asignado_a', $usuario->id);
        }

        if ($request->filled('estado') && $request->estado !== 'todos') {
            $query->where('estado', $request->estado);
        }

        if ($request->filled('id_cultivo')) {
            $query->where('id_cultivo', $request->id_cultivo);
        }

        if ($request->filled('id_tipo_actividad')) {
            $query->where('id_tipo_actividad', $request->id_tipo_actividad);
        }

        if ($request->filled('buscar')) {
            $busqueda = $request->buscar;
            $query->where(function ($q) use ($busqueda) {
                $q->where('descripcion', 'like', "%{$busqueda}%")
                  ->orWhereHas('cultivo', fn ($c) => $c->where('codigo', 'like', "%{$busqueda}%"));
            });
        }

        $statsQuery = clone $query;
        $conteos = [
            'total'       => (clone $query)->count(),
            'pendientes'  => (clone $statsQuery)->where('estado', 'pendiente')->count(),
            'completadas' => (clone $statsQuery)->where('estado', 'completada')->count(),
            'canceladas'  => (clone $statsQuery)->where('estado', 'cancelada')->count(),
        ];

        $perPage = (int) $request->input('per_page', 15);
        $actividades = $query->orderByDesc('fecha_programada')->paginate($perPage);

        return response()->json([
            'conteos' => $conteos,
            'data'    => ActividadResource::collection($actividades)->response()->getData(true),
        ]);
    }

    /**
     * Programar una nueva actividad agrícola (HU DP-10 y HU DP-13).
     */
    public function store(Request $request): JsonResponse
    {
        $usuario = $request->user();

        $validated = $request->validate([
            'id_cultivo'        => ['required', 'exists:cultivos,id'],
            'id_tipo_actividad' => ['required', 'exists:tipos_actividad,id'],
            'asignado_a'        => ['nullable', 'exists:usuarios,id'],
            'fecha_programada'  => ['required', 'date'],
            'descripcion'       => ['required', 'string', 'min:5', 'max:500'],
            'observaciones'     => ['nullable', 'string', 'max:1000'],
            'fotografia'        => ['nullable', 'image', 'max:10240'],
        ]);

        if ($usuario->esTrabajador()) {
            $validated['asignado_a'] = $usuario->id;
        } elseif (empty($validated['asignado_a'])) {
            $validated['asignado_a'] = $usuario->id;
        }

        $validated['creado_por'] = $usuario->id;
        $validated['estado']     = 'pendiente';

        if ($request->hasFile('fotografia')) {
            $validated['fotografia'] = $request->file('fotografia')->store('actividades_evidencia', 'public');
        }

        $actividad = Actividad::create($validated);
        $actividad->load(['cultivo.lote', 'tipoActividad', 'asignadoA', 'creadoPor']);

        if ($usuario->esTrabajador()) {
            $admins = Usuario::where('id_rol', 1)->where('activo', true)->get();
            foreach ($admins as $adm) {
                Notificacion::create([
                    'id_usuario'   => $adm->id,
                    'id_actividad' => $actividad->id,
                    'tipo'         => 'actividad',
                    'prioridad'    => 'normal',
                    'titulo'       => 'Nueva actividad registrada',
                    'mensaje'      => "El trabajador {$usuario->nombre} programó una nueva labor: {$actividad->descripcion}",
                    'creado_en'    => now(),
                ]);
            }
        } elseif ($actividad->asignado_a !== $usuario->id) {
            Notificacion::create([
                'id_usuario'   => $actividad->asignado_a,
                'id_actividad' => $actividad->id,
                'tipo'         => 'actividad',
                'prioridad'    => 'alta',
                'titulo'       => 'Nueva actividad asignada',
                'mensaje'      => "Se te ha programado una nueva labor: {$actividad->descripcion}",
                'creado_en'    => now(),
            ]);
        }

        app(RecordatorioService::class)->evaluarAlertasYRecordatorios();

        return response()->json([
            'message' => 'Actividad programada correctamente.',
            'data'    => new ActividadResource($actividad),
        ], 201);
    }

    /**
     * HU DP-13 & HU DP-14: Registrar directamente una labor agrícola ya ejecutada/realizada.
     */
    public function registrarRealizada(Request $request): JsonResponse
    {
        $usuario = $request->user();

        $datos = $request->validate([
            'id_cultivo'        => ['required', 'exists:cultivos,id'],
            'id_tipo_actividad' => ['required', 'exists:tipos_actividad,id'],
            'fecha_realizacion' => ['nullable', 'date', 'before_or_equal:today'],
            'descripcion'       => ['required', 'string', 'min:10', 'max:500'],
            'observaciones'     => ['nullable', 'string', 'max:1000'],
            'fotografia'        => ['nullable', 'image', 'mimes:jpeg,png,jpg,gif,webp', 'max:10240'],
        ], [
            'fecha_realizacion.before_or_equal' => 'La fecha de la actividad realizada no puede ser una fecha futura.',
            'descripcion.min'                   => 'La descripción de la labor realizada es insuficiente (mínimo 10 caracteres).',
        ]);

        $cultivo = Cultivo::with('lote')->findOrFail($datos['id_cultivo']);

        // HU DP-14 Criterio 5: Bloqueo en cultivos no asignados al trabajador
        if ($usuario->esTrabajador()) {
            $asignado = $cultivo->lote && $cultivo->lote->trabajadores()->where('id_usuario', $usuario->id)->exists();
            if (! $asignado) {
                return response()->json([
                    'message' => 'No tienes permisos para registrar actividades en un cultivo de un lote no asignado.',
                ], 403);
            }
        }

        // HU DP-14 Criterio 3: Restricción sobre cultivos finalizados
        if (in_array($cultivo->estado, ['cosechado', 'perdido']) || ! $cultivo->estaActivo()) {
            return response()->json([
                'message' => 'No se pueden registrar actividades en un cultivo que ya ha sido finalizado o cosechado.',
                'errors'  => [
                    'id_cultivo' => ['El cultivo ya ha finalizado su ciclo productivo.'],
                ],
            ], 422);
        }

        $fechaEjecucion = ! empty($datos['fecha_realizacion'])
            ? $datos['fecha_realizacion']
            : Carbon::today()->toDateString();

        $rutaFoto = null;
        if ($request->hasFile('fotografia')) {
            $rutaFoto = $request->file('fotografia')->store('actividades_evidencia', 'public');
        }

        $actividad = Actividad::create([
            'id_cultivo'        => $datos['id_cultivo'],
            'id_tipo_actividad' => $datos['id_tipo_actividad'],
            'creado_por'        => $usuario->id,
            'asignado_a'        => $usuario->id,
            'ejecutado_por'     => $usuario->id,
            'estado'            => 'completada',
            'fecha_programada'  => $fechaEjecucion,
            'fecha_ejecucion'   => $fechaEjecucion,
            'descripcion'       => $datos['descripcion'],
            'observaciones'     => $datos['observaciones'] ?? null,
            'fotografia'        => $rutaFoto,
        ]);

        $actividad->load(['cultivo.lote', 'cultivo.variedad', 'tipoActividad', 'asignadoA', 'ejecutadoPor', 'creadoPor']);

        return response()->json([
            'message' => 'Actividad realizada registrada correctamente en el historial.',
            'data'    => new ActividadResource($actividad),
        ], 201);
    }

    /**
     * Ver detalle de una actividad.
     */
    public function show(Request $request, Actividad $actividade): JsonResponse
    {
        $actividad = $actividade;
        $usuario = $request->user();

        if ($usuario->esTrabajador() && $actividad->asignado_a !== $usuario->id) {
            return response()->json(['message' => 'No tienes permisos para ver esta actividad.'], 403);
        }

        $actividad->load([
            'cultivo.lote',
            'cultivo.variedad',
            'tipoActividad',
            'asignadoA',
            'ejecutadoPor',
            'creadoPor',
        ]);

        return response()->json([
            'data' => new ActividadResource($actividad),
        ]);
    }

    /**
     * Actualizar datos o estado de la actividad (HU DP-10 y HU DP-12).
     */
    public function update(Request $request, Actividad $actividade): JsonResponse
    {
        $actividad = $actividade;
        $usuario = $request->user();

        if ($usuario->esTrabajador() && $actividad->asignado_a !== $usuario->id) {
            return response()->json(['message' => 'No puedes modificar esta actividad.'], 403);
        }

        if ($actividad->estado === 'completada' && $request->input('estado') !== 'completada') {
            return response()->json([
                'message' => 'Operación denegada: La actividad ya fue completada y no permite modificaciones.',
            ], 422);
        }

        $validated = $request->validate([
            'estado'              => ['required', 'string', Rule::in(['pendiente', 'completada', 'cancelada'])],
            'descripcion'         => ['nullable', 'string', 'max:500'],
            'observaciones'       => ['nullable', 'string', 'max:1000'],
            'fecha_ejecucion'     => ['nullable', 'date', 'before_or_equal:today'],
            'fotografia'          => ['nullable', 'image', 'max:10240'],
            'alcance_recurrencia' => ['nullable', 'in:solo_esta,todas_pendientes'],
        ]);

        if ($usuario->isAdmin()) {
            $adminValidations = $request->validate([
                'id_cultivo'        => ['nullable', 'exists:cultivos,id'],
                'id_tipo_actividad' => ['nullable', 'exists:tipos_actividad,id'],
                'asignado_a'        => ['nullable', 'exists:usuarios,id'],
                'fecha_programada'  => ['nullable', 'date'],
            ]);
            $validated = array_merge($validated, array_filter($adminValidations, fn ($v) => ! is_null($v)));
        }

        if ($usuario->isAdmin() && isset($validated['fecha_programada']) && $actividad->fecha_programada != $validated['fecha_programada']) {
            app(RecordatorioService::class)->cancelarRecordatoriosActividad($actividad->id);
        }

        if ($validated['estado'] === 'completada') {
            $validated['ejecutado_por'] = $actividad->ejecutado_por ?: $usuario->id;
            $validated['fecha_ejecucion'] = $validated['fecha_ejecucion'] ?? now()->format('Y-m-d');
            app(RecordatorioService::class)->cancelarRecordatoriosActividad($actividad->id);
        } elseif (in_array($validated['estado'], ['pendiente', 'cancelada'])) {
            $validated['ejecutado_por'] = null;
            $validated['fecha_ejecucion'] = null;
            if ($validated['estado'] === 'cancelada') {
                app(RecordatorioService::class)->cancelarRecordatoriosActividad($actividad->id);
            }
        }

        if ($request->hasFile('fotografia')) {
            if ($actividad->fotografia && Storage::disk('public')->exists($actividad->fotografia)) {
                Storage::disk('public')->delete($actividad->fotografia);
            }
            $validated['fotografia'] = $request->file('fotografia')->store('actividades_evidencia', 'public');
        }

        $alcanceRecurrencia = $validated['alcance_recurrencia'] ?? 'solo_esta';
        unset($validated['alcance_recurrencia']);

        if ($alcanceRecurrencia === 'todas_pendientes' && ! empty($actividad->grupo_recurrencia)) {
            $camposMasivos = array_filter([
                'descripcion'   => $validated['descripcion'] ?? null,
                'observaciones' => $validated['observaciones'] ?? null,
            ], fn ($v) => ! is_null($v));

            if ($usuario->isAdmin()) {
                foreach (['id_cultivo', 'id_tipo_actividad', 'asignado_a'] as $campo) {
                    if (isset($validated[$campo])) {
                        $camposMasivos[$campo] = $validated[$campo];
                    }
                }
            }

            if (! empty($camposMasivos)) {
                Actividad::where('grupo_recurrencia', $actividad->grupo_recurrencia)
                    ->where('estado', 'pendiente')
                    ->where('id', '!=', $actividad->id)
                    ->update($camposMasivos);
            }
        }

        $actividad->update($validated);

        if ($validated['estado'] === 'pendiente') {
            app(RecordatorioService::class)->evaluarAlertasYRecordatorios();
        }

        $actividad->load(['cultivo.lote', 'tipoActividad', 'asignadoA', 'ejecutadoPor']);

        return response()->json([
            'message' => 'Actividad actualizada exitosamente.',
            'data'    => new ActividadResource($actividad),
        ]);
    }

    /**
     * Endpoint express para marcar una actividad como completada con opción de adjuntar evidencia (HU DP-15).
     */
    public function marcarCompletada(Request $request, Actividad $actividad): JsonResponse
    {
        $usuario = $request->user();

        if ($usuario->esTrabajador() && $actividad->asignado_a !== $usuario->id) {
            return response()->json(['message' => 'No tienes asignada esta actividad.'], 403);
        }

        $request->validate([
            'fecha_ejecucion' => ['nullable', 'date', 'before_or_equal:today'],
            'fotografia'      => ['nullable', 'image', 'mimes:jpeg,png,jpg,gif,webp', 'max:10240'],
            'observaciones'   => ['nullable', 'string', 'max:1000'],
        ]);

        $datosActualizar = [
            'estado'          => 'completada',
            'ejecutado_por'   => $usuario->id,
            'fecha_ejecucion' => $request->input('fecha_ejecucion', now()->format('Y-m-d')),
            'observaciones'   => $request->input('observaciones', $actividad->observaciones),
        ];

        if ($request->hasFile('fotografia')) {
            if ($actividad->fotografia && Storage::disk('public')->exists($actividad->fotografia)) {
                Storage::disk('public')->delete($actividad->fotografia);
            }
            $datosActualizar['fotografia'] = $request->file('fotografia')->store('actividades_evidencia', 'public');
        }

        $actividad->update($datosActualizar);
        app(RecordatorioService::class)->cancelarRecordatoriosActividad($actividad->id);

        $actividad->load(['cultivo.lote', 'tipoActividad', 'asignadoA', 'ejecutadoPor']);

        return response()->json([
            'message' => 'Actividad marcada como completada.',
            'data'    => new ActividadResource($actividad),
        ]);
    }

    /**
     * Cancelar actividad programada y limpiar sus recordatorios (Criterio 7).
     */
    public function cancelar(Request $request, Actividad $actividad): JsonResponse
    {
        $usuario = $request->user();

        if (! $usuario->isAdmin() && $actividad->asignado_a !== $usuario->id) {
            return response()->json(['message' => 'No tienes permisos para cancelar esta actividad.'], 403);
        }

        app(RecordatorioService::class)->cancelarRecordatoriosActividad($actividad->id);
        $actividad->update(['estado' => 'cancelada']);
        $actividad->load(['cultivo.lote', 'tipoActividad', 'asignadoA']);

        return response()->json([
            'message' => 'Actividad cancelada y recordatorio eliminado.',
            'data'    => new ActividadResource($actividad),
        ]);
    }

    /**
     * Eliminar actividad (solo admin).
     */
    public function destroy(Request $request, Actividad $actividade): JsonResponse
    {
        $actividad = $actividade;
        if (! $request->user()->isAdmin()) {
            return response()->json(['message' => 'No tienes permisos para eliminar actividades.'], 403);
        }

        app(RecordatorioService::class)->cancelarRecordatoriosActividad($actividad->id);
        $actividad->delete();

        return response()->json([
            'message' => 'Actividad eliminada correctamente.',
        ]);
    }

    /**
     * Obtener eventos unificados para el calendario (actividades y cosechas estimadas).
     */
    public function calendarioEventos(Request $request): JsonResponse
    {
        $usuario = $request->user();
        $start = $request->query('start', now()->startOfMonth()->format('Y-m-d'));
        $end = $request->query('end', now()->endOfMonth()->addMonths(1)->format('Y-m-d'));

        $eventos = [];

        // 1. Actividades
        $actividadesQuery = Actividad::with(['tipoActividad', 'cultivo.lote'])
            ->whereNotNull('fecha_programada')
            ->whereBetween('fecha_programada', [$start, $end]);

        if ($usuario->esTrabajador()) {
            $actividadesQuery->where('asignado_a', $usuario->id);
        }

        foreach ($actividadesQuery->get() as $act) {
            $color = match ($act->estado) {
                'completada' => '#10b981',
                'cancelada'  => '#ef4444',
                default      => '#3b82f6',
            };

            $eventos[] = [
                'id'       => 'act_' . $act->id,
                'tipo'     => 'actividad',
                'titulo'   => ($act->tipoActividad?->nombre ?? 'Actividad') . ' (' . ($act->cultivo?->codigo ?? '') . ')',
                'fecha'    => $act->fecha_programada?->format('Y-m-d'),
                'estado'   => $act->estado,
                'color'    => $color,
                'cultivo'  => $act->cultivo?->codigo,
                'lote'     => $act->cultivo?->lote?->nombre,
            ];
        }

        // 2. Cosechas estimadas
        $cultivosQuery = Cultivo::with(['lote', 'variedad'])
            ->whereNotNull('activo_en_lote')
            ->whereNotNull('fecha_cosecha_estimada')
            ->whereBetween('fecha_cosecha_estimada', [$start, $end]);

        if ($usuario->esTrabajador()) {
            $cultivosQuery->whereHas('lote.trabajadores', fn ($q) => $q->where('id_usuario', $usuario->id));
        }

        foreach ($cultivosQuery->get() as $c) {
            $eventos[] = [
                'id'       => 'cos_' . $c->id,
                'tipo'     => 'cosecha',
                'titulo'   => '🌾 Cosecha: ' . ($c->variedad?->nombre ?? $c->codigo),
                'fecha'    => $c->fecha_cosecha_estimada?->format('Y-m-d'),
                'estado'   => $c->estado,
                'color'    => '#f59e0b',
                'cultivo'  => $c->codigo,
                'lote'     => $c->lote?->nombre,
            ];
        }

        return response()->json([
            'data' => $eventos,
        ]);
    }
}
