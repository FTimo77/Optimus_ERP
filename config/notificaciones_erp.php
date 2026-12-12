<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Canales activos globalmente para notificaciones del ERP
    |--------------------------------------------------------------------------
    | Por defecto solo 'database'. Para activar correo electrónico en el futuro,
    | definir NOTIFICACIONES_CANALES=database,mail en .env sin tocar controladores.
    */
    'canales_activos' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('NOTIFICACIONES_CANALES', 'database')),
    ))),

    /*
    |--------------------------------------------------------------------------
    | Catálogo de categorías / eventos del ERP
    |--------------------------------------------------------------------------
    */
    'categorias' => [
        'validacion_documental' => [
            'etiqueta' => 'Validación Documental',
            'icono' => '📄',
            'color' => 'indigo',
            'asunto_prefijo' => '[Validación Documental]',
            'enviar_correo' => true,
        ],
        'alistamiento_retiro' => [
            'etiqueta' => 'Alistamiento / Retiro',
            'icono' => '🔧',
            'color' => 'amber',
            'asunto_prefijo' => '[Alistamiento]',
            'enviar_correo' => true,
        ],
        'conductor_asignado' => [
            'etiqueta' => 'Traslado Conductor',
            'icono' => '🚚',
            'color' => 'violet',
            'asunto_prefijo' => '[Retiro Asignado]',
            'enviar_correo' => true,
        ],
        'bodega_recepcion' => [
            'etiqueta' => 'Bodega',
            'icono' => '📦',
            'color' => 'sky',
            'asunto_prefijo' => '[Bodega]',
            'enviar_correo' => true,
        ],
        'compras_faltantes' => [
            'etiqueta' => 'Compras / Faltantes',
            'icono' => '🛒',
            'color' => 'red',
            'asunto_prefijo' => '[Compras - Faltantes]',
            'enviar_correo' => true,
        ],
        'inventario_patio' => [
            'etiqueta' => 'Inventario / Patio',
            'icono' => '🏢',
            'color' => 'emerald',
            'asunto_prefijo' => '[Inventario / Patio]',
            'enviar_correo' => true,
        ],
        'matricula_caducada' => [
            'etiqueta' => 'Matrícula Caducada',
            'icono' => '🚨',
            'color' => 'red',
            'asunto_prefijo' => '[Alerta Matrícula]',
            'enviar_correo' => true,
        ],
        'credito_aprobacion' => [
            'etiqueta' => 'Crédito / Aprobación',
            'icono' => '💳',
            'color' => 'blue',
            'asunto_prefijo' => '[Crédito]',
            'enviar_correo' => true,
        ],
    ],
];
