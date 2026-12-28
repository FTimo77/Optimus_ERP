<?php

namespace App\Http\Middleware;

use App\Models\AlistamientoVehiculo;
use App\Models\BodegaSolicitudRecepcion;
use App\Models\SolicitudCompraAlistamiento;
use App\Models\ValidacionDocumento;
use App\Models\Vehiculo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $roles = $user?->getRoleNames()->values()->all() ?? [];
        $puedeVerConductor = $user !== null
            && $user->hasAnyRole(['Conductor', 'Administrador']);
        $conductorPendientesCount = 0;
        if ($puedeVerConductor) {
            $esAdmin = $user->hasRole('Administrador');
            $conductorPendientesCount = AlistamientoVehiculo::query()
                ->whereIn('estado', ['pendiente_retiro', 'en_traslado'])
                ->whereNull('entregado_alistamiento_en')
                ->when(! $esAdmin, static function ($query) use ($user): void {
                    $query->where(static function ($sub) use ($user): void {
                        $sub->where('conductor_user_id', $user->id)
                            ->orWhereNull('conductor_user_id');
                    });
                })
                ->count();
        }

        $puedeVerAlistamiento = $user !== null
            && $user->hasAnyRole(['Alistamiento', 'Jefe de Alistamiento', 'Administrador']);

        $alistamientoPendientesCount = 0;
        $alistamientoServiciosPendientesCount = 0;
        if ($puedeVerAlistamiento) {
            $listosParaRetirarCount = AlistamientoVehiculo::query()
                ->where('estado', 'listo_para_retirar')
                ->count();
            $enAlistamientoCount = Vehiculo::query()
                ->whereHas('estado', static fn ($q) => $q->where('nombre', 'En Alistamiento'))
                ->whereDoesntHave('alistamiento', static fn ($q) => $q->whereIn('estado', ['listo_para_retirar', 'pendiente_retiro', 'en_traslado']))
                ->count();
            $alistamientoPendientesCount = $listosParaRetirarCount + $enAlistamientoCount;

            if (Schema::hasTable('solicitudes_compra_alistamiento') && Schema::hasColumn('solicitudes_compra_alistamiento', 'categoria_solicitud')) {
                $alistamientoServiciosPendientesCount = SolicitudCompraAlistamiento::query()
                    ->where('categoria_solicitud', 'servicio')
                    ->whereIn('estado', ['pendiente', 'en_gestion'])
                    ->count();
            }
        }

        $puedeVerCompras = $user !== null
            && $user->hasAnyRole(['Compras', 'Administrador']);
        $comprasPendientesCount = 0;
        if ($puedeVerCompras && Schema::hasTable('solicitudes_compra_alistamiento')) {
            $comprasQuery = SolicitudCompraAlistamiento::query()
                ->where('estado', 'pendiente');
            if (Schema::hasColumn('solicitudes_compra_alistamiento', 'categoria_solicitud')) {
                $comprasQuery->where(static function ($q): void {
                    $q->whereNull('categoria_solicitud')
                        ->orWhere('categoria_solicitud', '!=', 'servicio');
                });
            }
            $comprasPendientesCount = $comprasQuery->count();
        }

        $puedeVerBodega = $user !== null
            && ($user->hasAnyRole(['Bodega', 'Administrador']) || $user->can('ver bodega'));
        $bodegaPendientesCount = $puedeVerBodega && Schema::hasTable('bodega_solicitudes_recepcion')
            ? BodegaSolicitudRecepcion::query()
                ->where('estado', 'pendiente')
                ->count()
            : 0;

        $puedeVerDocumentos = $user !== null
            && $user->hasAnyRole([
                'Administrador',
                'Administracion',
                'Administración',
                'Administrativo',
                'Documentacion',
                'Documentación',
                'Vendedor',
            ]);
        $documentosPendientesCount = 0;
        if ($puedeVerDocumentos && Schema::hasTable('validacion_documentos')) {
            $esSoloVendedor = $user->hasRole('Vendedor')
                && ! $user->hasAnyRole([
                    'Administrador',
                    'Administracion',
                    'Administración',
                    'Administrativo',
                    'Documentacion',
                    'Documentación',
                ]);

            $documentosPendientesCount = ValidacionDocumento::query()
                ->whereIn('estado_revision', ['pendiente', 'pendiente_comprobante'])
                ->when($esSoloVendedor, static function ($query): void {
                    $query->where(static function ($q): void {
                        $q->whereNull('categoria_ingreso')
                            ->orWhereRaw('LOWER(TRIM(categoria_ingreso)) != ?', ['empresa']);
                    });
                })
                ->count();
        }

        $notificacionesData = [
            'no_leidas_count' => 0,
            'recientes' => [],
        ];

        if ($user !== null && Schema::hasTable('notifications')) {
            $notificacionesData = [
                'no_leidas_count' => $user->unreadNotifications()->count(),
                'recientes' => $user->notifications()
                    ->orderByDesc('created_at')
                    ->limit(10)
                    ->get()
                    ->map(static fn ($n): array => [
                        'id' => $n->id,
                        'data' => is_array($n->data) ? $n->data : [],
                        'read_at' => $n->read_at?->toIso8601String(),
                        'created_at_relativo' => $n->created_at?->locale('es')->diffForHumans() ?? '',
                        'created_at_fecha' => $n->created_at?->format('d/m/Y H:i') ?? '',
                    ])
                    ->values()
                    ->all(),
            ];
        }

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user,
                'roles' => $roles,
                'permissions' => $user?->getAllPermissions()->pluck('name')->values()->all() ?? [],
                'notificaciones' => $notificacionesData,
            ],
            'conductor_pendientes_count' => $conductorPendientesCount,
            'alistamiento_pendientes_count' => $alistamientoPendientesCount,
            'alistamiento_servicios_pendientes_count' => $alistamientoServiciosPendientesCount,
            'compras_pendientes_count' => $comprasPendientesCount,
            'bodega_pendientes_count' => $bodegaPendientesCount,
            'documentos_pendientes_count' => $documentosPendientesCount,
        ];
    }
}
