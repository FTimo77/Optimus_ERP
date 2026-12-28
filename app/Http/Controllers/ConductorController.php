<?php

namespace App\Http\Controllers;

use App\Models\AlistamientoVehiculo;
use App\Services\Conductor\ConductorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ConductorController extends Controller
{
    public function __construct(
        private readonly ConductorService $conductorService,
    ) {}

    public function index(Request $request): Response
    {
        return Inertia::render(
            'Conductor/Index',
            $this->conductorService->construirDatosIndex($request->user()),
        );
    }

    public function planificar(Request $request, AlistamientoVehiculo $alistamiento): RedirectResponse
    {
        $validated = $request->validate([
            'fecha_planificada_retiro' => ['nullable', 'date'],
            'iniciar_traslado' => ['nullable', 'boolean'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
        ]);

        $mensaje = $this->conductorService->planificarRetiro($request->user(), $alistamiento, $validated);

        return back()->with('success', $mensaje);
    }

    public function recibirYEntregar(Request $request, AlistamientoVehiculo $alistamiento): RedirectResponse
    {
        $entregar = $request->boolean('entregar_a_alistamiento');
        $reglasUbicacionTipo = $entregar && $request->has('ubicacion_confirmada_tipo')
            ? ['required', 'string', 'in:patio,bodega,alistamiento,proveedor_servicio']
            : ['nullable', 'string', 'in:patio,bodega,alistamiento,proveedor_servicio'];

        $validated = $request->validate([
            'tipo_checklist' => ['nullable', 'string', 'in:simplificado,completo'],
            'checklist_sencillo' => ['nullable', 'array'],
            'checklist_documentacion' => ['nullable', 'array'],
            'checklist_completo' => ['nullable', 'array'],
            'checklist_completo.items' => ['nullable', 'array'],
            'checklist_completo.items.*' => ['nullable'],
            'checklist_completo.repuestos_requeridos' => ['nullable', 'string', 'max:2000'],
            'entregar_a_alistamiento' => ['nullable'],
            'ubicacion_confirmada_tipo' => $reglasUbicacionTipo,
            'ubicacion_confirmada_id' => ['nullable', 'integer', 'exists:patios,id_patio'],
            'ubicacion_confirmada_nombre' => ['nullable', 'string', 'max:180'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
            'fotos_recepcion' => ['nullable', 'array', 'max:15'],
            'fotos_recepcion.*' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ], [
            'ubicacion_confirmada_tipo.required' => 'Debes confirmar la ubicación física donde dejaste el vehículo.',
        ]);

        $mensaje = $this->conductorService->registrarRecepcionYEntrega($request, $alistamiento, $validated);

        return back()->with('success', $mensaje);
    }
}
