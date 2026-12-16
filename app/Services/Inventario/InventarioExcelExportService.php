<?php

namespace App\Services\Inventario;

use App\Models\User;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InventarioExcelExportService
{
    public function __construct(
        private readonly InventarioConsultaService $consultaService,
    ) {}

    public function exportar(User $usuario): StreamedResponse
    {
        $datosDashboard = $this->consultaService->obtenerDatosDashboard($usuario);
        $vehiculos = $datosDashboard['vehiculos'];

        $conColumnasFinancieras = $this->consultaService->puedeVerDatosFinancieros($usuario)
            || $usuario->can('editar costo adquisicion')
            || $usuario->can('ver reportes financieros')
            || $usuario->hasAnyRole(['Administrador', 'Administracion', 'Administración', 'Administrativo']);

        $spreadsheet = new Spreadsheet;
        $spreadsheet->getProperties()
            ->setCreator('Optimus ERP')
            ->setTitle('Inventario de Vehículos')
            ->setSubject('Exportación de Inventario Vehicular');

        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Inventario');

        if ($conColumnasFinancieras) {
            $encabezados = [
                'ID / Placa',
                'Marca',
                'Modelo',
                'Año',
                'Color',
                'Clase',
                'Chasis (VIN)',
                'Motor',
                'Kilometraje',
                'Método de Ingreso',
                'Proveedor',
                'Patio / Ubicación',
                'Estado',
                'Tipo de Contrato',
                'Costo Adquisición ($)',
                'Gastos Acumulados ($)',
                'Costo Total ($)',
                'Precio Venta ($)',
                'Margen Estimado ($)',
                'Estado Documentación / Alertas',
                'Fecha de Ingreso',
            ];
            $columnasMoneda = ['O', 'P', 'Q', 'R', 'S'];
            $columnaKilometraje = 'I';
        } else {
            $encabezados = [
                'Placa',
                'Marca',
                'Modelo',
                'Año',
                'Color',
                'Clase',
                'Kilometraje',
                'Patio / Ubicación',
                'Estado',
                'Precio Venta ($)',
            ];
            $columnasMoneda = ['J'];
            $columnaKilometraje = 'G';
        }

        $totalColumnas = count($encabezados);
        $ultimaColumna = Coordinate::stringFromColumnIndex($totalColumnas);

        foreach ($encabezados as $indice => $titulo) {
            $colLetra = Coordinate::stringFromColumnIndex($indice + 1);
            $sheet->setCellValue("{$colLetra}1", $titulo);
        }

        $sheet->getStyle("A1:{$ultimaColumna}1")->applyFromArray([
            'font' => [
                'bold' => true,
                'color' => ['rgb' => 'FFFFFF'],
                'size' => 10,
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => '111827'],
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(24);

        $filaActual = 2;
        foreach ($vehiculos as $auto) {
            $placa = (string) ($auto['id_vehiculo'] ?? '');
            $marca = (string) ($auto['marca']['nombre'] ?? 'Sin marca');
            $modelo = (string) ($auto['modelo'] ?? '');
            $anio = isset($auto['anio']) && $auto['anio'] !== '' ? (int) $auto['anio'] : '';
            $color = (string) ($auto['color']['nombre'] ?? '');
            $clase = (string) ($auto['clase']['nombre'] ?? '');
            $kilometraje = isset($auto['kilometraje']) && $auto['kilometraje'] !== null
                ? (int) $auto['kilometraje']
                : null;
            $patio = (string) ($auto['patio']['nombre'] ?? 'Sin asignar');
            $estado = (string) ($auto['estado']['nombre'] ?? 'Sin estado');
            $precioVenta = isset($auto['precio_venta']) && $auto['precio_venta'] !== null
                ? round((float) $auto['precio_venta'], 2)
                : null;

            if ($conColumnasFinancieras) {
                $chasis = (string) ($auto['chasis'] ?? '');
                $motor = (string) ($auto['motor'] ?? '');
                $metodoIngreso = $this->formatearMetodoIngreso($auto['metodo_ingreso'] ?? null);
                $proveedor = (string) ($auto['proveedor_nombre'] ?? 'No registrado');
                $tipoContrato = (string) ($auto['tipo_contrato_nombre'] ?? 'Sin definir');

                $costoAdquisicion = round((float) ($auto['costo_adquisicion'] ?? 0), 2);
                $gastosAcumulados = round((float) ($auto['gastos_acumulados'] ?? 0), 2);
                $costoTotal = round($costoAdquisicion + $gastosAcumulados, 2);
                $margenEstimado = $precioVenta !== null && $precioVenta > 0
                    ? round($precioVenta - $costoTotal, 2)
                    : null;

                $resumenAlertas = $this->construirResumenAlertas($auto);
                $fechaIngreso = ! empty($auto['created_at'])
                    ? Carbon::parse((string) $auto['created_at'])->format('d/m/Y H:i')
                    : '';

                $valores = [
                    $placa,
                    $marca,
                    $modelo,
                    $anio,
                    $color,
                    $clase,
                    $chasis,
                    $motor,
                    $kilometraje,
                    $metodoIngreso,
                    $proveedor,
                    $patio,
                    $estado,
                    $tipoContrato,
                    $costoAdquisicion,
                    $gastosAcumulados,
                    $costoTotal,
                    $precioVenta,
                    $margenEstimado,
                    $resumenAlertas,
                    $fechaIngreso,
                ];
            } else {
                $valores = [
                    $placa,
                    $marca,
                    $modelo,
                    $anio,
                    $color,
                    $clase,
                    $kilometraje,
                    $patio,
                    $estado,
                    $precioVenta,
                ];
            }

            foreach ($valores as $indice => $valor) {
                $colLetra = Coordinate::stringFromColumnIndex($indice + 1);
                $sheet->setCellValue("{$colLetra}{$filaActual}", $valor);
            }

            if ($filaActual % 2 === 1) {
                $sheet->getStyle("A{$filaActual}:{$ultimaColumna}{$filaActual}")
                    ->getFill()
                    ->setFillType(Fill::FILL_SOLID)
                    ->getStartColor()
                    ->setRGB('F9FAFB');
            }

            $filaActual++;
        }

        $ultimaFilaDatos = max(1, $filaActual - 1);

        if ($ultimaFilaDatos >= 2) {
            $sheet->getStyle("A2:{$ultimaColumna}{$ultimaFilaDatos}")->applyFromArray([
                'borders' => [
                    'allBorders' => [
                        'borderStyle' => Border::BORDER_THIN,
                        'color' => ['rgb' => 'E5E7EB'],
                    ],
                ],
                'alignment' => [
                    'vertical' => Alignment::VERTICAL_CENTER,
                ],
            ]);

            $sheet->getStyle("{$columnaKilometraje}2:{$columnaKilometraje}{$ultimaFilaDatos}")
                ->getNumberFormat()
                ->setFormatCode('#,##0');

            foreach ($columnasMoneda as $colMoneda) {
                $sheet->getStyle("{$colMoneda}2:{$colMoneda}{$ultimaFilaDatos}")
                    ->getNumberFormat()
                    ->setFormatCode('$#,##0.00');
            }
        }

        for ($colIdx = 1; $colIdx <= $totalColumnas; $colIdx++) {
            $colLetra = Coordinate::stringFromColumnIndex($colIdx);
            $sheet->getColumnDimension($colLetra)->setAutoSize(true);
        }

        $sheet->freezePane('A2');
        $sheet->setAutoFilter("A1:{$ultimaColumna}{$ultimaFilaDatos}");

        $nombreArchivo = 'Inventario_Vehiculos_'.now()->format('Y-m-d_Hi').'.xlsx';

        return response()->streamDownload(
            static function () use ($spreadsheet): void {
                $writer = new Xlsx($spreadsheet);
                $writer->save('php://output');
                $spreadsheet->disconnectWorksheets();
            },
            $nombreArchivo,
            [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    private function formatearMetodoIngreso(mixed $metodo): string
    {
        return match (strtolower(trim((string) ($metodo ?? '')))) {
            'particular' => 'Particular',
            'empresa' => 'Empresa',
            'nuevos', 'nuevo' => 'Nuevos',
            default => 'No especificado',
        };
    }

    /**
     * @param  array<string, mixed>  $auto
     */
    private function construirResumenAlertas(array $auto): string
    {
        $motivos = [];
        if (is_array($auto['motivos_alerta'] ?? null)) {
            foreach ($auto['motivos_alerta'] as $motivo) {
                $texto = trim((string) $motivo);
                if ($texto !== '') {
                    $motivos[] = $texto;
                }
            }
        }

        if ($motivos !== []) {
            return implode(' | ', array_unique($motivos));
        }

        if ((bool) ($auto['pendiente_validacion_documentos'] ?? false)) {
            return 'Pendiente validación documental';
        }

        if ((bool) ($auto['contrato_pendiente'] ?? false)) {
            return 'Contrato pendiente';
        }

        return 'Al día';
    }
}
