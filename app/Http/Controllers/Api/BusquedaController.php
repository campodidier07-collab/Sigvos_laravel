<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ActividadResource;
use App\Http\Resources\CultivoResource;
use App\Http\Resources\LoteResource;
use App\Models\Actividad;
use App\Models\Cultivo;
use App\Models\Lote;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BusquedaController extends Controller
{
    /**
     * Búsqueda Global y Filtros Avanzados para clientes API (HU DP-9).
     */
    public function index(Request $request): JsonResponse
    {
        $usuario = $request->user();
        $q = trim((string) $request->input('q', ''));
        $idLote = $request->input('id_lote');
        $estadoCultivo = $request->input('estado');
        $fechaDesde = $request->input('fecha_desde');
        $fechaHasta = $request->input('fecha_hasta');
        $tipoEntidad = $request->input('tipo', 'todos'); // todos, cultivos, actividades, lotes

        $cultivos = collect();
        $actividades = collect();
        $lotesResultado = collect();

        // ── 1. Cultivos ──────────────────────────────────────────────────
        if (in_array($tipoEntidad, ['todos', 'cultivos'])) {
            $queryCultivos = Cultivo::with(['lote', 'variedad.tipoCultivo', 'registradoPor']);

            if ($usuario->esTrabajador()) {
                $queryCultivos->whereHas('lote.trabajadores', fn ($w) => $w->where('id_usuario', $usuario->id));
            }

            if (! empty($q)) {
                $queryCultivos->where(function ($sub) use ($q) {
                    $sub->where('codigo', 'like', "%{$q}%")
                        ->orWhereHas('variedad', function ($v) use ($q) {
                            $v->where('nombre', 'like', "%{$q}%")
                              ->orWhereHas('tipoCultivo', fn ($tc) => $tc->where('nombre', 'like', "%{$q}%"));
                        })
                        ->orWhereHas('lote', function ($l) use ($q) {
                            $l->where('nombre', 'like', "%{$q}%")
                              ->orWhere('identificador', 'like', "%{$q}%");
                        });
                });
            }

            if (! empty($idLote)) {
                $queryCultivos->where('id_lote', $idLote);
            }

            if (! empty($estadoCultivo) && $estadoCultivo !== 'todos') {
                $queryCultivos->where('estado', $estadoCultivo);
            }

            if (! empty($fechaDesde)) {
                $queryCultivos->where('fecha_siembra', '>=', $fechaDesde);
            }
            if (! empty($fechaHasta)) {
                $queryCultivos->where('fecha_siembra', '<=', $fechaHasta);
            }

            $cultivos = $queryCultivos->orderByDesc('fecha_siembra')->limit(50)->get();
        }

        // ── 2. Actividades ───────────────────────────────────────────────
        if (in_array($tipoEntidad, ['todos', 'actividades'])) {
            $queryActividades = Actividad::with(['cultivo.lote', 'cultivo.variedad', 'tipoActividad', 'asignadoA', 'ejecutadoPor']);

            if ($usuario->esTrabajador()) {
                $queryActividades->where('asignado_a', $usuario->id);
            }

            if (! empty($q)) {
                $queryActividades->where(function ($sub) use ($q) {
                    $sub->where('descripcion', 'like', "%{$q}%")
                        ->orWhereHas('tipoActividad', fn ($ta) => $ta->where('nombre', 'like', "%{$q}%"))
                        ->orWhereHas('cultivo', function ($c) use ($q) {
                            $c->where('codigo', 'like', "%{$q}%")
                              ->orWhereHas('variedad', fn ($v) => $v->where('nombre', 'like', "%{$q}%"));
                        });
                });
            }

            if (! empty($idLote)) {
                $queryActividades->whereHas('cultivo', fn ($c) => $c->where('id_lote', $idLote));
            }

            if (! empty($fechaDesde)) {
                $queryActividades->where('fecha_programada', '>=', $fechaDesde);
            }
            if (! empty($fechaHasta)) {
                $queryActividades->where('fecha_programada', '<=', $fechaHasta);
            }

            $actividades = $queryActividades->orderByDesc('fecha_programada')->limit(50)->get();
        }

        // ── 3. Lotes ─────────────────────────────────────────────────────
        if (in_array($tipoEntidad, ['todos', 'lotes'])) {
            $queryLotes = Lote::with(['tipoPreferido', 'cultivoActivo.variedad.tipoCultivo']);

            if ($usuario->esTrabajador()) {
                $queryLotes->whereHas('trabajadores', fn ($w) => $w->where('id_usuario', $usuario->id));
            }

            if (! empty($q)) {
                $queryLotes->where(function ($sub) use ($q) {
                    $sub->where('nombre', 'like', "%{$q}%")
                        ->orWhere('identificador', 'like', "%{$q}%")
                        ->orWhere('ubicacion', 'like', "%{$q}%");
                });
            }

            if (! empty($idLote)) {
                $queryLotes->where('id', $idLote);
            }

            $lotesResultado = $queryLotes->orderBy('identificador')->limit(50)->get();
        }

        return response()->json([
            'total_resultados' => $cultivos->count() + $actividades->count() + $lotesResultado->count(),
            'filtros' => [
                'q'           => $q,
                'id_lote'     => $idLote,
                'estado'      => $estadoCultivo,
                'fecha_desde' => $fechaDesde,
                'fecha_hasta' => $fechaHasta,
                'tipo'        => $tipoEntidad,
            ],
            'cultivos'    => CultivoResource::collection($cultivos),
            'actividades' => ActividadResource::collection($actividades),
            'lotes'       => LoteResource::collection($lotesResultado),
        ]);
    }

    /**
     * Búsqueda rápida en vivo (Omnibox).
     */
    public function rapida(Request $request): JsonResponse
    {
        $usuario = $request->user();
        $q = trim((string) $request->input('q', ''));
        $idLote = $request->input('id_lote');
        $estado = $request->input('estado');
        $fechaDesde = $request->input('fecha_desde');
        $fechaHasta = $request->input('fecha_hasta');

        if (empty($q) && empty($idLote) && empty($estado) && empty($fechaDesde) && empty($fechaHasta)) {
            return response()->json([
                'cultivos'    => [],
                'actividades' => [],
                'lotes'       => [],
                'total'       => 0,
            ]);
        }

        // 1. Cultivos
        $cultivosQuery = Cultivo::with(['lote', 'variedad.tipoCultivo']);
        if ($usuario->esTrabajador()) {
            $cultivosQuery->whereHas('lote.trabajadores', fn ($w) => $w->where('id_usuario', $usuario->id));
        }

        if (! empty($q)) {
            $cultivosQuery->where(function ($sub) use ($q) {
                $sub->where('codigo', 'like', "%{$q}%")
                    ->orWhereHas('variedad', function ($v) use ($q) {
                        $v->where('nombre', 'like', "%{$q}%")
                          ->orWhereHas('tipoCultivo', fn ($tc) => $tc->where('nombre', 'like', "%{$q}%"));
                    });
            });
        }
        if (! empty($idLote)) {
            $cultivosQuery->where('id_lote', $idLote);
        }
        if (! empty($estado)) {
            $cultivosQuery->where('estado', $estado);
        }
        if (! empty($fechaDesde)) {
            $cultivosQuery->where('fecha_siembra', '>=', $fechaDesde);
        }
        if (! empty($fechaHasta)) {
            $cultivosQuery->where('fecha_siembra', '<=', $fechaHasta);
        }

        $cultivos = $cultivosQuery->limit(8)->get()->map(fn ($c) => [
            'id'            => $c->id,
            'codigo'        => $c->codigo,
            'variedad'      => $c->variedad?->nombre ?? 'N/A',
            'tipo_cultivo'  => $c->variedad?->tipoCultivo?->nombre ?? 'N/A',
            'lote'          => $c->lote ? "{$c->lote->identificador} - {$c->lote->nombre}" : 'Sin lote',
            'estado'        => $c->estado,
            'fecha_siembra' => $c->fecha_siembra?->format('Y-m-d'),
            'fecha_cosecha' => $c->fecha_cosecha_estimada?->format('Y-m-d'),
        ]);

        // 2. Actividades
        $actividadesQuery = Actividad::with(['cultivo.lote', 'tipoActividad', 'asignadoA']);
        if ($usuario->esTrabajador()) {
            $actividadesQuery->where('asignado_a', $usuario->id);
        }

        if (! empty($q)) {
            $actividadesQuery->where(function ($sub) use ($q) {
                $sub->where('descripcion', 'like', "%{$q}%")
                    ->orWhereHas('tipoActividad', fn ($ta) => $ta->where('nombre', 'like', "%{$q}%"))
                    ->orWhereHas('cultivo', fn ($c) => $c->where('codigo', 'like', "%{$q}%"));
            });
        }
        if (! empty($idLote)) {
            $actividadesQuery->whereHas('cultivo', fn ($c) => $c->where('id_lote', $idLote));
        }
        if (! empty($fechaDesde)) {
            $actividadesQuery->where('fecha_programada', '>=', $fechaDesde);
        }
        if (! empty($fechaHasta)) {
            $actividadesQuery->where('fecha_programada', '<=', $fechaHasta);
        }

        $actividades = $actividadesQuery->limit(8)->get()->map(fn ($a) => [
            'id'               => $a->id,
            'nombre'           => $a->tipoActividad?->nombre ?? 'Actividad',
            'descripcion'      => $a->descripcion,
            'cultivo'          => $a->cultivo?->codigo ?? '—',
            'lote'             => $a->cultivo?->lote ? "Lote {$a->cultivo->lote->identificador}" : '—',
            'fecha_programada' => $a->fecha_programada?->format('Y-m-d'),
            'estado'           => $a->estado,
            'asignado_a'       => $a->asignadoA?->nombre ?? 'Sin asignar',
        ]);

        // 3. Lotes
        $lotesQuery = Lote::with(['tipoPreferido', 'cultivoActivo.variedad']);
        if ($usuario->esTrabajador()) {
            $lotesQuery->whereHas('trabajadores', fn ($w) => $w->where('id_usuario', $usuario->id));
        }

        if (! empty($q)) {
            $lotesQuery->where(function ($sub) use ($q) {
                $sub->where('nombre', 'like', "%{$q}%")
                    ->orWhere('identificador', 'like', "%{$q}%")
                    ->orWhere('ubicacion', 'like', "%{$q}%");
            });
        }
        if (! empty($idLote)) {
            $lotesQuery->where('id', $idLote);
        }

        $lotes = $lotesQuery->limit(5)->get()->map(fn ($l) => [
            'id'             => $l->id,
            'identificador'  => $l->identificador,
            'nombre'         => $l->nombre,
            'ubicacion'      => $l->ubicacion,
            'area_ha'        => (float) $l->area_ha,
            'estado'         => $l->estado,
            'cultivo_activo' => $l->cultivoActivo?->codigo,
        ]);

        return response()->json([
            'cultivos'    => $cultivos,
            'actividades' => $actividades,
            'lotes'       => $lotes,
            'total'       => $cultivos->count() + $actividades->count() + $lotes->count(),
        ]);
    }
}

