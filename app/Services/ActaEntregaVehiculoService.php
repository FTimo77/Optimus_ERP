<?php

namespace App\Services;

use App\Models\AlistamientoVehiculo;
use App\Models\BodegaElemento;
use App\Models\CustodiaDocumentoVehiculo;
use App\Models\Venta;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\SimpleType\Jc;
use PhpOffice\PhpWord\SimpleType\TblWidth;
use RuntimeException;

class ActaEntregaVehiculoService
{
    /**
     * Genera el Acta de Entrega / Recepción Dinámica del Vehículo (.docx)
     * y la almacena en el disco privado (`local`).
     *
     * @return array{ruta: string, nombre_archivo: string}
     */
    public function generar(Venta $venta): array
    {
        $venta->loadMissing([
            'cliente',
            'user',
            'vehiculo.marca',
            'vehiculo.clase',
            'vehiculo.color',
            'vehiculo.tipo_combustible',
            'vehiculo.transmision',
            'vehiculo.tipoVehiculo',
            'vehiculo.patio',
            'vehiculo.tipoContrato',
            'vehiculo.documentos.tipoContrato',
            'vehiculo.custodias.usuarioRecepcion',
            'vehiculo.custodias.patioActual',
            'vehiculo.alistamiento',
        ]);

        $vehiculo = $venta->vehiculo;
        $placa = strtoupper(preg_replace('/[^A-Z0-9]/', '', (string) ($vehiculo?->id_vehiculo ?? $venta->id_vehiculo)) ?? 'SINPLACA');
        $fechaCodigo = Carbon::now('America/Guayaquil')->format('Ymd');
        $fechaLarga = Carbon::now('America/Guayaquil')->locale('es')->translatedFormat('d \d\e F \d\e Y');

        $phpWord = new PhpWord;
        $phpWord->setDefaultFontName('Calibri');
        $phpWord->setDefaultFontSize(10);

        $section = $phpWord->addSection([
            'marginTop' => 900,
            'marginBottom' => 900,
            'marginLeft' => 1000,
            'marginRight' => 1000,
        ]);

        $estiloTitulo = ['name' => 'Calibri', 'size' => 14, 'bold' => true, 'color' => '111827'];
        $estiloSubtitulo = ['name' => 'Calibri', 'size' => 10, 'color' => '4B5563'];
        $estiloSeccion = ['name' => 'Calibri', 'size' => 11, 'bold' => true, 'color' => '1F2937'];
        $estiloEtiqueta = ['name' => 'Calibri', 'size' => 9.5, 'bold' => true, 'color' => '111827'];
        $estiloValor = ['name' => 'Calibri', 'size' => 9.5, 'color' => '1F2937'];
        $estiloEncabezadoTabla = ['name' => 'Calibri', 'size' => 9.5, 'bold' => true, 'color' => 'FFFFFF'];
        $estiloTextoNormal = ['name' => 'Calibri', 'size' => 10, 'color' => '1F2937'];
        $estiloTextoSuave = ['name' => 'Calibri', 'size' => 9.5, 'italic' => true, 'color' => '4B5563'];

        $estiloTabla = [
            'borderSize' => 6,
            'borderColor' => 'CBD5E1',
            'cellMargin' => 70,
            'width' => 5000,
            'unit' => TblWidth::PERCENT,
        ];
        $phpWord->addTableStyle('ActaTabla', $estiloTabla);

        // Encabezado Institucional
        $section->addText('OPTIMUS AUTOS', ['name' => 'Calibri', 'size' => 12, 'bold' => true, 'color' => 'B45309'], ['alignment' => Jc::CENTER, 'spaceAfter' => 40]);
        $section->addText('ACTA DE ENTREGA Y RECEPCIÓN DE VEHÍCULO', $estiloTitulo, ['alignment' => Jc::CENTER, 'spaceAfter' => 60]);
        $section->addText(
            sprintf('Quito, %s  |  Expediente Venta #%d  |  Placa: %s', $fechaLarga, $venta->id_venta, $placa),
            $estiloSubtitulo,
            ['alignment' => Jc::CENTER, 'spaceAfter' => 220],
        );

        // 1. DATOS DE LAS PARTES Y OPERACIÓN
        $this->agregarTituloSeccion($section, '1. DATOS DE LAS PARTES Y OPERACIÓN', $estiloSeccion);

        $datosCedula = is_array($venta->datos_cedula_comprador) ? $venta->datos_cedula_comprador : [];
        $compradorNombre = trim((string) ($venta->cliente?->nombre_completo ?? $datosCedula['nombre_completo'] ?? 'No registrado'));
        $compradorCedula = trim((string) ($venta->cliente?->cedula ?? $datosCedula['cedula'] ?? 'No registrada'));
        $compradorTelefono = trim((string) ($venta->cliente?->telefono ?? $datosCedula['telefono'] ?? 'No registrado'));
        $compradorDireccion = trim((string) ($venta->cliente?->direccion ?? $datosCedula['direccion'] ?? 'No registrada'));
        $compradorCorreo = trim((string) ($venta->cliente?->correo ?? $datosCedula['correo'] ?? 'No registrado'));
        $vendedorNombre = trim((string) ($venta->user?->name ?? 'Asesor Comercial'));
        $formaPagoTexto = match (strtolower(trim((string) ($venta->forma_pago ?? '')))) {
            'credito' => 'Crédito Directo',
            'cuotas_contado' => 'Cuotas de Contado',
            'contado' => 'De Contado',
            default => 'Por definir',
        };
        $tipoOperacionTexto = strtolower((string) ($venta->tipo_operacion ?? 'venta')) === 'reserva' ? 'Reserva' : 'Venta';

        $tablaPartes = $section->addTable('ActaTabla');
        $this->agregarFilaClaveValor($tablaPartes, 'Concesionario / Entrega:', 'OPTIMUS AUTOS — '.$vendedorNombre, 'Operación / Pago:', "{$tipoOperacionTexto} · {$formaPagoTexto}", $estiloEtiqueta, $estiloValor);
        $this->agregarFilaClaveValor($tablaPartes, 'Comprador / Recibe:', mb_strtoupper($compradorNombre, 'UTF-8'), 'Cédula / RUC:', $compradorCedula, $estiloEtiqueta, $estiloValor);
        $this->agregarFilaClaveValor($tablaPartes, 'Teléfono:', $compradorTelefono, 'Correo:', $compradorCorreo, $estiloEtiqueta, $estiloValor);
        $this->agregarFilaClaveValor($tablaPartes, 'Dirección:', $compradorDireccion, 'Patio de Entrega:', (string) ($vehiculo?->patio?->nombre ?? 'Matriz'), $estiloEtiqueta, $estiloValor);

        // 2. IDENTIFICACIÓN DEL VEHÍCULO
        $this->agregarTituloSeccion($section, '2. IDENTIFICACIÓN DEL VEHÍCULO', $estiloSeccion);

        $tablaVehiculo = $section->addTable('ActaTabla');
        $this->agregarFilaClaveValor($tablaVehiculo, 'Placa:', $placa, 'Marca / Modelo:', trim(sprintf('%s %s', $vehiculo?->marca?->nombre ?? 'N/D', $vehiculo?->modelo ?? '')), $estiloEtiqueta, $estiloValor);
        $this->agregarFilaClaveValor($tablaVehiculo, 'Año:', (string) ($vehiculo?->anio ?? 'N/D'), 'Color:', (string) ($vehiculo?->color?->nombre ?? 'N/D'), $estiloEtiqueta, $estiloValor);
        $this->agregarFilaClaveValor($tablaVehiculo, 'Clase / Tipo:', trim(sprintf('%s %s', $vehiculo?->clase?->nombre ?? '', $vehiculo?->tipoVehiculo?->nombre ?? '')) ?: 'N/D', 'Transmisión:', (string) ($vehiculo?->transmision?->nombre ?? 'N/D'), $estiloEtiqueta, $estiloValor);
        $this->agregarFilaClaveValor($tablaVehiculo, 'Combustible:', (string) ($vehiculo?->tipo_combustible?->nombre ?? 'N/D'), 'Kilometraje:', $vehiculo?->kilometraje !== null ? number_format((int) $vehiculo->kilometraje, 0, ',', '.').' km' : 'N/D', $estiloEtiqueta, $estiloValor);
        $this->agregarFilaClaveValor($tablaVehiculo, 'N.º Chasis (VIN):', (string) ($vehiculo?->chasis ?: 'N/D'), 'N.º Motor:', (string) ($vehiculo?->motor ?: 'N/D'), $estiloEtiqueta, $estiloValor);

        // 3. DOCUMENTACIÓN Y LLAVES ENTREGADAS (INVENTARIO)
        $this->agregarTituloSeccion($section, '3. DOCUMENTACIÓN Y LLAVES ENTREGADAS (INVENTARIO)', $estiloSeccion);

        $filasDocumentacion = $this->construirFilasDocumentacionInventario($venta);
        $tablaDocs = $section->addTable('ActaTabla');
        $this->agregarEncabezadoTabla($tablaDocs, ['Documento / Ítem', 'Estado / Cantidad', 'Detalle / Custodia'], [2800, 2200, 4200], $estiloEncabezadoTabla);
        foreach ($filasDocumentacion as $fila) {
            $row = $tablaDocs->addRow();
            $row->addCell(2800)->addText($fila['item'], $estiloEtiqueta, ['spaceAfter' => 20]);
            $row->addCell(2200)->addText($fila['estado'], $estiloValor, ['spaceAfter' => 20]);
            $row->addCell(4200)->addText($fila['detalle'], $estiloValor, ['spaceAfter' => 20]);
        }

        // 4. EQUIPAMIENTO, HERRAMIENTAS Y ESTADO GENERAL DEL VEHÍCULO
        $this->agregarTituloSeccion($section, '4. EQUIPAMIENTO, HERRAMIENTAS Y ESTADO GENERAL DEL VEHÍCULO', $estiloSeccion);

        $filasEquipamiento = $this->construirFilasEquipamiento($venta);
        $tablaEquip = $section->addTable('ActaTabla');
        $this->agregarEncabezadoTabla($tablaEquip, ['Equipamiento / Herramienta', 'Cantidad / Estado', 'Observación'], [3200, 2200, 3800], $estiloEncabezadoTabla);
        foreach ($filasEquipamiento as $fila) {
            $row = $tablaEquip->addRow();
            $row->addCell(3200)->addText($fila['item'], $estiloEtiqueta, ['spaceAfter' => 20]);
            $row->addCell(2200)->addText($fila['estado'], $estiloValor, ['spaceAfter' => 20]);
            $row->addCell(3800)->addText($fila['observacion'], $estiloValor, ['spaceAfter' => 20]);
        }

        // 5. DETALLES Y OBSERVACIONES DE LA NEGOCIACIÓN
        $this->agregarTituloSeccion($section, '5. DETALLES Y OBSERVACIONES DE LA NEGOCIACIÓN', $estiloSeccion);

        $detallesTexto = trim((string) ($venta->detalles_negociacion ?? ''));
        $tablaNegociacion = $section->addTable([
            'borderSize' => 6,
            'borderColor' => 'CBD5E1',
            'cellMargin' => 110,
            'width' => 5000,
            'unit' => TblWidth::PERCENT,
        ]);
        $rowNeg = $tablaNegociacion->addRow();
        $celdaNeg = $rowNeg->addCell(9200, ['bgColor' => 'F8FAFC']);

        if ($detallesTexto !== '') {
            $lineas = preg_split('/\r\n|\r|\n/', $detallesTexto) ?: [$detallesTexto];
            foreach ($lineas as $indice => $linea) {
                $esUltima = $indice === array_key_last($lineas);
                $celdaNeg->addText(
                    $linea === '' ? ' ' : $linea,
                    $estiloTextoNormal,
                    ['spaceAfter' => $esUltima ? 20 : 60, 'lineHeight' => 1.15],
                );
            }
        } else {
            $celdaNeg->addText(
                'Sin observaciones ni acuerdos adicionales fuera de lo detallado en la presente acta.',
                $estiloTextoSuave,
                ['spaceAfter' => 20],
            );
        }

        // CLÁUSULA DE CONFORMIDAD
        $section->addTextBreak(1);
        $section->addText(
            'CLÁUSULA DE CONFORMIDAD: Las partes declaran que el vehículo descrito en la presente acta, junto con la documentación, llaves, equipamiento y acuerdos detallados anteriormente, ha sido verificado físicamente y entregado a entera satisfacción del comprador, quien recibe conforme y asume la responsabilidad de uso, custodia y circulación a partir de la fecha y hora de suscripción de este documento.',
            ['name' => 'Calibri', 'size' => 9.5, 'color' => '374151'],
            ['alignment' => Jc::BOTH, 'spaceAfter' => 360],
        );

        // FIRMAS
        $tablaFirmas = $section->addTable([
            'borderSize' => 0,
            'borderColor' => 'FFFFFF',
            'cellMargin' => 80,
            'width' => 5000,
            'unit' => TblWidth::PERCENT,
        ]);
        $filaFirmas = $tablaFirmas->addRow();

        $celdaEntrega = $filaFirmas->addCell(4600);
        $celdaEntrega->addText('________________________________________', $estiloValor, ['alignment' => Jc::CENTER, 'spaceAfter' => 40]);
        $celdaEntrega->addText('ENTREGA (VENDEDOR / CONCESIONARIO)', $estiloEtiqueta, ['alignment' => Jc::CENTER, 'spaceAfter' => 20]);
        $celdaEntrega->addText($vendedorNombre, $estiloValor, ['alignment' => Jc::CENTER, 'spaceAfter' => 15]);
        $celdaEntrega->addText('OPTIMUS AUTOS', $estiloSubtitulo, ['alignment' => Jc::CENTER, 'spaceAfter' => 0]);

        $celdaRecibe = $filaFirmas->addCell(4600);
        $celdaRecibe->addText('________________________________________', $estiloValor, ['alignment' => Jc::CENTER, 'spaceAfter' => 40]);
        $celdaRecibe->addText('RECIBE CONFORME (COMPRADOR)', $estiloEtiqueta, ['alignment' => Jc::CENTER, 'spaceAfter' => 20]);
        $celdaRecibe->addText(mb_strtoupper($compradorNombre, 'UTF-8'), $estiloValor, ['alignment' => Jc::CENTER, 'spaceAfter' => 15]);
        $celdaRecibe->addText('C.I. / RUC: '.$compradorCedula, $estiloSubtitulo, ['alignment' => Jc::CENTER, 'spaceAfter' => 0]);

        $nombreArchivo = sprintf('Acta_de_Entrega_%s_%s.docx', $placa, $fechaCodigo);
        $rutaRelativa = sprintf(
            'documentos/actas-entrega/ventas/Acta_de_Entrega_%s_%s_%s.docx',
            $placa,
            $fechaCodigo,
            bin2hex(random_bytes(4)),
        );

        $tempFile = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            .DIRECTORY_SEPARATOR
            .'acta_entrega_'.bin2hex(random_bytes(8)).'.docx';

        try {
            $writer = IOFactory::createWriter($phpWord, 'Word2007');
            $writer->save($tempFile);

            $contenido = file_get_contents($tempFile);
            if ($contenido === false) {
                throw new RuntimeException('No se pudo leer el archivo temporal del Acta de Entrega.');
            }

            if (! Storage::disk('local')->put($rutaRelativa, $contenido)) {
                throw new RuntimeException('No se pudo almacenar el Acta de Entrega en el disco privado.');
            }
        } finally {
            if (is_file($tempFile)) {
                @unlink($tempFile);
            }
        }

        return [
            'ruta' => $rutaRelativa,
            'nombre_archivo' => $nombreArchivo,
        ];
    }

