<?php

namespace App\Http\Controllers;

use App\Services\ComprobanteOcrService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ComprobanteOcrController extends Controller
{
    public function analizar(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'comprobante' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'modulo' => ['nullable', 'string', 'max:60'],
        ], [
            'comprobante.required' => 'Debes seleccionar un archivo de comprobante (JPG, PNG, WEBP o PDF).',
        ]);

        $resultado = ComprobanteOcrService::analizar(
            $request->file('comprobante'),
            (string) ($validated['modulo'] ?? 'general'),
        );

        return response()->json($resultado);
    }
}
