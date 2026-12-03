<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Actividad;
use App\Models\Cultivo;
use App\Models\Lote;
use App\Models\Notificacion;
use App\Models\Usuario;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    /**
     * Devuelve los KPIs, actividades próximas, actividades de hoy, lotes asignados y cosechas estimadas.
     * Incluye soporte de sincronización offline y resolución de conflictos (HU DP-19).
     */
    public function index(Request $request): JsonResponse
    {
        /** @var Usuario $usuario */
        $usuario = $request->user();

        // ── 0. HU DP-19 Criterio 6: Resolución de conflictos de cambios offline ──
        $conflictosResueltos = $this->resolverConflictosOffline($request);

        // ── 1. Estadísticas / KPIs en tiempo real según rol ────────────────
        $estadisticas = $this->calcularEstadisticas($usuario);

        // ── 2. Actividades próximas (próximas pendientes) ──────────────────
        $actividadesProximas = Actividad::with([
                'cultivo.lote',
                'tipoActividad',
                'asignadoA',
            ])
            ->where('estado', 'pendiente')
            ->whereNotNull('fecha_programada')
            ->when($usuario->esTrabajador(), fn ($q) => $q->where('asignado_a', $usuario->id))
            ->orderBy('fecha_programada')
            ->limit(8)
            ->get()
            ->map(function ($act) {
                return [
                    'id'               => $act->id,
                    'nombre'           => $act->nombre ?? $act->tipoActividad?->nombre ?? 'Actividad agrícola',
                    'tipo'             => $act->tipoActividad?->nombre ?? 'General',
                    'fecha_programada' => $act->fecha_programada ? $act->fecha_programada->format('Y-m-d') : null,
                    'es_hoy'           => $act->fecha_programada?->isToday() ?? false,
                    'es_vencida'       => $act->fecha_programada && $act->fecha_programada->isPast() && ! $act->fecha_programada->isToday(),
                    'estado'           => $act->estado,
                    'prioridad'        => $act->prioridad ?? 'media',
                    'cultivo'          => $act->cultivo?->codigo ?? 'Sin cultivo asociado',
                    'lote'             => $act->cultivo?->lote?->nombre ?? 'Sin lote',
                    'lote_id'          => $act->cultivo?->lote?->id,
                    'asignado_a'       => $act->asignadoA?->nombre ?? 'Sin asignar',
                ];
            });

        // ── 2b. Actividades de hoy ─────────────────────────────────────────
        $actividadesHoy = Actividad::with([
                'cultivo.lote',
                'tipoActividad',
                'asignadoA',
            ])
            ->where('estado', 'pendiente')
            ->whereNotNull('fecha_programada')
            ->whereDate('fecha_programada', today())
            ->when($usuario->esTrabajador(), fn ($q) => $q->where('asignado_a', $usuario->id))
            ->orderBy('fecha_programada')
            ->get()
            ->map(function ($act) {
                return [
                    'id'               => $act->id,
                    'nombre'           => $act->tipoActividad?->nombre ?? 'Actividad',
                    'tipo'             => $act->tipoActividad?->nombre ?? 'General',
                    'fecha_programada' => $act->fecha_programada?->format('Y-m-d'),
                    'estado'           => $act->estado,
                    'prioridad'        => $act->prioridad ?? 'media',
                    'cultivo'          => $act->cultivo?->codigo ?? '—',
                    'lote'             => $act->cultivo?->lote?->nombre ?? '—',
                    'lote_id'          => $act->cultivo?->lote?->id,
                    'asignado_a'       => $act->asignadoA?->nombre ?? 'Sin asignar',
                ];
            });

        // ── 3. Cosechas próximas / Cultivos activos ────────────────────────
        $cosechasProximas = Cultivo::with(['lote', 'variedad.tipoCultivo'])
            ->where(function ($q) {
                $q->whereNotNull('activo_en_lote')
                  ->orWhereIn('estado', ['sembrado', 'creciendo', 'en_desarrollo', 'produccion']);
            })
            ->whereNotIn('estado', ['cosechado', 'perdido'])
            ->when($usuario->esTrabajador(), fn ($q) => $q->whereHas('lote.trabajadores', fn ($t) => $t->where('id_usuario', $usuario->id)))
            ->orderBy('fecha_cosecha_estimada')
            ->limit(6)
            ->get()
            ->map(function ($cultivo) {
                $diasRestantes = $cultivo->fecha_cosecha_estimada
                    ? (int) now()->startOfDay()->diffInDays($cultivo->fecha_cosecha_estimada, false)
                    : null;

                return [
                    'id'                     => $cultivo->id,
                    'codigo'                 => $cultivo->codigo,
                    'cultivo'                => $cultivo->codigo . ' (' . ($cultivo->variedad?->nombre ?? 'Variedad') . ')',
                    'lote'                   => $cultivo->lote?->nombre ?? 'Sin lote',
                    'lote_id'                => $cultivo->lote?->id,
                    'variedad'               => $cultivo->variedad?->nombre ?? 'Variedad estándar',
                    'tipo_cultivo'           => $cultivo->variedad?->tipoCultivo?->nombre ?? 'Agrícola',
                    'estado'                 => $cultivo->estado,
                    'fecha_cosecha_estimada' => $cultivo->fecha_cosecha_estimada ? $cultivo->fecha_cosecha_estimada->format('Y-m-d') : null,
                    'dias_restantes'         => $diasRestantes,
                ];
            });

        // ── 4. Lotes asignados (para trabajadores) ─────────────────────────
        $lotesAsignados = $usuario->esTrabajador()
            ? $usuario->lotes()->with('cultivoActivo.variedad')->get()->map(fn ($l) => [
                'id'            => $l->id,
                'identificador' => $l->identificador,
                'nombre'        => $l->nombre,
                'estado'        => $l->estado,
                'area_ha'       => (float) $l->area_ha,
                'cultivo'       => $l->cultivoActivo ? [
                    'id'            => $l->cultivoActivo->id,
                    'codigo'        => $l->cultivoActivo->codigo,
                    'variedad'      => $l->cultivoActivo->variedad?->nombre ?? 'N/A',
                    'fecha_siembra' => $l->cultivoActivo->fecha_siembra?->format('Y-m-d'),
                ] : null,
            ])
            : [];

        // ── 5. Notificaciones recientes no leídas ──────────────────────────
        $notificaciones = Notificacion::where('id_usuario', $usuario->id)
            ->where('leida', false)
            ->orderByDesc('creado_en')
            ->limit(5)
            ->get()
            ->map(function ($notif) {
                return [
                    'id'        => $notif->id,
                    'titulo'    => $notif->titulo,
                    'mensaje'   => $notif->mensaje,
                    'tipo'      => $notif->tipo ?? 'info',
                    'creado_en' => $notif->creado_en ? $notif->creado_en->toIso8601String() : null,
                ];
            });

        // HU DP-19 Criterio 8: Sincronización selectiva de fotografías según tipo de red
        $tipoRed = $request->header('X-Connection-Type', $request->query('tipo_red', 'wifi'));
        $fotosIncluidas = ($tipoRed === 'wifi');

        return response()->json([
            'usuario' => [
                'id'       => $usuario->id,
                'name'     => $usuario->nombre,
                'role'     => $usuario->role,
                'es_admin' => $usuario->isAdmin(),
            ],
            'estadisticas'             => $estadisticas,
            'actividades_proximas'     => $actividadesProximas,
            'actividades_hoy'          => $actividadesHoy,
            'cosechas_proximas'        => $cosechasProximas,
            'lotes_asignados'          => $lotesAsignados,
            'notificaciones_recientes' => $notificaciones,
            'conflictos_resueltos'     => $conflictosResueltos,
            'fotos_sincronizadas'      => $fotosIncluidas,
            'tipo_red'                 => $tipoRed,
            'timestamp'                => now()->toIso8601String(),
        ]);
    }

    /**
     * Endpoint dedicado para sincronización offline (POST /api/dashboard/sync).
     */
    public function sync(Request $request): JsonResponse
    {
        return $this->index($request);
    }

    /**
     * Calcula las métricas ejecutivas en tiempo real desde la base de datos.
     */
    private function calcularEstadisticas(Usuario $usuario): array
    {
        $actividadesQuery = Actividad::query();

        if ($usuario->esTrabajador()) {
            $actividadesQuery->where('asignado_a', $usuario->id);
            $totalLotes = $usuario->lotes()->where(function ($q) {
                $q->where('lotes.activo', true)->orWhereNull('lotes.activo');
            })->count();

            $cultivosActivos = Cultivo::where(function ($q) {
                $q->whereNotNull('activo_en_lote')
                  ->orWhereIn('estado', ['sembrado', 'creciendo', 'en_desarrollo', 'produccion']);
            })
            ->whereNotIn('estado', ['cosechado', 'perdido'])
            ->whereHas('lote.trabajadores', fn ($q) => $q->where('id_usuario', $usuario->id))
            ->count();
        } else {
            $totalLotes = Lote::where(function ($q) {
                $q->where('lotes.activo', true)->orWhereNull('lotes.activo');
            })->count();

            $cultivosActivos = Cultivo::where(function ($q) {
                $q->whereNotNull('activo_en_lote')
                  ->orWhereIn('estado', ['sembrado', 'creciendo', 'en_desarrollo', 'produccion']);
            })
            ->whereNotIn('estado', ['cosechado', 'perdido'])
            ->count();
        }

        $estadisticas = [
            'total_lotes'             => $totalLotes,
            'cultivos_activos'        => $cultivosActivos,
            'actividades_pendientes'  => (clone $actividadesQuery)->where('estado', 'pendiente')->count(),
            'actividades_completadas' => (clone $actividadesQuery)->where('estado', 'completada')->count(),
        ];

        if ($usuario->isAdmin()) {
            $estadisticas['total_usuarios']     = Usuario::where('activo', true)->count();
            $estadisticas['total_trabajadores'] = Usuario::where(function ($q) {
                $q->where('id_rol', 2)
                  ->orWhereHas('rol', fn ($r) => $r->where('nombre', 'like', '%trabajador%')->orWhere('nombre', 'like', '%productor%'));
            })->where('activo', true)->count();
        }

        return $estadisticas;
    }

    /**
     * HU DP-19 Criterio 6: Resolución de conflictos de cambios offline por timestamp más reciente.
     */
    private function resolverConflictosOffline(Request $request): int
    {
        $conflictosResueltos = 0;

        if ($request->has('cambios_locales') && is_array($request->cambios_locales)) {
            foreach ($request->cambios_locales as $cambio) {
                if (isset($cambio['modelo'], $cambio['id'], $cambio['updated_at'])) {
                    if ($cambio['modelo'] === 'actividad') {
                        $act = Actividad::find($cambio['id']);
                        if ($act && isset($cambio['estado'])) {
                            $localTime = Carbon::parse($cambio['updated_at']);
                            if (! $act->updated_at || $localTime->greaterThan($act->updated_at)) {
                                $obs = $cambio['observaciones'] ?? $act->observaciones;
                                if ($act->estado === 'cancelada' && $cambio['estado'] === 'completada') {
                                    $obs = trim(($obs ?? '') . ' [Conflicto resuelto: labor completada offline tras cancelación administrativa]');
                                }
                                $act->update([
                                    'estado'        => $cambio['estado'],
                                    'observaciones' => $obs,
                                ]);
                                $conflictosResueltos++;
                            }
                        }
                    }
                }
            }
        }

        return $conflictosResueltos;
    }
}
