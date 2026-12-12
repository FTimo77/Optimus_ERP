<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Inertia\Inertia;
use Inertia\Response;

class NotificacionController extends Controller
{
    public function index(Request $request): Response
    {
        $usuario = $request->user();
        $estado = (string) $request->query('estado', 'todas');
        $categoria = (string) $request->query('categoria', '');

        $query = $usuario->notifications();

        if ($estado === 'no_leidas') {
            $query->whereNull('read_at');
        } elseif ($estado === 'leidas') {
            $query->whereNotNull('read_at');
        }

        if ($categoria !== '') {
            $query->where('data->categoria', $categoria);
        }

        $paginadas = $query
            ->orderByDesc('created_at')
            ->paginate(25)
            ->withQueryString()
            ->through(static fn (DatabaseNotification $n): array => [
                'id' => $n->id,
                'data' => is_array($n->data) ? $n->data : [],
                'read_at' => $n->read_at?->toIso8601String(),
                'leida' => $n->read_at !== null,
                'created_at_relativo' => $n->created_at?->locale('es')->diffForHumans() ?? '',
                'created_at_fecha' => $n->created_at?->format('d/m/Y H:i') ?? '',
            ]);

        $categoriasCatalogo = [];
        foreach ((array) config('notificaciones_erp.categorias', []) as $clave => $meta) {
            $categoriasCatalogo[] = [
                'clave' => $clave,
                'etiqueta' => (string) ($meta['etiqueta'] ?? $clave),
                'icono' => (string) ($meta['icono'] ?? '🔔'),
            ];
        }

        return Inertia::render('Notificaciones/Index', [
            'notificaciones' => $paginadas,
            'filtros' => [
                'estado' => $estado,
                'categoria' => $categoria,
            ],
            'categorias' => $categoriasCatalogo,
            'noLeidasCount' => $usuario->unreadNotifications()->count(),
            'recibirCorreo' => (bool) ($usuario->recibir_notificaciones_correo ?? true),
            'correoHabilitadoGlobal' => in_array('mail', (array) config('notificaciones_erp.canales_activos', []), true),
            'success' => session('success'),
        ]);
    }

    public function marcarLeida(Request $request, string $id): RedirectResponse
    {
        $notificacion = $request->user()
            ->notifications()
            ->whereKey($id)
            ->first();

        if ($notificacion === null) {
            return back();
        }

        if ($notificacion->read_at === null) {
            $notificacion->markAsRead();
        }

        if ($request->boolean('redirigir')) {
            $url = (string) ($notificacion->data['url_accion'] ?? '');
            if ($url !== '' && str_starts_with($url, '/')) {
                return redirect()->to($url);
            }
        }

        return back();
    }

    public function marcarTodasLeidas(Request $request): RedirectResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return back()->with('success', 'Todas las notificaciones fueron marcadas como leídas.');
    }

    public function actualizarPreferenciaCorreo(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'recibir_notificaciones_correo' => ['required', 'boolean'],
        ]);

        $request->user()->update([
            'recibir_notificaciones_correo' => (bool) $validated['recibir_notificaciones_correo'],
        ]);

        return back()->with('success', 'Preferencia de notificaciones por correo actualizada.');
    }
}
