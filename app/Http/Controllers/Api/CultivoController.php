<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CultivoResource;
use App\Models\Cultivo;
use App\Models\Lote;
use App\Models\Notificacion;
use App\Models\Variedad;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CultivoController extends Controller
{
    /**
     * Listar cultivos con relaciones, búsqueda y filtros de estado.
     */
    public function index(Request $request): JsonResponse
    {
        $usuario = $request->user();

        $query = Cultivo::with(['lote', 'variedad.tipoCultivo', 'registradoPor'])
            ->withCount(['actividades', 'fotos']);

        // Si es trabajador, solo ve los cultivos de sus lotes asignados
        if ($usuario->esTrabajador()) {
            $query->whereHas('lote.trabajadores', function ($q) use ($usuario) {
                $q->where('id_usuario', $usuario->id);
            });
        }

        // Filtro por estado
        if ($request->filled('estado') && $request->estado !== 'todos') {
            $query->where('estado', $request->estado);
        }

        // Filtro por lote
        if ($request->filled('id_lote')) {
            $query->where('id_lote', $request->id_lote);
        }

        // Búsqueda por código o nombre de variedad
        if ($request->filled('buscar')) {
            $busqueda = $request->buscar;
            $query->where(function ($q) use ($busqueda) {
                $q->where('codigo', 'like', "%{$busqueda}%")
                  ->orWhereHas('variedad', function ($v) use ($busqueda) {
                      $v->where('nombre', 'like', "%{$busqueda}%");
                  });
            });
        }

        $perPage = (int) $request->input('per_page', 15);
        $cultivos = $query->orderByDesc('fecha_siembra')->paginate($perPage);

        return response()->json([
            'data' => CultivoResource::collection($cultivos)->response()->getData(true),
        ]);
    }

    /**
     * Registrar una nueva siembra de cultivo.
     */
    public function store(Request $request): JsonResponse
    {
        $usuario = $request->user();

        $validated = $request->validate([
            'id_lote'                => ['required', 'exists:lotes,id'],
            'id_variedad'            => ['required', 'exists:variedades,id'],
            'codigo'                 => ['nullable', 'string', 'max:50', 'unique:cultivos,codigo'],
            'fecha_siembra'          => ['required', 'date', 'before_or_equal:today'],
            'fecha_cosecha_estimada' => ['nullable', 'date', 'after_or_equal:fecha_siembra'],
            'observaciones'          => ['nullable', 'string', 'max:1000'],
            'fotografia'             => ['nullable', 'image', 'mimes:jpeg,png,jpg,gif,webp', 'max:10240'],
        ]);

        $lote = Lote::with('trabajadores')->findOrFail($validated['id_lote']);

        // Si es trabajador, verificar asignación
        if ($usuario->esTrabajador() && ! $lote->trabajadores()->where('id_usuario', $usuario->id)->exists()) {
            return response()->json(['message' => 'No tienes asignado este lote para sembrar.'], 403);
        }

        // Criterio 4: Verificar si el lote está disponible
        if ($lote->estado !== 'disponible' || $lote->cultivoActivo()->exists()) {
            return response()->json([
                'message' => 'El lote seleccionado no está disponible. Solo se pueden registrar siembras en lotes disponibles.',
                'errors'  => [
                    'id_lote' => ['El lote seleccionado no está disponible para sembrar.'],
                ],
            ], 422);
        }

        $variedad = Variedad::findOrFail($validated['id_variedad']);

        // Criterios 2 y 3: Cálculo automático de fecha de cosecha estimada si no se proporcionó
        if (empty($validated['fecha_cosecha_estimada'])) {
            $validated['fecha_cosecha_estimada'] = \Carbon\Carbon::parse($validated['fecha_siembra'])
                ->addDays($variedad->dias_cosecha_promedio ?: 90)
                ->toDateString();
        }

        // Generar código único si no se envió
        if (empty($validated['codigo'])) {
            $prefijo = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', Str::ascii($variedad->nombre)), 0, 3));
            $prefijo = str_pad($prefijo, 3, 'X');
            $loteIdent = preg_replace('/[^A-Za-z0-9]/', '', Str::ascii($lote->identificador));
            $validated['codigo'] = sprintf('CULT-%s-%s-%s', $prefijo, substr($loteIdent, 0, 5), date('ymd-Hi'));
        }

        $validated['registrado_por'] = $usuario->id;
        $validated['estado']         = 'sembrado';
        $validated['activo_en_lote'] = $lote->id;

        if ($request->hasFile('fotografia')) {
            $validated['fotografia'] = $request->file('fotografia')->store('cultivos_portadas', 'public');
        }

        $cultivo = DB::transaction(function () use ($validated, $lote) {
            $nuevo = Cultivo::create($validated);
            $lote->update(['estado' => 'ocupado']);
            return $nuevo;
        });

        // Notificar a los trabajadores asignados al lote si quien registra es un administrador
        if ($usuario->isAdmin()) {
            foreach ($lote->trabajadores as $trabajador) {
                Notificacion::create([
                    'id_usuario' => $trabajador->id,
                    'id_cultivo' => $cultivo->id,
                    'tipo'       => 'cultivo',
                    'prioridad'  => 'normal',
                    'titulo'     => 'Nuevo cultivo asignado a tu lote',
                    'mensaje'    => "Se ha registrado el cultivo {$cultivo->codigo} en el lote {$lote->nombre}, al cual estás asignado.",
                    'creado_en'  => now(),
                ]);
            }
        }

        $cultivo->load(['lote', 'variedad.tipoCultivo', 'registradoPor']);

        return response()->json([
            'message' => 'Cultivo registrado exitosamente.',
            'data'    => new CultivoResource($cultivo),
        ], 201);
    }

    /**
     * Ver detalle completo de un cultivo.
     */
    public function show(Request $request, Cultivo $cultivo): JsonResponse
    {
        $usuario = $request->user();

        if ($usuario->esTrabajador() && ! $cultivo->lote?->trabajadores()->where('id_usuario', $usuario->id)->exists()) {
            return response()->json(['message' => 'No tienes permisos para ver este cultivo.'], 403);
        }

        $cultivo->load([
            'lote',
            'variedad.tipoCultivo',
            'registradoPor',
            'actividades.tipoActividad',
            'actividades.asignadoA',
            'fotos.usuario',
        ]);

        return response()->json([
            'data' => new CultivoResource($cultivo),
        ]);
    }

    /**
     * Actualizar información o estado de un cultivo.
     */
    public function update(Request $request, Cultivo $cultivo): JsonResponse
    {
        $usuario = $request->user();

        if ($usuario->esTrabajador() && ! $cultivo->lote?->trabajadores()->where('id_usuario', $usuario->id)->exists()) {
            return response()->json(['message' => 'No tienes permisos para editar este cultivo.'], 403);
        }

        $datos = $request->validate([
            'id_variedad'            => ['sometimes', 'required', 'exists:variedades,id'],
            'codigo'                 => ['sometimes', 'required', 'string', 'max:50', Rule::unique('cultivos', 'codigo')->ignore($cultivo->id)],
            'estado'                 => ['sometimes', 'required', Rule::in(['sembrado', 'creciendo', 'cosechado', 'perdido'])],
            'fecha_siembra'          => ['sometimes', 'required', 'date'],
            'fecha_cosecha_estimada' => ['nullable', 'date'],
            'fecha_cosecha_real'     => ['nullable', 'date'],
            'cantidad_cosechada_kg'  => ['nullable', 'numeric', 'min:0'],
            'observaciones'          => ['nullable', 'string', 'max:1000'],
            'fotografia'             => ['nullable', 'image', 'mimes:jpeg,png,jpg,gif,webp', 'max:10240'],
        ]);

        $nuevoEstado = $datos['estado'] ?? $cultivo->estado;

        if (in_array($nuevoEstado, ['cosechado', 'perdido'])) {
            $datos['activo_en_lote'] = null;
            if ($nuevoEstado === 'cosechado') {
                $fechaReal = $datos['fecha_cosecha_real'] ?? $cultivo->fecha_cosecha_real;
                $cantReal = $datos['cantidad_cosechada_kg'] ?? $cultivo->cantidad_cosechada_kg;
                if (empty($fechaReal) || is_null($cantReal)) {
                    return response()->json([
                        'message' => 'La fecha real y la cantidad son obligatorias al marcar como cosechado.',
                        'errors'  => [
                            'fecha_cosecha_real' => ['La fecha real y la cantidad cosechada son obligatorias.'],
                        ],
                    ], 422);
                }
            }
        } elseif ($cultivo->activo_en_lote === null) {
            if ($cultivo->lote && $cultivo->lote->cultivoActivo()->where('id', '!=', $cultivo->id)->exists()) {
                return response()->json([
                    'message' => 'No puedes reactivar este cultivo porque el lote ya tiene otro cultivo activo.',
                    'errors'  => [
                        'estado' => ['El lote ya tiene otro cultivo activo en curso.'],
                    ],
                ], 422);
            }
            $datos['activo_en_lote'] = $cultivo->id_lote;
        }

        if ($request->hasFile('fotografia')) {
            if ($cultivo->fotografia && Storage::disk('public')->exists($cultivo->fotografia)) {
                Storage::disk('public')->delete($cultivo->fotografia);
            }
            $datos['fotografia'] = $request->file('fotografia')->store('cultivos_portadas', 'public');
        }

        DB::transaction(function () use ($cultivo, $datos) {
            $cultivo->update($datos);

            if (array_key_exists('activo_en_lote', $datos) && $datos['activo_en_lote'] === null) {
                $cultivo->lote?->update(['estado' => 'disponible']);
            } elseif ($cultivo->lote && $cultivo->lote->estado === 'disponible') {
                $cultivo->lote->update(['estado' => 'ocupado']);
            }
        });

        $cultivo->load(['lote', 'variedad.tipoCultivo', 'registradoPor']);

        return response()->json([
            'message' => 'Cultivo actualizado correctamente.',
            'data'    => new CultivoResource($cultivo),
        ]);
    }

    /**
     * Eliminar un cultivo (Solo Administradores, si no tiene actividades).
     */
    public function destroy(Request $request, Cultivo $cultivo): JsonResponse
    {
        if (! $request->user()->isAdmin()) {
            return response()->json(['message' => 'No tienes permisos para eliminar cultivos.'], 403);
        }

        if ($cultivo->actividades()->count() > 0) {
            return response()->json([
                'message' => 'No se puede eliminar porque tiene actividades registradas. Marca como "perdido" si deseas cerrarlo.',
            ], 422);
        }

        $lote = $cultivo->lote;
        $cultivo->delete();

        if ($lote && ! $lote->cultivoActivo()->exists()) {
            $lote->update(['estado' => 'disponible']);
        }

        return response()->json([
            'message' => 'Cultivo eliminado permanentemente.',
        ]);
    }

    /**
     * Finalizar o registrar cosecha de un cultivo.
     */
    public function finalizar(Request $request, Cultivo $cultivo): JsonResponse
    {
        $usuario = $request->user();
        if ($usuario->esTrabajador() && ! $cultivo->lote?->trabajadores()->where('id_usuario', $usuario->id)->exists()) {
            return response()->json(['message' => 'No tienes permisos sobre este cultivo.'], 403);
        }

        $validated = $request->validate([
            'fecha_cosecha_real'    => ['required', 'date'],
            'cantidad_cosechada_kg' => ['required', 'numeric', 'min:0'],
            'estado_siguiente_lote' => ['nullable', 'string', Rule::in(['disponible', 'en_descanso'])],
            'observaciones'         => ['nullable', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($cultivo, $validated) {
            $cultivo->update([
                'fecha_cosecha_real'    => $validated['fecha_cosecha_real'],
                'cantidad_cosechada_kg' => $validated['cantidad_cosechada_kg'],
                'estado'                => 'cosechado',
                'activo_en_lote'        => null,
                'observaciones'         => $validated['observaciones'] ?? $cultivo->observaciones,
            ]);

            $estadoLote = $validated['estado_siguiente_lote'] ?? 'disponible';
            $cultivo->lote?->update(['estado' => $estadoLote]);
        });

        $cultivo->load(['lote', 'variedad.tipoCultivo']);

        return response()->json([
            'message' => 'Cosecha registrada y cultivo finalizado con éxito.',
            'data'    => new CultivoResource($cultivo),
        ]);
    }
}
