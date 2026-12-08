<?php

/**
 * Configuración parametrizable de Niveles de Alerta del Inventario — Optimus ERP.
 *
 * Modifica los umbrales, listas de estados o activa/desactiva reglas en los bloques
 * `alto`, `medio` y `bajo` para ajustar la clasificación y el ordenamiento automático
 * de vehículos en el tablero de Inventario sin tocar controladores ni vistas.
 */

$prioridades = [
    'alto' => 3,
    'medio' => 2,
    'bajo' => 1,
    'ninguno' => 0,
];

$estadosProcesoVenta = [
    'En proceso de venta',
    'Reservado',
    'En negociación',
    'En negociacion',
];

$estadosVendido = [
    'Vendido',
    'Entregado',
];

$tiposContratoSinArchivo = [
    'Firma directa',
    'Propietario Optimus',
    'Propio',
];

$umbralMultasMedia = 0.0;
$umbralSaldoCreditoMedia = 0.0;
$diasRtvPorVencerBaja = 30;

return [
    // Peso numérico de prioridad para ordenamiento descendente (mayor = primero en tabla)
    'prioridades' => $prioridades,

    // Estados operativos que se consideran negociación o venta activa
    'estados_proceso_venta' => $estadosProcesoVenta,

    // Estados operativos que se consideran vehículo vendido / cerrado
    'estados_vendido' => $estadosVendido,

    // Tipos de contrato exentos de subir archivo físico de contrato
    'tipos_contrato_sin_archivo' => $tiposContratoSinArchivo,

    // Umbrales numéricos configurables
    'umbrales' => [
        'multas_media' => $umbralMultasMedia,
        'saldo_credito_media' => $umbralSaldoCreditoMedia,
        'dias_rtv_por_vencer_baja' => $diasRtvPorVencerBaja,
    ],

    // Calendario oficial de matriculación vehicular de Ecuador (último dígito de placa => mes límite)
    'calendario_matriculacion_placa' => [
        1 => 2,  // Febrero
        2 => 3,  // Marzo
        3 => 4,  // Abril
        4 => 5,  // Mayo
        5 => 6,  // Junio
        6 => 7,  // Julio
        7 => 8,  // Agosto
        8 => 9,  // Septiembre
        9 => 10, // Octubre
        0 => 11, // Noviembre
    ],

    'meses_nombres' => [
        1 => 'Enero',
        2 => 'Febrero',
        3 => 'Marzo',
        4 => 'Abril',
        5 => 'Mayo',
        6 => 'Junio',
        7 => 'Julio',
        8 => 'Agosto',
        9 => 'Septiembre',
        10 => 'Octubre',
        11 => 'Noviembre',
        12 => 'Diciembre',
    ],

    // Reglas por nivel de severidad (fácilmente extensibles con nuevas condiciones)
    'reglas' => [
        /*
        |--------------------------------------------------------------------------
        | NIVEL ALTO (Prioridad máxima = 3)
        |--------------------------------------------------------------------------
        | Condiciones críticas que bloquean entrega o representan alto riesgo legal/comercial.
        | Puedes agregar aquí futuras reglas (ej. denuncia_fiscalia, discrepancias_criticas).
        */
        'alto' => [
            'pendiente_validacion_documentos' => true,
            'matricula_caducada' => true,
            'proceso_venta_sin_contrato' => true,
            'vendido_sin_contrato' => true,
            // 'denuncia_fiscalia' => false,
            // 'discrepancias_criticas' => false,
        ],

        /*
        |--------------------------------------------------------------------------
        | NIVEL MEDIO (Prioridad intermedia = 2)
        |--------------------------------------------------------------------------
        | Obligaciones económicas o de tránsito pendientes por regularizar.
        */
        'medio' => [
            'multas_pendientes' => true,
            'credito_vencido' => true,
            'saldo_pendiente_compra' => true,
        ],

        /*
        |--------------------------------------------------------------------------
        | NIVEL BAJO (Prioridad baja = 1)
        |--------------------------------------------------------------------------
        | Seguimientos operativos menores (llaves por retirar, RTV próxima/vencida,
        | faltantes documentales mientras el vehículo aún no está en proceso de venta).
        */
        'bajo' => [
            'llaves_pendientes_recepcion' => true,
            'rtv_vencida_o_proxima' => true,
            'documentos_menores_pendientes' => true,
        ],
    ],
];