    /**
     * @param  array<string, mixed>  $estiloSeccion
     */
    private function agregarTituloSeccion(mixed $section, string $titulo, array $estiloSeccion): void
    {
        $section->addText($titulo, $estiloSeccion, [
            'spaceBefore' => 180,
            'spaceAfter' => 80,
            'borderBottomSize' => 6,
            'borderBottomColor' => 'D97706',
        ]);
    }

    /**
     * @param  list<string>  $encabezados
     * @param  list<int>  $anchos
     * @param  array<string, mixed>  $estiloEncabezado
     */
    private function agregarEncabezadoTabla(mixed $tabla, array $encabezados, array $anchos, array $estiloEncabezado): void
    {
        $row = $tabla->addRow(null, ['tblHeader' => true]);
        foreach ($encabezados as $i => $texto) {
            $row->addCell($anchos[$i] ?? 2500, ['bgColor' => '1F2937'])
                ->addText($texto, $estiloEncabezado, ['spaceAfter' => 20]);
        }
    }

    /**
     * @param  array<string, mixed>  $estiloEtiqueta
     * @param  array<string, mixed>  $estiloValor
     */
    private function agregarFilaClaveValor(
        mixed $tabla,
        string $k1,
        string $v1,
        string $k2,
        string $v2,
        array $estiloEtiqueta,
        array $estiloValor,
    ): void {
        $row = $tabla->addRow();
        $row->addCell(1800, ['bgColor' => 'F3F4F6'])->addText($k1, $estiloEtiqueta, ['spaceAfter' => 20]);
        $row->addCell(2800)->addText($v1 !== '' ? $v1 : 'N/D', $estiloValor, ['spaceAfter' => 20]);
        $row->addCell(1800, ['bgColor' => 'F3F4F6'])->addText($k2, $estiloEtiqueta, ['spaceAfter' => 20]);
        $row->addCell(2800)->addText($v2 !== '' ? $v2 : 'N/D', $estiloValor, ['spaceAfter' => 20]);
    }

