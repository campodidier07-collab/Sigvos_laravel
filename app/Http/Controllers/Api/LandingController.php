<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class LandingController extends Controller
{
    /**
     * Obtiene el contenido dinámico de la página de inicio (anuncio y hero).
     */
    public function index(): JsonResponse
    {
        $announcement = Cache::get('sigvos_landing_announcement', [
            'active'  => true,
            'level'   => 'info',
            'message' => 'Temporada de siembra 2026 activa. Monitorea tus lotes y labores desde la plataforma.',
        ]);

        $hero = Cache::get('sigvos_landing_hero', [
            'slides' => [
                [
                    'title'     => 'Gestión Inteligente de',
                    'highlight' => 'Cultivos',
                    'subtitle'  => 'Potencia tu agronegocio con SIGVOS. Control integral, trazabilidad total y decisiones basadas en datos para maximizar tu productividad.',
                ],
            ],
            'primary_cta'   => 'Comenzar Ahora',
            'secondary_cta' => 'Conoce Más',
        ]);

        return response()->json([
            'data' => [
                'announcement' => $announcement,
                'hero'         => $hero,
            ],
        ]);
    }

    /**
     * Actualiza el banner de anuncio superior (Solo Administradores).
     */
    public function updateAnnouncement(Request $request): JsonResponse
    {
        if (! $request->user()?->isAdmin()) {
            return response()->json([
                'message' => 'No tienes permisos para modificar el contenido de inicio.',
            ], 403);
        }

        $validated = $request->validate([
            'message' => ['required', 'string', 'max:500'],
            'level'   => ['required', 'in:info,warning,success'],
            'active'  => ['required', 'boolean'],
        ]);

        $data = [
            'message' => $validated['message'],
            'level'   => $validated['level'],
            'active'  => $request->boolean('active'),
        ];

        Cache::forever('sigvos_landing_announcement', $data);

        return response()->json([
            'status'  => 'success',
            'message' => 'Anuncio actualizado correctamente.',
            'data'    => $data,
        ]);
    }

    /**
     * Actualiza el contenido principal del Hero (Solo Administradores).
     */
    public function updateHero(Request $request): JsonResponse
    {
        if (! $request->user()?->isAdmin()) {
            return response()->json([
                'message' => 'No tienes permisos para modificar el contenido de inicio.',
            ], 403);
        }

        $validated = $request->validate([
            'title'     => ['required', 'string', 'max:150'],
            'highlight' => ['nullable', 'string', 'max:100'],
            'subtitle'  => ['required', 'string', 'max:600'],
        ]);

        $hero = Cache::get('sigvos_landing_hero', [
            'slides'        => [[]],
            'primary_cta'   => 'Comenzar Ahora',
            'secondary_cta' => 'Conoce Más',
        ]);

        $hero['slides'][0] = [
            'title'     => $validated['title'],
            'highlight' => $validated['highlight'] ?? '',
            'subtitle'  => $validated['subtitle'],
        ];

        Cache::forever('sigvos_landing_hero', $hero);

        return response()->json([
            'status'  => 'success',
            'message' => 'Sección principal actualizada correctamente.',
            'data'    => $hero,
        ]);
    }
}

