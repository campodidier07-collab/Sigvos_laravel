<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\LoteResource;
use App\Models\Auditoria;
use App\Models\Lote;
use App\Models\Notificacion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class LoteController extends Controller
{
    /**
     * Listar lotes con filtros, búsqueda y estadísticas por estado.
     */
    public function index(Request $request): JsonResponse
    {
        $usuario = $request->user();

        $query = Lote::with(['tipoPreferido', 'cultivoActivo.variedad.tipoCultivo']);

        if ($usuario->esTrabajador()) {
            $query->whereHas('trabajadores', function ($q) use ($usuario) {
                $q->where('id_usuario', $usuario->id);
            });
        }

        if ($request->filled('estado') && $request->estado !== 'todos') {
            $query->where('estado', $request->estado);
        }

        if ($request->filled('buscar')) {
            $busqueda = $request->buscar;
            $query->where(function ($q) use ($busqueda) {
                $q->where('identificador', 'like', "%{$busqueda}%")
                  ->orWhere('nombre', 'like', "%{$busqueda}%")
                  ->orWhere('ubicacion', 'like', "%{$busqueda}%");
            });
        }

        $statsQuery = clone $query;
        $conteoPorEstado = [
            'total'       => (clone $query)->count(),
            'disponible'  => (clone $statsQuery)->where('estado', 'disponible')->count(),
            'ocupado'     => (clone $statsQuery)->where('estado', 'ocupado')->count(),
            'en_descanso' => (clone $statsQuery)->where('estado', 'en_descanso')->count(),
            'inactivo'    => (clone $statsQuery)->where('estado', 'inactivo')->count(),
        ];

        $perPage = (int) $request->input('per_page', 15);
        $lotes = $query->orderBy('identificador')->paginate($perPage);

        return response()->json([
            'conteo_estados' => $conteoPorEstado,
            'data'           => LoteResource::collection($lotes)->response()->getData(true),
        ]);
    }

    /**
     * Crear un nuevo lote (Solo administradores).
     */
    public function store(Request $request): JsonResponse
    {
        if (! $request->user()->isAdmin()) {
            return response()->json(['message' => 'No tienes permisos para crear lotes.'], 403);
        }

        if ($request->filled('identificador')) {
            $request->merge(['identificador' => strtoupper(trim($request->input('identificador')))]);
        }

        $validated = $request->validate([
            'identificador'     => ['required', 'string', 'size:1', 'unique:lotes,identificador'],
            'nombre'            => ['required', 'string', 'max:100'],
            'ubicacion'         => ['required', 'string', 'max:200'],
            'area_ha'           => ['required', 'numeric', 'min:0.01'],
            'id_tipo_preferido' => ['nullable', 'exists:tipos_cultivo,id'],
            'es_alternativo'    => ['nullable', 'boolean'],
            'fotografia'        => ['nullable', 'image', 'max:10240'],
        ]);

        $validated['es_alternativo'] = (bool) ($validated['es_alternativo'] ?? false);
        $validated['estado'] = 'disponible';
        $validated['activo'] = true;

        if ($request->hasFile('fotografia')) {
            $validated['fotografia'] = $request->file('fotografia')->store('lotes', 'public');
        }

        $lote = Lote::create($validated);
        $lote->load('tipoPreferido');

        return response()->json([
            'message' => 'Lote creado exitosamente.',
            'data'    => new LoteResource($lote),
        ], 201);
    }

    /**
     * Ver detalle completo de un lote, incluyendo historial de auditoría.
     */
    public function show(Request $request, Lote $lote): JsonResponse
    {
        $usuario = $request->user();

        if ($usuario->esTrabajador() && ! $lote->trabajadores()->where('id_usuario', $usuario->id)->exists()) {
            return response()->json(['message' => 'No tienes asignado este lote.'], 403);
        }

        $lote->load([
            'tipoPreferido',
            'cultivoActivo.variedad.tipoCultivo',
            'trabajadores',
            'cultivos' => fn ($q) => $q->orderByDesc('fecha_siembra')->limit(10),
        ]);

        $historialCambios = Auditoria::with('usuario:id,nombre')
            ->where('tabla', 'lotes')
            ->where('id_registro', (string) $lote->id)
            ->orderByDesc('ocurrido_en')
            ->limit(20)
            ->get();

        return response()->json([
            'data'              => new LoteResource($lote),
            'historial_cambios' => $historialCambios,
        ]);
    }

    /**
     * Actualizar información de un lote con auditoría y validaciones de negocio (Solo administradores).
     */
    public function update(Request $request, Lote $lote): JsonResponse
    {
        if (! $request->user()->isAdmin()) {
            return response()->json(['message' => 'No tienes permisos para editar lotes.'], 403);
        }

        // Criterio 2: Restricción de modificación de identificador
        if ($request->filled('identificador') && strtoupper(trim($request->identificador)) !== strtoupper($lote->identificador)) {
            throw ValidationException::withMessages([
                'identificador' => ['El identificador del lote está bloqueado y no puede ser modificado.'],
            ]);
        }

        // Criterio 5: Restricción de modificación de área con cultivo activo
        if ($lote->cultivoActivo()->exists() && $request->filled('area_ha') && abs((float) $request->area_ha - (float) $lote->area_ha) > 0.0001) {
            throw ValidationException::withMessages([
                'area_ha' => ['No se puede modificar el área de un lote que tiene un cultivo activo en desarrollo.'],
            ]);
        }

        $validated = $request->validate([
            'identificador'     => ['nullable', 'string', 'max:10'],
            'nombre'            => ['required', 'string', 'max:100'],
            'ubicacion'         => ['required', 'string', 'max:200'],
            'area_ha'           => ['required', 'numeric', 'min:0.01'],
            'id_tipo_preferido' => ['nullable', 'exists:tipos_cultivo,id'],
            'estado'            => ['nullable', 'string', Rule::in(['disponible', 'ocupado', 'en_descanso', 'inactivo', 'en_mantenimiento'])],
            'es_alternativo'    => ['nullable', 'boolean'],
            'activo'            => ['nullable', 'boolean'],
            'fotografia'        => ['nullable', 'image', 'max:10240'],
        ]);

        $validated['identificador'] = $lote->identificador;

        if ($request->hasFile('fotografia')) {
            if ($lote->fotografia && Storage::disk('public')->exists($lote->fotografia)) {
                Storage::disk('public')->delete($lote->fotografia);
            }
            $validated['fotografia'] = $request->file('fotografia')->store('lotes', 'public');
        }

        $atributosAuditables = ['nombre', 'ubicacion', 'area_ha', 'id_tipo_preferido', 'es_alternativo', 'estado', 'activo'];
        $datosAntes = [];
        foreach ($atributosAuditables as $attr) {
            $datosAntes[$attr] = $lote->$attr;
        }

        $lote->update($validated);
        $cambios = $lote->getChanges();
        unset($cambios['updated_at']);

        if (! empty($cambios)) {
            $cambiosAntes = [];
            $cambiosDespues = [];
            foreach ($cambios as $col => $nuevoValor) {
                $cambiosAntes[$col] = $datosAntes[$col] ?? null;
                $cambiosDespues[$col] = $nuevoValor;
            }

            if ($lote->estado === 'en_mantenimiento' || $lote->estado === 'inactivo' || (isset($cambios['activo']) && ! $lote->activo)) {
                foreach ($lote->trabajadores as $trabajador) {
                    Notificacion::create([
                        'id_usuario' => $trabajador->id,
                        'tipo'       => 'alerta',
                        'prioridad'  => 'alta',
                        'titulo'     => "Lote {$lote->identificador} en mantenimiento/inactivo",
                        'mensaje'    => "El lote {$lote->identificador} ({$lote->nombre}) ha cambiado su estado. Verifica tus actividades asignadas.",
                        'creado_en'  => now(),
                    ]);
                }
            }

            Auditoria::create([
                'tabla'         => 'lotes',
                'id_registro'   => (string) $lote->id,
                'accion'        => 'UPDATE',
                'realizado_por' => $request->user()->id,
                'datos_antes'   => $cambiosAntes,
                'datos_despues' => $cambiosDespues,
                'ip_origen'     => $request->ip(),
                'ocurrido_en'   => now(),
            ]);
        }

        $lote->load(['tipoPreferido', 'cultivoActivo.variedad.tipoCultivo']);

        return response()->json([
            'message' => 'Lote actualizado correctamente.',
            'data'    => new LoteResource($lote),
        ]);
    }

    /**
     * Desactivar o eliminar lote.
     */
    public function destroy(Request $request, Lote $lote): JsonResponse
    {
        if (! $request->user()->isAdmin()) {
            return response()->json(['message' => 'No tienes permisos para eliminar lotes.'], 403);
        }

        if ($lote->cultivoActivo()->exists()) {
            return response()->json([
                'message' => 'No puedes eliminar un lote que tiene un cultivo activo actualmente en curso.',
            ], 422);
        }

        if ($lote->cultivos()->count() > 0) {
            $lote->update(['activo' => false, 'estado' => 'inactivo']);
            return response()->json([
                'message'     => 'El lote se ha desactivado porque tiene historial de cultivos.',
                'desactivado' => true,
            ]);
        }

        $lote->delete();

        return response()->json([
            'message'   => 'Lote eliminado definitivamente.',
            'eliminado' => true,
        ]);
    }
}
