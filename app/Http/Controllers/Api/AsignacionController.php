<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AsignacionLote;
use App\Models\Lote;
use App\Models\Notificacion;
use App\Models\Usuario;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AsignacionController extends Controller
{
    /**
     * Listado general de asignaciones de lotes a trabajadores e historial.
     */
    public function index(Request $request): JsonResponse
    {
        if (! $request->user()->isAdmin()) {
            return response()->json(['message' => 'Solo los administradores pueden gestionar asignaciones.'], 403);
        }

        $trabajadores = Usuario::with([
            'lotes' => fn ($q) => $q->orderBy('identificador'),
            'actividadesAsignadas' => function ($query) {
                $query->whereIn('estado', ['pendiente', 'en_progreso'])
                      ->with(['cultivo.lote', 'tipoActividad'])
                      ->orderBy('fecha_programada', 'asc');
            },
            'actividadesCompletadas' => function ($query) {
                $query->with(['cultivo.lote', 'tipoActividad'])
                      ->orderBy('fecha_programada', 'desc')
                      ->limit(10);
            },
        ])
        ->where('id_rol', 2)
        ->where('activo', true)
        ->orderBy('nombre')
        ->get()
        ->map(function (Usuario $t) {
            return [
                'id'                      => $t->id,
                'nombre'                  => $t->nombre,
                'email'                   => $t->email,
                'telefono'                => $t->telefono,
                'foto_perfil'             => $t->foto_perfil_url,
                'lotes_asignados'         => $t->lotes->map(fn ($l) => [
                    'id'            => $l->id,
                    'identificador' => $l->identificador,
                    'nombre'        => $l->nombre,
                    'ubicacion'     => $l->ubicacion,
                    'area_ha'       => (float) $l->area_ha,
                    'estado'        => $l->estado,
                    'creado_en'     => $l->pivot?->creado_en,
                ]),
                'actividades_pendientes'  => $t->actividadesAsignadas->map(fn ($a) => [
                    'id'               => $a->id,
                    'descripcion'      => $a->descripcion,
                    'tipo'             => $a->tipoActividad?->nombre ?? 'Actividad',
                    'cultivo_codigo'   => $a->cultivo?->codigo,
                    'lote_nombre'      => $a->cultivo?->lote?->nombre,
                    'fecha_programada' => $a->fecha_programada?->format('Y-m-d'),
                    'estado'           => $a->estado,
                ]),
                'actividades_completadas_count' => $t->actividadesCompletadas->count(),
            ];
        });

        $lotes = Lote::where('activo', true)
            ->orderBy('identificador')
            ->get(['id', 'identificador', 'nombre', 'ubicacion', 'area_ha', 'estado']);

        $historial = AsignacionLote::with(['usuario:id,nombre,email', 'lote:id,identificador,nombre', 'asignadoPor:id,nombre'])
            ->orderByDesc('creado_en')
            ->limit(30)
            ->get()
            ->map(fn (AsignacionLote $asig) => [
                'id'           => $asig->id,
                'activo'       => (bool) $asig->activo,
                'creado_en'    => $asig->creado_en?->toIso8601String(),
                'trabajador'   => $asig->usuario ? [
                    'id'     => $asig->usuario->id,
                    'nombre' => $asig->usuario->nombre,
                    'email'  => $asig->usuario->email,
                ] : null,
                'lote'         => $asig->lote ? [
                    'id'            => $asig->lote->id,
                    'identificador' => $asig->lote->identificador,
                    'nombre'        => $asig->lote->nombre,
                ] : null,
                'asignado_por' => $asig->asignadoPor?->nombre ?? 'Sistema',
            ]);

        return response()->json([
            'trabajadores' => $trabajadores,
            'lotes'        => $lotes,
            'historial'    => $historial,
        ]);
    }

    /**
     * Criterio 1, 2, 3: Asignar un lote a un trabajador activo.
     */
    public function asignarLote(Request $request): JsonResponse
    {
        if (! $request->user()->isAdmin()) {
            return response()->json(['message' => 'Solo los administradores pueden asignar lotes.'], 403);
        }

        $request->validate([
            'id_usuario' => ['required', 'exists:usuarios,id'],
            'id_lote'    => ['required', 'exists:lotes,id'],
        ]);

        $usuario = Usuario::findOrFail($request->id_usuario);
        $lote = Lote::findOrFail($request->id_lote);

        if (! $usuario->esTrabajador()) {
            throw ValidationException::withMessages([
                'id_usuario' => ['Solo se pueden asignar lotes a usuarios con el rol de Trabajador.'],
            ]);
        }

        if (! $usuario->activo) {
            throw ValidationException::withMessages([
                'id_usuario' => ['El trabajador seleccionado no se encuentra activo.'],
            ]);
        }

        if (! $lote->activo) {
            throw ValidationException::withMessages([
                'id_lote' => ['El lote seleccionado no está habilitado para operar.'],
            ]);
        }

        $existeActiva = AsignacionLote::where('id_lote', $lote->id)
            ->where('id_usuario', $usuario->id)
            ->where('activo', true)
            ->exists();

        if ($existeActiva) {
            throw ValidationException::withMessages([
                'id_usuario' => ['El trabajador ya tiene una asignación activa sobre este lote.'],
            ]);
        }

        $claveActiva = "lote_{$lote->id}_user_{$usuario->id}";

        $asignacion = AsignacionLote::create([
            'id_usuario'   => $usuario->id,
            'id_lote'      => $lote->id,
            'asignado_por' => $request->user()->id,
            'activo'       => true,
            'clave_activa' => $claveActiva,
            'creado_en'    => now(),
        ]);

        Notificacion::create([
            'id_usuario' => $usuario->id,
            'tipo'       => 'sistema',
            'prioridad'  => 'normal',
            'titulo'     => "Nuevo lote asignado: Lote {$lote->identificador}",
            'mensaje'    => "Se te ha asignado el Lote {$lote->identificador} ({$lote->nombre}).",
            'creado_en'  => now(),
        ]);

        return response()->json([
            'message'    => "Lote {$lote->identificador} asignado correctamente al trabajador {$usuario->nombre}.",
            'asignacion' => $asignacion,
        ], 201);
    }

    /**
     * Criterio 5: Desactivar asignación sin perder historial.
     */
    public function desactivarLote(Request $request): JsonResponse
    {
        if (! $request->user()->isAdmin()) {
            return response()->json(['message' => 'Solo los administradores pueden desactivar asignaciones.'], 403);
        }

        $request->validate([
            'id_usuario' => ['required', 'exists:usuarios,id'],
            'id_lote'    => ['required', 'exists:lotes,id'],
        ]);

        $asignacion = AsignacionLote::where('id_lote', $request->id_lote)
            ->where('id_usuario', $request->id_usuario)
            ->where('activo', true)
            ->first();

        if (! $asignacion) {
            throw ValidationException::withMessages([
                'id_lote' => ['No se encontró una asignación activa para el lote y trabajador seleccionados.'],
            ]);
        }

        $asignacion->update([
            'activo'       => false,
            'clave_activa' => null,
        ]);

        return response()->json([
            'message'    => 'Asignación desactivada exitosamente. Se conservó el registro histórico.',
            'asignacion' => $asignacion,
        ]);
    }

    /**
     * Criterio 6: Reasignación controlada de lote.
     */
    public function reasignarLote(Request $request): JsonResponse
    {
        if (! $request->user()->isAdmin()) {
            return response()->json(['message' => 'Solo los administradores pueden reasignar lotes.'], 403);
        }

        $request->validate([
            'id_lote'             => ['required', 'exists:lotes,id'],
            'id_usuario_anterior' => ['required', 'exists:usuarios,id'],
            'id_usuario_nuevo'    => ['required', 'exists:usuarios,id', 'different:id_usuario_anterior'],
        ]);

        $lote = Lote::findOrFail($request->id_lote);
        $usuarioNuevo = Usuario::findOrFail($request->id_usuario_nuevo);

        if (! $usuarioNuevo->esTrabajador()) {
            throw ValidationException::withMessages([
                'id_usuario_nuevo' => ['Solo se pueden reasignar lotes a usuarios con el rol de Trabajador.'],
            ]);
        }

        if (! $usuarioNuevo->activo) {
            throw ValidationException::withMessages([
                'id_usuario_nuevo' => ['El nuevo trabajador seleccionado no se encuentra activo.'],
            ]);
        }

        $existeEnNuevo = AsignacionLote::where('id_lote', $lote->id)
            ->where('id_usuario', $usuarioNuevo->id)
            ->where('activo', true)
            ->exists();

        if ($existeEnNuevo) {
            throw ValidationException::withMessages([
                'id_usuario_nuevo' => ['El nuevo trabajador ya tiene una asignación activa sobre este lote.'],
            ]);
        }

        $nuevaAsignacion = DB::transaction(function () use ($lote, $request, $usuarioNuevo) {
            $asignacionAnterior = AsignacionLote::where('id_lote', $lote->id)
                ->where('id_usuario', $request->id_usuario_anterior)
                ->where('activo', true)
                ->first();

            if ($asignacionAnterior) {
                $asignacionAnterior->update([
                    'activo'       => false,
                    'clave_activa' => null,
                ]);
            }

            return AsignacionLote::create([
                'id_usuario'   => $usuarioNuevo->id,
                'id_lote'      => $lote->id,
                'asignado_por' => $request->user()->id,
                'activo'       => true,
                'clave_activa' => "lote_{$lote->id}_user_{$usuarioNuevo->id}",
                'creado_en'    => now(),
            ]);
        });

        Notificacion::create([
            'id_usuario' => $usuarioNuevo->id,
            'tipo'       => 'sistema',
            'prioridad'  => 'normal',
            'titulo'     => "Lote reasignado: Lote {$lote->identificador}",
            'mensaje'    => "Se te ha asignado el Lote {$lote->identificador} ({$lote->nombre}).",
            'creado_en'  => now(),
        ]);

        return response()->json([
            'message'    => "Lote {$lote->identificador} reasignado exitosamente al trabajador {$usuarioNuevo->nombre}.",
            'asignacion' => $nuevaAsignacion,
        ]);
    }
}

