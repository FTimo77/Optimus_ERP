<?php

namespace App\Http\Controllers;

use App\Models\SolicitudCompraAlistamiento;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ComprasController extends Controller
{
    public function index(): Response
    {
        $solicitudes = SolicitudCompraAlistamiento::query()
            ->with([
                'vehiculo.marca:id_marca,nombre',
                'vehiculo.color:id_color,nombre',
                'vehiculo.tipoVehiculo:id_tipo_vehiculo,nombre',
                'alistamiento.validacionDocumento:id,datos_ingreso',
                'solicitante:id,name',
            ])
            ->orderByRaw("CASE estado WHEN 'pendiente' THEN 1 WHEN 'en_gestion' THEN 2 WHEN 'comprado' THEN 3 ELSE 4 END")
            ->orderByDesc('created_at')
            ->get();

        $sinVehiculo = $solicitudes->filter(static fn (SolicitudCompraAlistamiento $s): bool => $s->vehiculo === null);
        $marcasPorId = $sinVehiculo->isNotEmpty()
            ? DB::table('marca_vehiculos')->pluck('nombre', 'id_marca')
            : collect();

        $listado = $solicitudes->map(function (SolicitudCompraAlistamiento $s) use ($marcasPorId): array {
            $vehiculo = $s->vehiculo;
            $datosIngreso = is_array($s->alistamiento?->validacionDocumento?->datos_ingreso)
                ? $s->alistamiento->validacionDocumento->datos_ingreso
                : [];

            $marca = $vehiculo?->marca?->nombre
                ?? ($marcasPorId[$datosIngreso['id_marca'] ?? null] ?? null)
                ?? ($datosIngreso['marca_nombre'] ?? 'Sin marca');
            $modelo = $vehiculo?->modelo ?? ($datosIngreso['modelo'] ?? 'Sin modelo');
            $anio = $vehiculo?->anio ?? ($datosIngreso['anio'] ?? null);

            return [
                'id' => $s->id,
                'placa' => $vehiculo?->id_vehiculo ?? $s->placa_referencia,
                'marca' => $marca,
                'modelo' => $modelo,
                'anio' => $anio,
                'tipo_vehiculo' => $vehiculo?->tipoVehiculo?->nombre,
                'solicitante_nombre' => $s->solicitante?->name ?? 'Alistamiento',
                'items_faltantes' => is_array($s->items_faltantes) ? $s->items_faltantes : [],
                'observaciones' => $s->observaciones ?? '',
                'estado' => $s->estado,
                'fecha_reporte' => $s->created_at?->format('d/m/Y H:i'),
                'id_alistamiento' => $s->id_alistamiento,
            ];
        })->values();

        return Inertia::render('Compras/Index', [
            'solicitudes' => $listado,
            'resumen' => [
                'total' => $listado->count(),
                'pendientes' => $listado->where('estado', 'pendiente')->count(),
                'en_gestion' => $listado->where('estado', 'en_gestion')->count(),
                'comprados' => $listado->where('estado', 'comprado')->count(),
            ],
            'success' => session('success'),
        ]);
    }

    public function actualizarEstado(Request $request, SolicitudCompraAlistamiento $solicitud): RedirectResponse
    {
        $validated = $request->validate([
            'estado' => ['required', 'string', Rule::in(['pendiente', 'en_gestion', 'comprado'])],
            'observaciones' => ['nullable', 'string', 'max:2000'],
        ]);

        $solicitud->update([
            'estado' => $validated['estado'],
            'observaciones' => array_key_exists('observaciones', $validated)
                ? (trim((string) $validated['observaciones']) ?: null)
                : $solicitud->observaciones,
        ]);

        return back()->with('success', "Solicitud #{$solicitud->id} actualizada a estado {$validated['estado']}.");
    }
}