    /**
     * @return list<array{item: string, estado: string, detalle: string}>
     */
    private function construirFilasDocumentacionInventario(Venta $venta): array
    {
        $vehiculo = $venta->vehiculo;
        $custodias = $vehiculo?->custodias ?? collect();
        $documentos = $vehiculo?->documentos;

        $ultimaPorItem = static function (string $item) use ($custodias): ?CustodiaDocumentoVehiculo {
            return $custodias
                ->where('item', $item)
                ->sortByDesc('id_custodia')
                ->first();
        };

        $filas = [];

        // Matrícula
        $custMatricula = $ultimaPorItem('matricula');
        $tieneMatricula = $custMatricula !== null || ! empty($vehiculo?->ruta_matricula) || ! empty($documentos?->ruta_matricula);
        $filas[] = [
            'item' => 'Documento de Matrícula',
            'estado' => $tieneMatricula ? 'Registrado / Disponible' : 'Sin registro en inventario',
            'detalle' => $this->formatearDetalleCustodia($custMatricula, $vehiculo?->lugar_matricula ? 'Lugar: '.$vehiculo->lugar_matricula : 'Verificado en expediente'),
        ];

        // RTV
        $custRtv = $ultimaPorItem('rtv');
        $tieneRtv = $custRtv !== null || ! empty($documentos?->ruta_revision) || $vehiculo?->fecha_revision !== null;
        $fechaRtv = $vehiculo?->fecha_revision?->format('Y-m-d');
        $filas[] = [
            'item' => 'Revisión Técnica Vehicular (RTV)',
            'estado' => $tieneRtv ? 'Registrada' : 'No registrada / N/A',
            'detalle' => $this->formatearDetalleCustodia($custRtv, $fechaRtv ? 'Fecha RTV: '.$fechaRtv : 'Sin observación adicional'),
        ];

        // Llaves
        $custLlaves = $ultimaPorItem('llaves');
        $cantidadLlaves = $vehiculo?->cantidad_llaves_fisicas
            ?? $vehiculo?->cantidad_llaves_confirmadas
            ?? $vehiculo?->llaves_recibidas_asesor
            ?? 0;
        $filas[] = [
            'item' => 'Llaves del Vehículo',
            'estado' => $cantidadLlaves > 0 ? "{$cantidadLlaves} juego(s) / llave(s)" : 'Por confirmar en entrega',
            'detalle' => $this->formatearDetalleCustodia($custLlaves, trim((string) ($vehiculo?->observacion_llaves ?? '')) ?: 'Entrega física al comprador'),
        ];

        // Contrato
        $tipoContratoNombre = trim((string) ($vehiculo?->tipoContrato?->nombre ?? $documentos?->tipoContrato?->nombre ?? 'Propietario'));
        $filas[] = [
            'item' => 'Tipo de Contrato / Respaldo',
            'estado' => $tipoContratoNombre,
            'detalle' => ($vehiculo?->contrato_en_posesion || $documentos?->contrato_en_oficina)
                ? 'Contrato en posesión de oficina'
                : 'En trámite / seguimiento documental',
        ];

        return $filas;
    }

