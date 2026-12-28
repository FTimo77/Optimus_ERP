<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AlistamientoVehiculo extends Model
{
    public const CHECKLIST_BASE = [
        'revision_mecanica' => 'Revisión mecánica',
        'carroceria_pintura' => 'Carrocería y pintura',
        'limpieza_interior_exterior' => 'Limpieza interior y exterior',
        'llantas_frenos' => 'Llantas y frenos',
        'sistema_electrico_luces' => 'Sistema eléctrico y luces',
        'niveles_fluidos' => 'Niveles de fluidos',
    ];

    public const ESTADOS_LLANTA_EMERGENCIA = [
        'buen_estado' => 'Buen estado',
        'desgastada' => 'Desgastada / Media vida',
        'mal_estado' => 'En mal estado / Pinchada',
        'no_tiene' => 'No tiene / Faltante',
    ];

    public const NIVELES_COMBUSTIBLE = [
        'reserva' => 'Reserva',
        '1/4' => '1/4 de tanque',
        '1/2' => '1/2 tanque',
        '3/4' => '3/4 de tanque',
        'lleno' => 'Tanque lleno',
    ];

    public const NIVELES_COMBUSTIBLE_ALERTA = [
        'reserva',
        '1/4',
        'menos_1/2',
    ];

    protected $table = 'alistamientos_vehiculos';

    protected $primaryKey = 'id_alistamiento';

    protected $fillable = [
        'id_vehiculo',
        'validacion_documento_id',
        'placa_referencia',
        'user_id',
        'conductor_user_id',
        'lugar_retiro',
        'patio_destino_id',
        'fecha_planificada_retiro',
        'retiro_confirmado_en',
        'fecha_recepcion_fisica',
        'entregado_alistamiento_en',
        'estado',
        'ya_en_concesionario',
        'prioridad',
        'tipo_checklist',
        'checklist_verificacion',
        'checklist_sencillo',
        'checklist_completo',
        'inspeccion_etapa1',
        'requiere_lijado_externo',
        'orden_trabajo_interno',
        'tipo_pulido_externo',
        'etapa1_guardada_en',
        'cantidad_placas',
        'tipo_trabajo_placa',
        'piezas_esponja',
        'nivel_combustible',
        'alerta_combustible_enviada',
        'fotos_recepcion',
        'observaciones',
        'fecha_inicio',
        'fecha_finalizacion',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'checklist_verificacion' => 'array',
            'checklist_sencillo' => 'array',
            'checklist_completo' => 'array',
            'inspeccion_etapa1' => 'array',
            'requiere_lijado_externo' => 'boolean',
            'orden_trabajo_interno' => 'array',
            'fotos_recepcion' => 'array',
            'fecha_planificada_retiro' => 'datetime',
            'retiro_confirmado_en' => 'datetime',
            'fecha_recepcion_fisica' => 'datetime',
            'entregado_alistamiento_en' => 'datetime',
            'etapa1_guardada_en' => 'datetime',
            'ya_en_concesionario' => 'boolean',
            'cantidad_placas' => 'integer',
            'piezas_esponja' => 'integer',
            'alerta_combustible_enviada' => 'boolean',
            'fecha_inicio' => 'datetime',
            'fecha_finalizacion' => 'datetime',
        ];
    }

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class, 'id_vehiculo', 'id_vehiculo');
    }

    public function validacionDocumento(): BelongsTo
    {
        return $this->belongsTo(ValidacionDocumento::class, 'validacion_documento_id');
    }

    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function conductor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'conductor_user_id');
    }

    public function patioDestino(): BelongsTo
    {
        return $this->belongsTo(Patio::class, 'patio_destino_id', 'id_patio');
    }

    public function solicitudesCompra(): HasMany
    {
        return $this->hasMany(SolicitudCompraAlistamiento::class, 'id_alistamiento', 'id_alistamiento');
    }

    public static function requierePalancas(?string $tipoVehiculo, ?string $clase = null): bool
    {
        foreach ([$tipoVehiculo, $clase] as $valor) {
            if (! is_string($valor) || trim($valor) === '') {
                continue;
            }

            $normalizado = mb_strtolower(trim($valor), 'UTF-8');
            $sinTildes = str_replace(['á', 'é', 'í', 'ó', 'ú'], ['a', 'e', 'i', 'o', 'u'], $normalizado);

            if (str_contains($sinTildes, 'camioneta') || str_contains($sinTildes, 'camion')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{tiene_matricula: bool, tiene_rtv: bool, tiene_llaves: bool, cantidad_llaves_recibidas: int, observacion: string}
     */
    public static function checklistDocumentacionPorDefecto(): array
    {
        return [
            'tiene_matricula' => false,
            'tiene_rtv' => false,
            'tiene_llaves' => false,
            'cantidad_llaves_recibidas' => 1,
            'observacion' => '',
        ];
    }

    /**
    /**
     * Resuelve el estado del duplicado de llave y la cantidad real a partir de las 2 preguntas guiadas:
     * 1. ¿Recibió el duplicado de llave? (Sí -> >=2 llaves, 'recibido')
     * 2. Si no, ¿tiene segunda llave pendiente? (Sí -> 1 llave, 'pendiente_seguimiento'; No -> 1 llave, 'sin_duplicado')
     *
     * @param  array<string, mixed>  $entrada
     * @return array{
     *     tiene_llaves: bool,
     *     cantidad_llaves: int,
     *     recibio_duplicado: bool,
     *     tiene_segunda_llave: bool,
     *     estado_duplicado_llave: string,
     * }
     */
    public static function resolverEstadoDuplicadoLlave(array $entrada): array
    {
        $bool = static fn (mixed $v): bool => is_bool($v)
            ? $v
            : (filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false);

        $usaFlujoDuplicado = array_key_exists('recibio_duplicado', $entrada)
            || array_key_exists('tiene_segunda_llave', $entrada);

        if ($usaFlujoDuplicado) {
            $recibioDuplicado = $bool($entrada['recibio_duplicado'] ?? false);
            $tieneSegundaLlave = $bool($entrada['tiene_segunda_llave'] ?? false);
            $cantidadIngresada = isset($entrada['cantidad_llaves_recibidas'])
                ? (int) $entrada['cantidad_llaves_recibidas']
                : 1;

            if ($recibioDuplicado) {
                return [
                    'tiene_llaves' => true,
                    'cantidad_llaves' => max(2, min(10, $cantidadIngresada)),
                    'recibio_duplicado' => true,
                    'tiene_segunda_llave' => true,
                    'estado_duplicado_llave' => 'recibido',
                ];
            }

            if ($tieneSegundaLlave) {
                return [
                    'tiene_llaves' => true,
                    'cantidad_llaves' => 1,
                    'recibio_duplicado' => false,
                    'tiene_segunda_llave' => true,
                    'estado_duplicado_llave' => 'pendiente_seguimiento',
                ];
            }

            return [
                'tiene_llaves' => true,
                'cantidad_llaves' => 1,
                'recibio_duplicado' => false,
                'tiene_segunda_llave' => false,
                'estado_duplicado_llave' => 'sin_duplicado',
            ];
        }

        // Compatibilidad con payloads heredados (solo tiene_llaves + cantidad)
        $tieneLlaves = $bool($entrada['tiene_llaves'] ?? false);
        $cantidad = isset($entrada['cantidad_llaves_recibidas'])
            ? max(1, min(10, (int) $entrada['cantidad_llaves_recibidas']))
            : 1;
        $esDosOMas = $tieneLlaves && $cantidad >= 2;

        return [
            'tiene_llaves' => $tieneLlaves,
            'cantidad_llaves' => $tieneLlaves ? $cantidad : 0,
            'recibio_duplicado' => $esDosOMas,
            'tiene_segunda_llave' => $esDosOMas,
            'estado_duplicado_llave' => $esDosOMas ? 'recibido' : 'sin_duplicado',
        ];
    }

    /**
     * @param  array<string, mixed>  $entrada
     * @return array{
     *     tiene_matricula: bool,
     *     tiene_rtv: bool,
     *     tiene_llaves: bool,
     *     cantidad_llaves_recibidas: int,
     *     recibio_duplicado: bool,
     *     tiene_segunda_llave: bool,
     *     estado_duplicado_llave: string,
     *     observacion: string,
     * }
     */
    public static function normalizarChecklistDocumentacion(array $entrada): array
    {
        $bool = static fn (mixed $v): bool => is_bool($v)
            ? $v
            : (filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false);

        $llaves = self::resolverEstadoDuplicadoLlave($entrada);

        return [
            'tiene_matricula' => $bool($entrada['tiene_matricula'] ?? false),
            'tiene_rtv' => $bool($entrada['tiene_rtv'] ?? false),
            'tiene_llaves' => $llaves['tiene_llaves'],
            'cantidad_llaves_recibidas' => $llaves['cantidad_llaves'],
            'recibio_duplicado' => $llaves['recibio_duplicado'],
            'tiene_segunda_llave' => $llaves['tiene_segunda_llave'],
            'estado_duplicado_llave' => $llaves['estado_duplicado_llave'],
            'observacion' => is_string($entrada['observacion'] ?? null) ? trim($entrada['observacion']) : '',
        ];
    }

    public const TIPO_CHECKLIST_SIMPLIFICADO = 'simplificado';

    public const TIPO_CHECKLIST_COMPLETO = 'completo';

    /**
     * Determina si el conductor ejecutó el Checklist Completo o únicamente el Simplificado.
     *
     * @param  array<string, mixed>  $itemsCompleto
     */
    public static function determinarTipoChecklist(array $itemsCompleto, string $repuestosRequeridos = ''): string
    {
        $marcados = count(array_filter($itemsCompleto, static fn (mixed $valor): bool => (bool) $valor));

        if ($marcados > 0 || trim($repuestosRequeridos) !== '') {
            return self::TIPO_CHECKLIST_COMPLETO;
        }

        return self::TIPO_CHECKLIST_SIMPLIFICADO;
    }

    /**
     * @return array<string, mixed>
     */
    public static function checklistSencilloPorDefecto(bool $requierePalancas = false): array
    {
        return [
            'gata' => 'presente',
            'gata_observacion' => '',
            'llave_ruedas' => 'presente',
            'llave_ruedas_observacion' => '',
            'palancas' => $requierePalancas ? 'presente' : 'no_aplica',
            'palancas_observacion' => '',
            'tapacubos' => 'presente',
            'tapacubos_observacion' => '',
            'estado_llanta_emergencia' => 'buen_estado',
            'llanta_emergencia_observacion' => '',
            'todo_electrico_ok' => true,
            'fallos_electricos' => [],
            'fallos_electricos_detalle' => '',
            'todo_mecanico_ok' => true,
            'fallos_mecanicos' => [],
            'fallos_mecanicos_detalle' => '',
        ];
    }

    /**
     * @param  array<string, mixed>  $entrada
     * @return array<string, mixed>
     */
    public static function normalizarChecklistSencillo(array $entrada, bool $requierePalancas = false): array
    {
        $base = self::checklistSencilloPorDefecto($requierePalancas);

        $gata = in_array($entrada['gata'] ?? null, ['presente', 'faltante'], true)
            ? $entrada['gata']
            : $base['gata'];
        $llaveRuedas = in_array($entrada['llave_ruedas'] ?? null, ['presente', 'faltante'], true)
            ? $entrada['llave_ruedas']
            : $base['llave_ruedas'];
        $palancas = $requierePalancas
            ? (in_array($entrada['palancas'] ?? null, ['presente', 'faltante'], true) ? $entrada['palancas'] : 'presente')
            : 'no_aplica';
        $tapacubos = in_array($entrada['tapacubos'] ?? null, ['presente', 'faltante', 'no_aplica'], true)
            ? $entrada['tapacubos']
            : $base['tapacubos'];
        $llanta = array_key_exists((string) ($entrada['estado_llanta_emergencia'] ?? ''), self::ESTADOS_LLANTA_EMERGENCIA)
            ? (string) $entrada['estado_llanta_emergencia']
            : $base['estado_llanta_emergencia'];

        $todoElectricoOk = array_key_exists('todo_electrico_ok', $entrada)
            ? (is_bool($entrada['todo_electrico_ok'])
                ? $entrada['todo_electrico_ok']
                : (filter_var($entrada['todo_electrico_ok'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true))
            : true;

        $fallosLista = [];
        if (! $todoElectricoOk && is_array($entrada['fallos_electricos'] ?? null)) {
            foreach ($entrada['fallos_electricos'] as $fallo) {
                if (is_string($fallo) && trim($fallo) !== '') {
                    $fallosLista[] = trim($fallo);
                }
            }
            $fallosLista = array_values(array_unique($fallosLista));
        }

        $fallosDetalle = ! $todoElectricoOk && is_string($entrada['fallos_electricos_detalle'] ?? null)
            ? trim($entrada['fallos_electricos_detalle'])
            : '';

        $todoMecanicoOk = array_key_exists('todo_mecanico_ok', $entrada)
            ? (is_bool($entrada['todo_mecanico_ok'])
                ? $entrada['todo_mecanico_ok']
                : (filter_var($entrada['todo_mecanico_ok'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true))
            : true;

        $fallosMecanicosLista = [];
        if (! $todoMecanicoOk && is_array($entrada['fallos_mecanicos'] ?? null)) {
            foreach ($entrada['fallos_mecanicos'] as $fallo) {
                if (is_string($fallo) && trim($fallo) !== '') {
                    $fallosMecanicosLista[] = trim($fallo);
                }
            }
            $fallosMecanicosLista = array_values(array_unique($fallosMecanicosLista));
        }

        $fallosMecanicosDetalle = ! $todoMecanicoOk && is_string($entrada['fallos_mecanicos_detalle'] ?? null)
            ? trim($entrada['fallos_mecanicos_detalle'])
            : '';

        return [
            'gata' => $gata,
            'gata_observacion' => is_string($entrada['gata_observacion'] ?? null) ? trim($entrada['gata_observacion']) : '',
            'llave_ruedas' => $llaveRuedas,
            'llave_ruedas_observacion' => is_string($entrada['llave_ruedas_observacion'] ?? null) ? trim($entrada['llave_ruedas_observacion']) : '',
            'palancas' => $palancas,
            'palancas_observacion' => $requierePalancas && is_string($entrada['palancas_observacion'] ?? null) ? trim($entrada['palancas_observacion']) : '',
            'tapacubos' => $tapacubos,
            'tapacubos_observacion' => is_string($entrada['tapacubos_observacion'] ?? null) ? trim($entrada['tapacubos_observacion']) : '',
            'estado_llanta_emergencia' => $llanta,
            'llanta_emergencia_observacion' => is_string($entrada['llanta_emergencia_observacion'] ?? null) ? trim($entrada['llanta_emergencia_observacion']) : '',
            'todo_electrico_ok' => $todoElectricoOk,
            'fallos_electricos' => $fallosLista,
            'fallos_electricos_detalle' => $fallosDetalle,
            'todo_mecanico_ok' => $todoMecanicoOk,
            'fallos_mecanicos' => $fallosMecanicosLista,
            'fallos_mecanicos_detalle' => $fallosMecanicosDetalle,
        ];
    }

    /**
     * @param  array<string, mixed>  $sencillo
     * @param  array<string, mixed>  $completo
     * @return list<array{categoria: string, item: string, motivo: string, detalle: string}>
     */
    public static function extraerItemsFaltantesParaCompras(
        array $sencillo,
        array $completo = [],
        bool $requierePalancas = false,
    ): array {
        $items = [];

        if (($sencillo['gata'] ?? null) === 'faltante') {
            $items[] = [
                'categoria' => 'Checklist Sencillo',
                'item' => 'Gata hidráulica / mecánica',
                'motivo' => 'Faltante en recepción',
                'detalle' => (string) ($sencillo['gata_observacion'] ?? ''),
            ];
        }

        if (($sencillo['llave_ruedas'] ?? null) === 'faltante') {
            $items[] = [
                'categoria' => 'Checklist Sencillo',
                'item' => 'Llave de ruedas',
                'motivo' => 'Faltante en recepción',
                'detalle' => (string) ($sencillo['llave_ruedas_observacion'] ?? ''),
            ];
        }

        if ($requierePalancas && ($sencillo['palancas'] ?? null) === 'faltante') {
            $items[] = [
                'categoria' => 'Checklist Sencillo',
                'item' => 'Palancas (Camioneta / Camión)',
                'motivo' => 'Faltante en recepción',
                'detalle' => (string) ($sencillo['palancas_observacion'] ?? ''),
            ];
        }

        if (($sencillo['tapacubos'] ?? null) === 'faltante') {
            $items[] = [
                'categoria' => 'Checklist Sencillo',
                'item' => 'Tapacubos',
                'motivo' => 'Faltante en recepción',
                'detalle' => (string) ($sencillo['tapacubos_observacion'] ?? ''),
            ];
        }

        $estadoLlanta = (string) ($sencillo['estado_llanta_emergencia'] ?? 'buen_estado');
        if (in_array($estadoLlanta, ['mal_estado', 'no_tiene'], true)) {
            $items[] = [
                'categoria' => 'Checklist Sencillo',
                'item' => 'Llanta de emergencia',
                'motivo' => self::ESTADOS_LLANTA_EMERGENCIA[$estadoLlanta] ?? 'Requiere reemplazo',
                'detalle' => (string) ($sencillo['llanta_emergencia_observacion'] ?? ''),
            ];
        }

        if (($sencillo['todo_electrico_ok'] ?? true) === false) {
            $fallos = is_array($sencillo['fallos_electricos'] ?? null) ? $sencillo['fallos_electricos'] : [];
            $detalleTexto = trim((string) ($sencillo['fallos_electricos_detalle'] ?? ''));
            $partes = array_filter([
                $fallos !== [] ? implode(', ', $fallos) : null,
                $detalleTexto !== '' ? $detalleTexto : null,
            ]);

            $items[] = [
                'categoria' => 'Sistema Eléctrico',
                'item' => 'Repuestos / reparación eléctrica',
                'motivo' => 'Fallos eléctricos detectados en recepción',
                'detalle' => implode(' — ', $partes),
            ];
        }

        if (($sencillo['todo_mecanico_ok'] ?? true) === false) {
            $fallos = is_array($sencillo['fallos_mecanicos'] ?? null) ? $sencillo['fallos_mecanicos'] : [];
            $detalleTexto = trim((string) ($sencillo['fallos_mecanicos_detalle'] ?? ''));
            $partes = array_filter([
                $fallos !== [] ? implode(', ', $fallos) : null,
                $detalleTexto !== '' ? $detalleTexto : null,
            ]);

            $items[] = [
                'categoria' => 'Sistema Mecánico',
                'item' => 'Repuestos / reparación mecánica',
                'motivo' => 'Fallos mecánicos detectados en recepción',
                'detalle' => implode(' — ', $partes),
            ];
        }

        $repuestosCompleto = trim((string) ($completo['repuestos_requeridos'] ?? ''));
        if ($repuestosCompleto !== '') {
            $items[] = [
                'categoria' => 'Checklist Completo',
                'item' => 'Repuestos / insumos técnicos',
                'motivo' => 'Solicitado en inspección integral',
                'detalle' => $repuestosCompleto,
            ];
        }

        return $items;
    }

    /**
     * Extrae las herramientas/accesorios presentes reportados por el conductor
     * para generar la solicitud de recepción en Bodega.
     *
     * @param  array<string, mixed>  $sencillo
     * @return list<array{nombre: string, categoria: string, cantidad: int, estado_reportado: string, observacion: string}>
     */
    public static function extraerItemsPresentesParaBodega(
        array $sencillo,
        bool $requierePalancas = false,
    ): array {
        $items = [];

        if (($sencillo['gata'] ?? null) === 'presente') {
            $items[] = [
                'nombre' => 'Gata',
                'categoria' => 'Herramienta Vehicular',
                'cantidad' => 1,
                'estado_reportado' => 'Presente',
                'observacion' => (string) ($sencillo['gata_observacion'] ?? ''),
            ];
        }

        if (($sencillo['llave_ruedas'] ?? null) === 'presente') {
            $items[] = [
                'nombre' => 'Llave de ruedas',
                'categoria' => 'Herramienta Vehicular',
                'cantidad' => 1,
                'estado_reportado' => 'Presente',
                'observacion' => (string) ($sencillo['llave_ruedas_observacion'] ?? ''),
            ];
        }

        if ($requierePalancas && ($sencillo['palancas'] ?? null) === 'presente') {
            $items[] = [
                'nombre' => 'Palancas',
                'categoria' => 'Herramienta Vehicular',
                'cantidad' => 1,
                'estado_reportado' => 'Presente',
                'observacion' => (string) ($sencillo['palancas_observacion'] ?? ''),
            ];
        }

        if (($sencillo['tapacubos'] ?? null) === 'presente') {
            $items[] = [
                'nombre' => 'Tapacubos',
                'categoria' => 'Accesorio Vehicular',
                'cantidad' => 1,
                'estado_reportado' => 'Presente',
                'observacion' => (string) ($sencillo['tapacubos_observacion'] ?? ''),
            ];
        }

        $estadoLlanta = (string) ($sencillo['estado_llanta_emergencia'] ?? 'buen_estado');
        if ($estadoLlanta !== 'no_tiene') {
            $items[] = [
                'nombre' => 'Llanta de emergencia',
                'categoria' => 'Accesorio Vehicular',
                'cantidad' => 1,
                'estado_reportado' => self::ESTADOS_LLANTA_EMERGENCIA[$estadoLlanta] ?? 'Buen estado',
                'observacion' => (string) ($sencillo['llanta_emergencia_observacion'] ?? ''),
            ];
        }

        return $items;
    }

    /**
     * @return array<string, bool>
     */
    public function checklistNormalizado(): array
    {
        $guardado = is_array($this->checklist_verificacion) ? $this->checklist_verificacion : [];
        $resultado = [];

        foreach (array_keys(self::CHECKLIST_BASE) as $clave) {
            $resultado[$clave] = (bool) ($guardado[$clave] ?? false);
        }

        return $resultado;
    }
}
