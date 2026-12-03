<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Actividad;
use App\Models\Cultivo;
use App\Models\Lote;
use App\Models\TipoCultivo;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReporteController extends Controller
{
    /**
     * Muestra métricas agregadas y analíticas de la finca para la app móvil,
     * además de los 3 reportes analíticos filtrables (productividad_lotes, actividades_periodo, proximas_cosechas).
     */
    public function index(Request $request): JsonResponse
    {
        $idTipoCultivo = $request->query('id_tipo_cultivo');
        $fechaInicio = $request->query('fecha_inicio');
        $fechaFin = $request->query('fecha_fin');

        // 1. Estadísticas de Cultivos por Estado
        $cultivosPorEstado = Cultivo::select('estado', DB::raw('count(*) as total'))
            ->when($idTipoCultivo, fn ($q) => $q->whereHas('variedad', fn ($v) => $v->where('id_tipo_cultivo', $idTipoCultivo)))
            ->groupBy('estado')
            ->pluck('total', 'estado')
            ->toArray();

        $estadosCultivo = ['sembrado', 'creciendo', 'cosechado', 'perdido'];
        $distribucionCultivos = [];
        $totalCultivos = 0;
        foreach ($estadosCultivo as $est) {
            $cant = $cultivosPorEstado[$est] ?? 0;
            $distribucionCultivos[$est] = $cant;
            $totalCultivos += $cant;
        }

        // 2. Rendimiento (Kg Cosechados) por Variedad
        $rendimientoVariedad = Cultivo::where('estado', 'cosechado')
            ->when($idTipoCultivo, fn ($q) => $q->whereHas('variedad', fn ($v) => $v->where('id_tipo_cultivo', $idTipoCultivo)))
            ->when($fechaInicio, fn ($q) => $q->whereDate('fecha_cosecha_real', '>=', $fechaInicio))
            ->when($fechaFin, fn ($q) => $q->whereDate('fecha_cosecha_real', '<=', $fechaFin))
            ->join('variedades', 'cultivos.id_variedad', '=', 'variedades.id')
            ->select('variedades.nombre', DB::raw('SUM(cultivos.cantidad_cosechada_kg) as total_kg'))
            ->groupBy('variedades.nombre')
            ->orderByDesc('total_kg')
            ->limit(8)
            ->get();

        $variedadesData = $rendimientoVariedad->map(function ($item) {
            return [
                'variedad' => $item->nombre,
                'total_kg' => (float) ($item->total_kg ?? 0),
            ];
        });

        $totalKgGeneral = (float) Cultivo::where('estado', 'cosechado')
            ->when($idTipoCultivo, fn ($q) => $q->whereHas('variedad', fn ($v) => $v->where('id_tipo_cultivo', $idTipoCultivo)))
            ->when($fechaInicio, fn ($q) => $q->whereDate('fecha_cosecha_real', '>=', $fechaInicio))
            ->when($fechaFin, fn ($q) => $q->whereDate('fecha_cosecha_real', '<=', $fechaFin))
            ->sum('cantidad_cosechada_kg');

        // 3. Actividades por Estado (últimos 30 días o rango indicado)
        $actividadesQuery = Actividad::query();
        if ($idTipoCultivo) {
            $actividadesQuery->whereHas('cultivo.variedad', fn ($v) => $v->where('id_tipo_cultivo', $idTipoCultivo));
        }
        if ($fechaInicio || $fechaFin) {
            if ($fechaInicio) {
                $actividadesQuery->whereDate('fecha_programada', '>=', $fechaInicio);
            }
            if ($fechaFin) {
                $actividadesQuery->whereDate('fecha_programada', '<=', $fechaFin);
            }
        } else {
            $actividadesQuery->where('fecha_programada', '>=', now()->subDays(30));
        }

        $actividades30Dias = $actividadesQuery->get();
        $completadas = $actividades30Dias->where('estado', 'completada')->count();
        $pendientes = $actividades30Dias->where('estado', 'pendiente')->count();
        $canceladas = $actividades30Dias->where('estado', 'cancelada')->count();
        $totalActividades = $actividades30Dias->count();

        $tasaCumplimiento = $totalActividades > 0
            ? round(($completadas / $totalActividades) * 100, 1)
            : 0.0;

        // 4. Ocupación de Suelos / Lotes
        $totalLotes = Lote::where('activo', true)->count();
        $lotesOcupados = Lote::where('activo', true)->where('estado', 'ocupado')->count();
        $hectareasTotales = (float) Lote::where('activo', true)->sum('area_ha');
        $hectareasEnUso = (float) Lote::where('activo', true)->where('estado', 'ocupado')->sum('area_ha');

        $porcentajeUsoHa = $hectareasTotales > 0
            ? round(($hectareasEnUso / $hectareasTotales) * 100, 1)
            : 0.0;

        // 5. Productividad detallada por lote (HU DP-20)
        $productividadLotes = $this->generarProductividadLotes($idTipoCultivo, $fechaInicio, $fechaFin);

        // 6. Próximas cosechas estimadas
        $proximasCosechas = Cultivo::with(['lote:id,identificador,nombre', 'variedad.tipoCultivo'])
            ->whereIn('estado', ['sembrado', 'creciendo'])
            ->when($idTipoCultivo, fn ($q) => $q->whereHas('variedad', fn ($v) => $v->where('id_tipo_cultivo', $idTipoCultivo)))
            ->when($fechaInicio, fn ($q) => $q->whereDate('fecha_cosecha_estimada', '>=', $fechaInicio))
            ->when($fechaFin, fn ($q) => $q->whereDate('fecha_cosecha_estimada', '<=', $fechaFin))
            ->orderBy('fecha_cosecha_estimada')
            ->limit(20)
            ->get()
            ->map(fn ($c) => [
                'id'                     => $c->id,
                'codigo'                 => $c->codigo,
                'lote'                   => $c->lote ? "{$c->lote->identificador} - {$c->lote->nombre}" : 'Sin lote',
                'variedad'               => $c->variedad?->nombre ?? 'Variedad',
                'tipo_cultivo'           => $c->variedad?->tipoCultivo?->nombre ?? 'General',
                'fecha_siembra'          => $c->fecha_siembra?->format('Y-m-d'),
                'fecha_cosecha_estimada' => $c->fecha_cosecha_estimada?->format('Y-m-d'),
                'cantidad_estimada_kg'   => (float) ($c->cantidad_estimada_kg ?? 0),
                'estado'                 => $c->estado,
            ]);

        return response()->json([
            'resumen' => [
                'total_cultivos_historicos' => $totalCultivos,
                'total_kg_cosechados'       => $totalKgGeneral,
                'tasa_cumplimiento_labores' => $tasaCumplimiento,
                'porcentaje_uso_suelo'      => $porcentajeUsoHa,
            ],
            'cultivos_por_estado'      => $distribucionCultivos,
            'rendimiento_por_variedad' => $variedadesData,
            'labores_30_dias'          => [
                'total'             => $totalActividades,
                'completadas'       => $completadas,
                'pendientes'        => $pendientes,
                'canceladas'        => $canceladas,
                'tasa_cumplimiento' => $tasaCumplimiento,
            ],
            'suelo_lotes'              => [
                'total_lotes'       => $totalLotes,
                'lotes_ocupados'    => $lotesOcupados,
                'hectareas_totales' => $hectareasTotales,
                'hectareas_en_uso'  => $hectareasEnUso,
                'porcentaje_uso'    => $porcentajeUsoHa,
            ],
            'productividad_lotes'      => $productividadLotes,
            'proximas_cosechas'        => $proximasCosechas,
        ]);
    }

    /**
     * Exporta el reporte de productividad de lotes en formato Excel (.xlsx) o CSV (.csv)
     * reutilizando el generador corporativo de ReporteController web.
     */
    public function exportar(Request $request): StreamedResponse|JsonResponse
    {
        if (! $request->user()->isAdmin()) {
            return response()->json(['message' => 'Solo los administradores pueden exportar reportes.'], 403);
        }

        $formato = strtolower($request->query('export', 'xlsx'));
        if (! in_array($formato, ['xlsx', 'excel', 'csv'])) {
            $formato = 'xlsx';
        }

        $request->merge([
            'tipo_reporte' => 'productividad_lotes',
            'export'       => $formato,
        ]);

        /** @var \App\Http\Controllers\ReporteController $webController */
        $webController = app(\App\Http\Controllers\ReporteController::class);
        return $webController->index($request);
    }

    private function generarProductividadLotes(?string $idTipoCultivo, ?string $fechaInicio, ?string $fechaFin): array
    {
        $lotes = Lote::where('activo', true)->get();
        $tabla = [];
        $totalKgGeneral = 0.0;
        $totalHaGeneral = 0.0;

        foreach ($lotes as $lote) {
            $cultivosQuery = Cultivo::where('id_lote', $lote->id)->where('estado', 'cosechado');

            if ($idTipoCultivo) {
                $cultivosQuery->whereHas('variedad', fn ($q) => $q->where('id_tipo_cultivo', $idTipoCultivo));
            }
            if ($fechaInicio) {
                $cultivosQuery->whereDate('fecha_cosecha_real', '>=', $fechaInicio);
            }
            if ($fechaFin) {
                $cultivosQuery->whereDate('fecha_cosecha_real', '<=', $fechaFin);
            }

            $totalKgLote = (float) $cultivosQuery->sum('cantidad_cosechada_kg');
            $numCosechas = $cultivosQuery->count();

            if ($idTipoCultivo && $numCosechas === 0 && $totalKgLote == 0.0) {
                continue;
            }

            $areaHa = (float) $lote->area_ha;
            $rendimientoKgHa = $areaHa > 0 ? round($totalKgLote / $areaHa, 2) : 0.0;

            $variedades = (clone $cultivosQuery)
                ->with('variedad')
                ->get()
                ->pluck('variedad.nombre')
                ->filter()
                ->unique()
                ->values()
                ->toArray();

            $tabla[] = [
                'id'                => $lote->id,
                'identificador'     => $lote->identificador,
                'nombre'            => $lote->nombre,
                'area_ha'           => $areaHa,
                'total_kg'          => $totalKgLote,
                'num_cosechas'      => $numCosechas,
                'rendimiento_kg_ha' => $rendimientoKgHa,
                'variedades'        => implode(', ', $variedades) ?: 'Sin cosechas',
            ];

            $totalKgGeneral += $totalKgLote;
            if ($totalKgLote > 0 || $numCosechas > 0) {
                $totalHaGeneral += $areaHa;
            }
        }

        usort($tabla, fn ($a, $b) => $b['rendimiento_kg_ha'] <=> $a['rendimiento_kg_ha']);

        $promedioGlobal = $totalHaGeneral > 0 ? round($totalKgGeneral / $totalHaGeneral, 2) : 0.0;
        foreach ($tabla as &$item) {
            if ($item['rendimiento_kg_ha'] == 0) {
                $item['eficiencia'] = 'Sin producción';
            } elseif ($item['rendimiento_kg_ha'] >= $promedioGlobal * 1.1) {
                $item['eficiencia'] = 'Alta eficiencia';
            } elseif ($item['rendimiento_kg_ha'] >= $promedioGlobal * 0.9) {
                $item['eficiencia'] = 'Eficiencia media';
            } else {
                $item['eficiencia'] = 'Baja eficiencia';
            }
        }
        unset($item);

        $loteLider = ! empty($tabla) && $tabla[0]['rendimiento_kg_ha'] > 0 ? $tabla[0] : null;

        return [
            'metricas' => [
                'total_kg'                        => $totalKgGeneral,
                'total_ha'                        => $totalHaGeneral,
                'rendimiento_promedio'            => $promedioGlobal,
                'total_lotes'                     => count($tabla),
                'lote_mas_productivo_nombre'      => $loteLider ? ($loteLider['identificador'] . ' - ' . $loteLider['nombre']) : 'N/A',
                'lote_mas_productivo_rendimiento' => $loteLider ? $loteLider['rendimiento_kg_ha'] : 0.0,
            ],
            'tabla' => $tabla,
        ];
    }
}