    private function formatearDetalleCustodia(?CustodiaDocumentoVehiculo $custodia, string $fallback): string
    {
        if ($custodia === null) {
            return $fallback;
        }

        $partes = [];
        if ($custodia->estado) {
            $partes[] = 'Estado: '.ucfirst((string) $custodia->estado);
        }
        if ($custodia->usuarioRecepcion?->name) {
            $partes[] = 'Custodia: '.$custodia->usuarioRecepcion->name;
        }
        if ($custodia->patioActual?->nombre) {
            $partes[] = 'Patio: '.$custodia->patioActual->nombre;
        }

        return $partes !== [] ? implode(' · ', $partes) : $fallback;
    }

    /**
     * Construye la tabla dinámica combinando `vehiculo_equipamiento` (si existe),
     * `bodega_elementos` asociados a la placa y los checklists de alistamiento/recepción.
     *
     * @return list<array{item: string, estado: string, observacion: string}>
     */
    private function construirFilasEquipamiento(Venta $venta): array
    {
        $vehiculo = $venta->vehiculo;
        $placa = (string) ($vehiculo?->id_vehiculo ?? $venta->id_vehiculo);
        $filas = [];

        // 1. Tabla vehiculo_equipamiento (si existiera en el esquema)
        if ($placa !== '' && Schema::hasTable('vehiculo_equipamiento')) {
            $registrosEquip = DB::table('vehiculo_equipamiento')
                ->where('id_vehiculo', $placa)
                ->get();

            foreach ($registrosEquip as $reg) {
                $nombre = (string) ($reg->nombre ?? $reg->item ?? $reg->elemento ?? 'Accesorio');
                $estado = (string) ($reg->estado ?? ($reg->presente ?? true ? 'Incluido' : 'No incluido'));
                $obs = trim((string) ($reg->observacion ?? $reg->observaciones ?? '—'));
                $filas[] = [
                    'item' => $nombre,
                    'estado' => $estado,
                    'observacion' => $obs !== '' ? $obs : '—',
                ];
            }
        }

        // 2. Herramientas y accesorios en Bodega vinculados a la placa
        if ($placa !== '' && Schema::hasTable('bodega_elementos')) {
            $elementosBodega = BodegaElemento::query()
                ->where('id_vehiculo', $placa)
                ->orderBy('nombre')
                ->get();

            foreach ($elementosBodega as $el) {
                $cantidad = max(1, (int) ($el->cantidad ?? 1));
                $estadoFisico = trim((string) ($el->estado_fisico ?? 'Bueno'));
                $ubicacion = trim((string) ($el->ubicacion_actual ?? $el->ubicacion_bodega ?? ''));
                $obs = trim((string) ($el->observaciones ?? ''));
                $detalleObs = trim(implode(' · ', array_filter([
                    $ubicacion !== '' ? 'Ubicación: '.$ubicacion : null,
                    $obs !== '' ? $obs : null,
                ])));

                $filas[] = [
                    'item' => (string) $el->nombre,
                    'estado' => "{$cantidad} u. · {$estadoFisico}",
                    'observacion' => $detalleObs !== '' ? $detalleObs : 'Registrado en inventario de herramientas',
                ];
            }
        }

        // 3. Checklist de Alistamiento / Recepción del Conductor (si no hubo filas o como complemento de estado general)
        $alistamiento = $vehiculo?->alistamiento;
        if ($alistamiento instanceof AlistamientoVehiculo) {
            if ($filas === [] && is_array($alistamiento->checklist_sencillo)) {
                $etiquetasAccesorios = [
                    'gata' => 'Gata hidráulica / mecánica',
                    'llave_ruedas' => 'Llave de ruedas',
                    'palancas' => 'Palancas / Manivela',
                    'triangulos' => 'Triángulos de seguridad',
                    'botiquin' => 'Botiquín de primeros auxilios',
                    'extintor' => 'Extintor',
                    'tapacubos' => 'Tapacubos / Aros',
                    'antena' => 'Antena',
                    'manuales' => 'Manuales del vehículo',
                ];

                foreach ($etiquetasAccesorios as $clave => $etiqueta) {
                    if (! array_key_exists($clave, $alistamiento->checklist_sencillo)) {
                        continue;
                    }
                    $valor = $alistamiento->checklist_sencillo[$clave];
                    $filas[] = [
                        'item' => $etiqueta,
                        'estado' => $valor ? 'Incluido' : 'No incluido / Faltante',
                        'observacion' => 'Según inspección de recepción',
                    ];
                }

                $estadoLlanta = (string) ($alistamiento->checklist_sencillo['estado_llanta_emergencia'] ?? '');
                if ($estadoLlanta !== '') {
                    $filas[] = [
                        'item' => 'Llanta de emergencia',
                        'estado' => AlistamientoVehiculo::ESTADOS_LLANTA_EMERGENCIA[$estadoLlanta] ?? $estadoLlanta,
                        'observacion' => 'Verificada en recepción',
                    ];
                }
            }

            if (! empty($alistamiento->nivel_combustible)) {
                $nivelTexto = AlistamientoVehiculo::NIVELES_COMBUSTIBLE[$alistamiento->nivel_combustible] ?? (string) $alistamiento->nivel_combustible;
                $filas[] = [
                    'item' => 'Nivel de combustible',
                    'estado' => $nivelTexto,
                    'observacion' => 'Registrado en Etapa 3 de Alistamiento',
                ];
            }
        }

        if ($filas === []) {
            $filas[] = [
                'item' => 'Estado general del vehículo',
                'estado' => 'Conforme inventario',
                'observacion' => 'Vehículo verificado físicamente en patio al momento de la entrega.',
            ];
        }

        return $filas;
    }
}
