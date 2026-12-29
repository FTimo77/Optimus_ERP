# Documentación Técnica — Módulo de Créditos, Amortización y Cobranzas (Optimus ERP)

Esta guía documenta la arquitectura normalizada de base de datos, modelos Eloquent, flujo operativo desde `/mis-ventas/{id}`, integración contable con Caja y reglas de seguridad para el almacenamiento privado de documentos del módulo de **Créditos, Amortización y Cobranzas**.

---

## 1. Diagrama Entidad-Relación (Esquema Normalizado)

```mermaid
erDiagram
    clientes ||--o{ ventas : "compra"
    clientes ||--o{ creditos : "deudor"
    clientes ||--o{ transacciones_cajas : "titular"
    vehiculos ||--o{ ventas : "objeto_venta"
    vehiculos ||--o{ creditos : "vehiculo_financiado"
    vehiculos ||--o{ transacciones_cajas : "vehiculo"
    ventas ||--o| creditos : "origina_credito"
    tasas_interes ||--o{ creditos : "plan_financiero"
    users ||--o{ creditos : "registra_o_aprueba"
    creditos ||--|{ cuotas_credito : "tabla_amortizacion"
    creditos ||--o{ pagos_credito : "abonos"
    cuotas_credito ||--o{ pagos_credito : "liquida"
    transacciones_cajas ||--o| pagos_credito : "asiento_contable"
    users ||--o{ pagos_credito : "cobra"
```

---

## 2. Estructura de Base de Datos

**Migración principal:** `database/migrations/2026_11_25_114500_create_creditos_amortizacion_cobranzas_schema.php`  
**Seeder de catálogo:** `database/seeders/TasaInteresSeeder.php` (registrado en `DatabaseSeeder.php`)

### 2.1 Llaves primarias reales de tablas existentes vinculadas
| Tabla existente | Llave primaria real | Tipo |
| :--- | :--- | :--- |
| `clientes` | `id_cliente` | `unsignedBigInteger` |
| `ventas` | `id_venta` | `unsignedBigInteger` |
| `vehiculos` | `id_vehiculo` | `varchar(20)` (placa normalizada) |
| `transacciones_cajas` | `id_transaccion` | `unsignedBigInteger` |
| `users` | `id` | `unsignedBigInteger` |

> **Ajustes de compatibilidad aplicados en la migración:**
> - `clientes`: `cedula` ampliada a `varchar(30)` (evita desbordamiento de `INT` en cédulas ecuatorianas de 10 dígitos), y `apellido`, `telefono`, `correo`, `direccion` configurados como `nullable`.
> - `transacciones_cajas`: `id_cliente` convertido a `nullable` y `monto` ampliado a `decimal(15, 2)` para soportar asientos de cobro inmediatos antes de emitir la constancia del comprador.

---

### 2.2 Tabla `tasas_interes` (Catálogo financiero)
Almacena los planes y tasas configurables del concesionario, diferenciando explícitamente la **Tasa Nominal Anual (TNA)** y la **Tasa Efectiva Anual (TEA)** conforme a la normativa financiera ecuatoriana (BCE).

| Columna | Tipo | Restricciones / Descripción |
| :--- | :--- | :--- |
| `id_tasa_interes` | `BIGINT UNSIGNED` | PK autoincremental |
| `nombre` | `VARCHAR(120)` | Nombre comercial del plan |
| `descripcion` | `VARCHAR(255)` | Nullable. Detalle del plan |
| `tasa_anual` | `DECIMAL(6,2)` | Tasa anual de compatibilidad (equivalente a `tasa_nominal_anual`) |
| `tasa_nominal_anual` | `DECIMAL(6,2)` | **TNA**: `tasa_mensual × 12` sin capitalización (default `0.00`) |
| `tasa_efectiva_anual` | `DECIMAL(6,2)` | **TEA**: `((1 + tasa_mensual/100)^12 - 1) × 100` con capitalización mensual (default `0.00`) |
| `tasa_mensual` | `DECIMAL(6,4)` | Porcentaje mensual (default `0.0000`) |
| `tasa_mora` | `DECIMAL(6,2)` | Porcentaje de mora (default `0.00`) |
| `plazo_minimo_meses` | `SMALLINT UNSIGNED` | Plazo mínimo permitido en meses |
| `plazo_maximo_meses` | `SMALLINT UNSIGNED` | Plazo máximo permitido en meses |
| `activo` | `BOOLEAN` | Estado activo/inactivo (default `true`) |
| `created_at` / `updated_at` | `TIMESTAMP` | Marcas de tiempo |

**Planes precargados (`TasaInteresSeeder`):**
- **Crédito Directo Corto Plazo (0% Interés):** `0.00%` mensual · TNA `0.00%` · TEA `0.00%` · Mora `3.00%` (1–6 meses).
- **Financiamiento Preferencial (> 6 meses):** `1.00%` mensual · TNA `12.00%` · TEA `12.68%` · Mora `4.00%` (7–36 meses).
- **Financiamiento Optimus Estándar (> 6 meses):** `1.30%` mensual · TNA `15.60%` · TEA `16.77%` · Mora `5.00%` (7–48 meses).

---

### 2.3 Tabla `creditos` (Cabecera del financiamiento)
Extiende la tabla `creditos` preservando compatibilidad total con los créditos de adquisición (`validacion_documento_id != null`, `id_venta = null`).

| Columna | Tipo | Restricciones / Descripción |
| :--- | :--- | :--- |
| `id_credito` | `BIGINT UNSIGNED` | PK autoincremental |
| `validacion_documento_id` | `BIGINT UNSIGNED` | Nullable, FK → `validacion_documentos.id` (`nullOnDelete`) |
| `id_cliente` | `BIGINT UNSIGNED` | Nullable, FK → `clientes.id_cliente` (`nullOnDelete`) |
| `id_venta` | `BIGINT UNSIGNED` | Nullable, FK → `ventas.id_venta` (`cascadeOnDelete`) |
| `id_vehiculo` | `VARCHAR(20)` | Nullable, FK → `vehiculos.id_vehiculo` (`nullOnDelete`) |
| `id_tasa_interes` | `BIGINT UNSIGNED` | Nullable, FK → `tasas_interes.id_tasa_interes` (`nullOnDelete`) |
| `user_id` | `BIGINT UNSIGNED` | Nullable, FK → `users.id` (`nullOnDelete`, quien registra/aprueba) |
| `monto_total` | `DECIMAL(15,2)` | Precio final de venta acordado |
| `monto_inicial` | `DECIMAL(15,2)` | Entrada / monto inicial (default `0.00`) |
| `monto_financiado` | `DECIMAL(15,2)` | `monto_total - monto_inicial` |
| `saldo_pendiente` | `DECIMAL(15,2)` | Saldo exigible restante de las cuotas |
| `numero_cuotas` | `SMALLINT UNSIGNED` | Total de cuotas pactadas |
| `fecha_inicio` | `DATE` | Fecha de apertura del crédito |
| `fecha_vencimiento` | `DATE` | Nullable (compatibilidad con créditos de compra) |
| `fecha_vencimiento_final` | `DATE` | Fecha de vencimiento de la última cuota |
| `ruta_pagare` | `VARCHAR(255)` | Nullable. Ruta en disco **privado** `local` al pagaré `.docx` |
| `estado` | `VARCHAR(40)` | `pendiente_aprobacion_credito`, `activo`, `en_mora`, `cancelado` |
| `observaciones` | `TEXT` | Nullable |
| `registrado_por` | `BIGINT UNSIGNED` | Nullable, FK → `users.id` (`nullOnDelete`) |

---

### 2.4 Tabla `cuotas_credito` (Tabla de amortización detallada)
| Columna | Tipo | Restricciones / Descripción |
| :--- | :--- | :--- |
| `id_cuota_credito` | `BIGINT UNSIGNED` | PK autoincremental |
| `id_credito` | `BIGINT UNSIGNED` | FK → `creditos.id_credito` (`onDelete('cascade')`) |
| `numero_cuota` | `SMALLINT UNSIGNED` | Número secuencial (`UNIQUE(id_credito, numero_cuota)`) |
| `fecha_vencimiento` | `DATE` | Fecha programada de pago |
| `monto_capital` | `DECIMAL(15,2)` | Porción de capital de la cuota |
| `monto_interes` | `DECIMAL(15,2)` | Porción de interés financiero |
| `monto_mora` | `DECIMAL(15,2)` | Recargo por mora (default `0.00`) |
| `valor_cuota` | `DECIMAL(15,2)` | Valor pactado de la cuota (`capital + interés`) |
| `monto_pagado` | `DECIMAL(15,2)` | Acumulado pagado de esta cuota |
| `fecha_pago_real` | `DATE` | Nullable. Fecha real del último pago aplicado |
| `estado` | `VARCHAR(30)` | `pendiente`, `parcial`, `pagada`, `vencida` |

---

### 2.5 Tabla `pagos_credito` (Cobranzas, comprobantes privados y vínculo con Caja)
| Columna | Tipo | Restricciones / Descripción |
| :--- | :--- | :--- |
| `id_pago_credito` | `BIGINT UNSIGNED` | PK autoincremental |
| `id_credito` | `BIGINT UNSIGNED` | FK → `creditos.id_credito` (`cascadeOnDelete`) |
| `id_cuota_credito` | `BIGINT UNSIGNED` | Nullable, FK → `cuotas_credito.id_cuota_credito` (`nullOnDelete`) |
| `id_transaccion_caja` | `BIGINT UNSIGNED` | Nullable, FK → `transacciones_cajas.id_transaccion` (`nullOnDelete`) |
| `user_id` | `BIGINT UNSIGNED` | Nullable, FK → `users.id` (`nullOnDelete`) |
| `monto_pagado` | `DECIMAL(15,2)` | Valor abonado |
| `metodo_pago` | `VARCHAR(30)` | `efectivo`, `transferencia`, `cheque`, `deposito` |
| `numero_referencia` | `VARCHAR(100)` | Nullable. Número de transferencia/cheque/depósito |
| `fecha_pago` | `DATE` | Fecha del abono |
| `ruta_comprobante` | `VARCHAR(255)` | Nullable. Ruta en disco **privado** `local` |
| `observaciones` | `TEXT` | Nullable |

---

## 3. Modelos Eloquent y Aislamiento con Inventario

| Modelo | Archivo | Relaciones principales |
| :--- | :--- | :--- |
| `TasaInteres` | `app/Models/TasaInteres.php` | `creditos()` |
| `Credito` | `app/Models/Credito.php` | `cliente()`, `venta()`, `vehiculo()`, `tasaInteres()`, `usuario()`, `registrador()`, `cuotas()`, `pagos()` |
| `CuotaCredito` | `app/Models/CuotaCredito.php` | `credito()`, `pagos()` |
| `PagoCredito` | `app/Models/PagoCredito.php` | `credito()`, `cuota()`, `transaccionCaja()`, `usuario()` |
| `Venta` | `app/Models/venta.php` | `credito()` (`hasOne` último crédito de la venta) |
| `Vehiculo` | `app/Models/vehiculo.php` | `credito()` (filtrado `whereNull('id_venta')` para compras), `creditoVenta()` (`whereNotNull('id_venta')`), `creditos()` |
| `Transacciones_caja` | `app/Models/transacciones_caja.php` | `vehiculo()`, `tipo_transaccion()`, `user()`, `metodo_pago()`, `cliente()` |

> **Aislamiento con Inventario:** `Vehiculo::credito()` y `MultasPagosVehiculoService` filtran explícitamente `whereNull('id_venta')`, evitando que un crédito comercial otorgado a un cliente se confunda con un crédito de adquisición del concesionario.

---

## 4. Flujo Funcional Integrado desde `/mis-ventas/{id}`

**Controlador:** `app/Http/Controllers/MisVentasController.php`  
**Vista principal:** `resources/js/Pages/MisVentas/Show.vue`

1. **Configuración del Crédito (`registrarFormaPago`)**
   - El vendedor define la **Entrada / Monto inicial** (con método y comprobante privado opcional), el **Plan / Tasa de interés** (`tasas_interes`) y la modalidad:
     - **Crédito abierto / personalizado:** agrega cuotas manuales (`+ Añadir cuota`) con monto y vencimiento hasta cubrir exactamente el `monto_financiado`.
     - **Crédito > 6 meses:** define una cuota mensual fija, un plazo mayor a 6 meses (`>= 7`) y la fecha del siguiente pago (`>= hoy`), proyectando mes a mes sin dividir automáticamente el total.
   - Dentro de `DB::transaction()` con `lockForUpdate()`, se crea la cabecera en `creditos` en estado **`pendiente_aprobacion_credito`**, se generan todas las filas en `cuotas_credito` con desglose de `monto_capital` y `monto_interes`, y se emite el **Pagaré y Tabla de Amortización (`.docx`)** en `Storage::disk('local')`.
   - Si existe entrada con comprobante, se registra también el ingreso en `pagos_ventas` y `transacciones_cajas`.

2. **Aprobación Obligatoria (`decidirCredito`)**
   - Ambas modalidades de crédito requieren autorización de un usuario con rol **Administrativo / Administración / Administrador** (Spatie Permissions).
   - **Al aprobar:** `creditos.estado` pasa a `'activo'`, el vehículo pasa a `Vendido` o `Reservado`, se regenera el pagaré privado con el estado aprobado y se habilita la emisión de la constancia y el registro de cobranzas.
   - **Al rechazar:** `creditos.estado` pasa a `'cancelado'` y se vuelve a habilitar el formulario de pago para que el vendedor configure una nueva opción.

3. **Sincronización de Cliente (`sincronizarClienteComprador`)**
   - Al generar la constancia con los datos de cédula del comprador, se crea o actualiza el registro en `clientes`, se enlaza `id_cliente` en `ventas` y `creditos`, y se actualiza el pagaré `.docx` con los datos reales del deudor.

4. **Cobranzas y Asiento Automático en Caja (`registrarPagoCredito`)**
   - Disponible cuando el crédito está en estado `activo` o `en_mora`.
   - Sube el comprobante obligatoriamente al disco privado `local`.
   - Dentro de `DB::transaction()` con `lockForUpdate()`:
     1. Crea el asiento contable en `transacciones_cajas` bajo el tipo **«Cobro de Cuota de Crédito»**.
     2. Registra el abono en `pagos_credito` vinculado a `id_transaccion_caja` y `id_cuota_credito`.
     3. Aplica el pago a la cuota seleccionada (y en cascada a las siguientes si hay excedente), actualizando `monto_pagado`, `fecha_pago_real` y `estado` (`parcial` / `pagada`).
     4. Recalcula `creditos.saldo_pendiente` y actualiza `creditos.estado` (`cancelado` si llega a `$0.00`, `en_mora` si existen cuotas vencidas sin saldar, o `activo`).

---

## 5. Seguridad, Almacenamiento Privado y Rutas Protegidas

Cumpliendo la regla global de seguridad del proyecto, **ningún pagaré ni comprobante se almacena en el disco `public`**:

- **Pagarés:** `storage/app/private/documentos/pagares/pagare_credito_{placa}_{id_credito}_{timestamp}.docx`
- **Comprobantes de cobranza:** `storage/app/private/ventas/{id_venta}/creditos/{id_credito}/pagos/...`
- Todas las transacciones limpian los archivos recién subidos en caso de `Throwable`.
- Todas las descargas pasan por rutas bajo `middleware(['auth'])` con verificación de acceso (`puedeAccederVenta`) y cabecera `'X-Content-Type-Options' => 'nosniff'`:

| Método | URI | Nombre de ruta | Acción |
| :--- | :--- | :--- | :--- |
| `PATCH` | `/mis-ventas/{venta}/decidir-credito` | `mis-ventas.credito.decidir` | Aprobar o rechazar solicitud de crédito |
| `POST` | `/mis-ventas/{venta}/credito/pagos` | `mis-ventas.credito.pagos.store` | Registrar cobro de cuota + asiento en Caja |
| `GET` | `/mis-ventas/{venta}/credito/pagare` | `mis-ventas.credito.pagare` | Descargar/ver pagaré y tabla de amortización privado |
| `GET` | `/mis-ventas/{venta}/credito/pagos/{pagoCredito}/comprobante` | `mis-ventas.credito.pagos.comprobante` | Descargar/ver comprobante privado de cobro |

---

## 6. Comandos de Despliegue Local (Laragon)

```bash
php artisan migrate
php artisan db:seed --class=TasaInteresSeeder
npm run build
```

---

## 7. Registro de Cambios Realizados por Agentes

### 2026-12-01 — Estado intermedio «Pendiente entrega documentación física» y vista simplificada de cierre en Mis Ventas
- **Resumen funcional:** Al finalizar los pasos operativos de una venta (pago/crédito aprobado y constancia generada), la venta y el vehículo transicionan primero al estado intermedio **`Pendiente entrega documentación física`** (`ventas.estado = 'pendiente_documentacion_fisica'` y `vehiculos.id_estado` → `'Pendiente entrega documentación física'`) en lugar de pasar directamente a `Vendido`. En este estado, `MisVentas/Show.vue` oculta los formularios operativos largos y muestra una vista simplificada de 2 bloques: (1) **Resumen Corto de la Venta** (vehículo, comprador, vendedor, fuente de venta, modalidad de pago, precio final y descargas rápidas) y (2) **Checklist de Entrega-Recepción de Documentación Física** (`POST /mis-ventas/{venta}/entrega-documentacion-fisica`). Al confirmar el checklist, se guarda el detalle en `ventas.entrega_documentacion_fisica`, se registra el asiento en el Kardex (`movimientos_vehiculos`) y tanto la venta como el vehículo pasan definitivamente a **`aprobada` / `Vendido`**.
- **Base de datos:**
  - Migración: `database/migrations/2026_12_01_140000_add_entrega_documentacion_fisica_to_ventas_table.php` (agrega columna JSON `entrega_documentacion_fisica` a `ventas` y asegura el registro `Pendiente entrega documentación física` en `estado_vehiculos`).
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_01_140000_add_entrega_documentacion_fisica_to_ventas_table.php` (nuevo)
  - `app/Models/Venta.php`
  - `app/Http/Controllers/MisVentasController.php` (`show`, `registrarPago`, `decidirCredito`, `generarConstancia`, `registrarEntregaDocumentacionFisica`)
  - `routes/web.php` (`mis-ventas.entrega-documentacion-fisica`)
  - `resources/js/Pages/MisVentas/Show.vue`
  - `resources/js/Pages/MisVentas/Index.vue`
  - `tests/Feature/VentaEntregaDocumentacionFisicaTest.php` (nuevo)
  - `documentacion.md`
- **Comandos requeridos en local:** `php artisan migrate` y `npm run build`.

### 2026-12-01 — Optimización integral de rendimiento del módulo de Inventario (Cero llamadas R2 en listado, índices BD y Lazy Loading Vue)
- **Resumen funcional:**
  1. **Eliminación de llamadas a Cloudflare R2 en el listado (`InventarioConsultaService.php`):** se eliminaron todas las llamadas `Storage::disk('r2')->exists(...)` (~15 por vehículo) y `Storage::disk('r2')->get(...)` (`contarHojasDocumento`) dentro del bucle de `/vehiculos/inventario`. La disponibilidad de matrícula, contratos y documentos del expediente se determina exclusivamente por las rutas no vacías en BD (`tieneRuta()`), reservando el acceso a R2 únicamente para descargas bajo demanda.
  2. **Eager Loading estricto sin JSON cifrados pesados:** se seleccionan columnas exactas en `Vehiculo::with([...])` y `ValidacionDocumento::query()->select([...])` para no cargar ni descifrar los 6 campos JSON cifrados de auditoría en cada carga; `sincronizarMultasDesdeAuditoria()` consulta `resumen_auditoria` únicamente para vehículos sin multas sincronizadas.
  3. **Índices de rendimiento en BD:** migración idempotente `2026_12_01_130000_add_performance_indexes_to_inventario_tables.php` agregando índices en `vehiculos`, `documentos_vehiculos`, `imagen_vehiculos`, `movimientos_vehiculos`, `creditos`, `cuotas_credito`, `multas_vehiculos`, `custodia_documentos_vehiculos` y `validacion_documentos` (verificando existencia previa con `Schema::getIndexes`).
  4. **Optimización Frontend (`Inventario.vue`):** carga diferida de `DetalleVehiculoModal.vue` mediante `defineAsyncComponent` (code-splitting del modal completo) y partición en una sola pasada `O(n)` para las pestañas administrativas.
- **Archivos creados o modificados:**
  - `app/Services/Inventario/InventarioConsultaService.php`
  - `database/migrations/2026_12_01_130000_add_performance_indexes_to_inventario_tables.php` (nuevo)
  - `resources/js/Pages/Vehiculos/Inventario.vue`
  - `tests/Feature/InventarioAlertasPrioridadTest.php`
  - `documentacion.md`
- **Comandos requeridos en local:** `php artisan migrate` y `npm run build`.

### 2026-12-01 — Control de acceso de Contrato de Compra para Vendedor (oculto en Inventario, habilitado en Mis Ventas)
- **Resumen funcional:** Se restringió el acceso y visibilidad del **Contrato de Compra** del vehículo para el rol exclusivo **`Vendedor`** en el módulo de **Inventario** (ocultando `contrato_archivo_url`, `contrato_2_archivo_url` y las entradas `contrato`/`contrato_2` del expediente documental, y bloqueando con HTTP `403` las descargas directas `vehiculos.contrato.descargar` y `vehiculos.documentos.descargar` para `contrato`/`contrato_2`). Una vez el vehículo pasa a **Mis Ventas**, el vendedor asignado sí dispone del botón **«Descargar contrato de compra»** en `MisVentas/Show.vue` respaldado por la ruta privada `GET /mis-ventas/{venta}/contrato-compra` (`mis-ventas.contrato-compra`) validada con `puedeAccederVenta()` y `X-Content-Type-Options: nosniff`.
- **Archivos creados o modificados:**
  - `app/Services/Inventario/InventarioConsultaService.php` (`puedeDescargarContratoEnInventario`, `adjuntarIndicadoresContrato`, `adjuntarExpedienteDocumental`)
  - `app/Http/Controllers/InventarioVehiculoController.php` (`descargarContrato`, `descargarDocumento`)
  - `app/Http/Controllers/MisVentasController.php` (`show`, `descargarContratoCompra`, `existeArchivoPrivado`)
  - `routes/web.php` (`mis-ventas.contrato-compra`)
  - `resources/js/Pages/MisVentas/Show.vue`
  - `tests/Feature/ContratoCompraAccesoVendedorTest.php` (nuevo)
  - `documentacion.md`
- **Comandos requeridos en local:** `npm run build`.

### 2026-12-01 — Autosolicitud y depuración del ciclo de Custodia de Documentos (`DetalleCustodiaDocumentos.vue` + `CustodiaDocumentosService`)
- **Resumen funcional:**
  1. **Autosolicitud (Yo solicito / Yo recibo):** Se incorporó la opción *«Autosolicitud (Yo mismo recibo la custodia)»* en `DetalleCustodiaDocumentos.vue` y el parámetro `es_autosolicitud` en `solicitarEntregaCustodia`. Al activarla, el usuario autenticado queda registrado como emisor y receptor, los ítems seleccionados pasan directamente a `recibido` en el patio destino (actualizando `vehiculos.id_patio` cuando corresponde) y se registra el asiento de trazabilidad en el Kardex (`movimientos_vehiculos`, tipo `Autosolicitud de Custodia`).
  2. **Corrección de falsos errores en el ciclo Solicitud → Recepción:** Se unificó el bloqueo de botones en `DetalleCustodiaDocumentos.vue` (`recepcionForm.processing || custodiaProcesandoId !== null`), se agregó la opción explícita `Cualquier receptor` en el desplegable de usuario receptor, se habilitó el rol `Administracion` / `Administrativo` junto a `Administrador` y receptor asignado para confirmar recepciones sin 403, se hizo idempotente `confirmarRecepcion` frente a doble clic accidental (evitando errores HTTP 409 falsos tras ya haberse guardado) y se garantizó el registro atómico en el Kardex dentro de `DB::transaction`.
- **Archivos creados o modificados:**
  - `resources/js/Components/Vehiculos/DetalleCustodiaDocumentos.vue`
  - `app/Http/Controllers/InventarioVehiculoController.php` (`solicitarEntregaCustodia`)
  - `app/Services/Inventario/CustodiaDocumentosService.php` (`solicitarEntrega`, `confirmarRecepcion`)
  - `tests/Feature/CustodiaDocumentosAutosolicitudTest.php` (nuevo)
  - `documentacion.md`
- **Comandos requeridos en local:** `npm run build`.

### 2026-12-01 — Niveles de Alerta Parametrizables (Alto/Medio/Bajo), Ordenamiento Automático y Pestañas Activos vs. Vendidos Limpios en Inventario
- **Resumen funcional:**
  1. **Configuración centralizada (`config/alertas_inventario.php`):** define pesos de prioridad (`alto: 3`, `medio: 2`, `bajo: 1`, `ninguno: 0`), estados de proceso de venta y vendidos, tipos de contrato exentos (`Firma directa`, `Propietario Optimus`), umbrales numéricos y reglas activables por nivel (`alto`: en proceso de venta o vendido sin contrato; `medio`: multas pendientes, crédito vencido o saldo de compra pendiente; `bajo`: llaves pendientes de recepción física, RTV vencida/próxima o faltantes documentales menores).
  2. **Evaluación y ordenamiento automático (`InventarioConsultaService.php`):** adjunta `nivel_alerta`, `prioridad_alerta`, `motivos_alerta` y `es_vendido` a cada vehículo y ordena automáticamente la tabla de **Alto → Medio → Bajo → Sin alerta** (y por registro más reciente dentro de cada nivel).
  3. **Dos secciones para Administración y Administrador (`Inventario.vue`):** pestañas con contador dinámico para **Inventario Activo / Con Pendientes** (no vendidos + vendidos con alertas) y **Vendidos (Sin Alertas / Cerrados)** (`es_vendido && nivel_alerta === 'ninguno'`), badge visual de prioridad con tooltip de motivos y filtro por nivel de alerta; la vista de `Vendedor` se mantiene intacta.
- **Archivos creados o modificados:**
  - `config/alertas_inventario.php` (nuevo)
  - `app/Services/Inventario/InventarioConsultaService.php` (`obtenerDatosDashboard`, `evaluarNivelAlerta`)
  - `resources/js/Composables/useInventarioVehiculos.js`
  - `resources/js/Pages/Vehiculos/Inventario.vue`
  - `tests/Feature/InventarioAlertasPrioridadTest.php` (nuevo)
  - `documentacion.md`
- **Comandos requeridos en local:** `npm run build`.

### 2026-12-01 — Transición directa al Historial de Aprobaciones para expedientes de categoría Empresa
- **Resumen funcional:** Se diferenció el cierre de expedientes en Validación de Documentos por categoría: para **`empresa`** (que no requiere generación de constancia), en cuanto el expediente está aprobado e ingresado al inventario con respaldo de pago (`estado_revision = 'aprobada'`), sale automáticamente de la bandeja activa y pasa al **Historial de Aprobaciones** (`tab=historial`), soportando ambos órdenes (aprobación → pago o pago previo → aprobación). El flujo de **`particular`** permanece intacto (requiere `ruta_contrato_generado` para pasar al historial).
- **Archivos modificados:**
  - `app/Http/Controllers/ValidacionDocumentosController.php` (`index`, `decidir`, `subirComprobante`, `registrarFormaPago`)
  - `resources/js/Composables/useValidacionFiltros.js` (`estadoVisualExpediente` no marca `pendiente_constancia` para `empresa`)
  - `resources/js/Pages/ValidacionDocumentos/Show.vue` (banner de cierre *Aprobado · En Historial de Aprobaciones* para `empresa`)
  - `tests/Feature/ValidacionEmpresaFlujoTest.php`
  - `documentacion.md`
- **Comandos requeridos en local:** `npm run build`.

### 2026-12-01 — Simplificación de recepción de llaves en Inventario (sin edición de confirmadas y oculto para Particular)
- **Resumen funcional:** En el módulo de Inventario se eliminó el formulario y la ruta obsoleta de edición de `cantidad_llaves_confirmadas` (ahora gestionada exclusivamente en Validación de Documentos). En `DetalleGestionLlaves.vue` se mantiene únicamente la confirmación de recepción física en empresa de las llaves ya declaradas por el proveedor (con registro en Kardex `movimientos_vehiculos`). Además, se ocultó por completo el módulo `DetalleGestionLlaves` en `DetalleVehiculoModal.vue` y se eliminó cualquier alerta de llaves pendientes en la columna **Llaves** de `Inventario.vue` para vehículos de categoría **`particular`** (aplicando exclusivamente a `empresa` y `nuevos`).
- **Archivos modificados:**
  - `resources/js/Components/Vehiculos/DetalleGestionLlaves.vue`
  - `resources/js/Components/Vehiculos/DetalleVehiculoModal.vue`
  - `resources/js/Pages/Vehiculos/Inventario.vue`
  - `app/Http/Controllers/InventarioVehiculoController.php` (eliminado `actualizarLlavesConfirmadas`, `cantidad_llaves_fisicas` opcional con respaldo en `confirmarRecepcionLlaves`)
  - `routes/web.php` (eliminada ruta `vehiculos.llaves.confirmadas.update`)
  - `documentacion.md`
- **Comandos requeridos en local:** `npm run build`.

### 2026-12-01 — Rediseño de `ValidacionDocumentos/Show.vue` para categoría Empresa (5 bloques, anti-tipeo de placa, RTV opcional y Llaves)
- **Resumen funcional:** Se reorganizó la vista `ValidacionDocumentos/Show.vue` específicamente para expedientes de categoría **`empresa`** en 5 bloques secuenciales (manteniendo intacto el flujo `particular`):
  1. **Bloque 1 — Datos Informativos de la Solicitud:** cabecera compacta con usuario creador (`name` y `email`), fecha/hora de subida, proveedor, lugar de retiro y placa ingresada inicialmente.
  2. **Bloque 2 — Auditoría IA (Matrícula y Validación Cruzada):** escáner IA de matrícula + detección automática de discrepancia entre la placa ingresada inicialmente y la placa leída en matrícula/AxisCloud (banner rojo crítico que bloquea la aprobación tanto en UI como en `decidir()`, con formulario rápido `PATCH /validacion-documentos/{id}/placa` para corregir errores de tipeo) y comparación de fecha RTV contra AxisCloud.
  3. **Bloque 3 — Gestión de Pagos e Ingreso a Inventario:** pagos (contado/cuotas/crédito), tipo de contrato fijo «Contrato de compra y venta» y decisión humana (sin CUV).
  4. **Bloque 4 — Documentación (Sin CUV, con RTV opcional):** oculta por completo CUV y cédula de vendedor; habilita subida de certificado RTV en almacenamiento privado (`POST /validacion-documentos/{id}/revision`) y, cuando no se sube archivo, muestra automáticamente `<input type="date">` para fecha manual de última revisión sincronizada con la auditoría.
  5. **Bloque 5 — Llaves Confirmadas por el Proveedor:** formulario dedicado (`PATCH /validacion-documentos/{id}/llaves`) para registrar `cantidad_llaves_confirmadas` y propagarlo a `vehiculos` al aprobar el ingreso (junto con `ruta_revision` hacia `documentos_vehiculos`).
- **Base de datos:**
  - Migración: `database/migrations/2026_12_01_100000_add_empresa_fields_to_validacion_documentos_table.php` (agrega `ruta_revision`, `fecha_ultima_revision_manual` y `cantidad_llaves_confirmadas` a `validacion_documentos` usando `Schema::hasColumn`).
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_01_100000_add_empresa_fields_to_validacion_documentos_table.php` (nuevo)
  - `app/Models/ValidacionDocumento.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php` (`show`, `decidir`, `crearVehiculoDesdeExpediente`, `descargarRevision`, `guardarRevision`, `actualizarLlaves`, `corregirPlaca`)
  - `routes/web.php` (`validacion-documentos.revision`, `revision.store`, `llaves.update`, `placa.update`)
  - `resources/js/Pages/ValidacionDocumentos/Show.vue`
  - `resources/js/Components/ValidacionDocumentos/DecisionHumanaCard.vue`
  - `resources/js/Components/ValidacionDocumentos/TablaDocumentacionCard.vue`
  - `tests/Feature/ValidacionEmpresaFlujoTest.php` (nuevo)
  - `documentacion.md`
- **Comandos requeridos en local:** `php artisan migrate` y `npm run build`.

### 2026-12-01 — Extensión de `CatalogoCombobox.vue` a los 6 campos de Ingreso (Marca, Tipo de Vehículo, Tipo de Servicio, Clase, Color y País)
- **Resumen funcional:** Se extendió el componente `CatalogoCombobox.vue` y el endpoint `POST /vehiculos/catalogos/rapido` para soportar los 6 catálogos de `Vehiculos/Ingreso.vue` (tanto en ingreso particular/manual, categoría empresa y bloque de campos pendientes de AxisCloud): **Marca** (`marca_vehiculos`), **Tipo de Vehículo** (`tipo_vehiculos`), **Tipo de Servicio** (`servicios`), **Clase** (`clase_vehiculos`), **Color** (`color_vehiculos`) y **País de Origen** (`paises`). Además, `AxisCloudService` ahora registra automáticamente en `tipo_vehiculos` y `servicios` los valores nuevos retornados por AxisCloud y devuelve ambas listas actualizadas en `catalogos`. Se agregó el seeder idempotente `TipoVehiculoYServicioSeeder` con valores estándar (`SEDAN`, `SUV`, `CAMIONETA`, `HATCHBACK`, `COUPE`, `FURGONETA`, `JEEP`, `STATION WAGON` y `USO PARTICULAR`, `USO PUBLICO`, `USO ESTATAL`, `USO COMERCIAL`).
- **Archivos creados o modificados:**
  - `database/seeders/TipoVehiculoYServicioSeeder.php` (nuevo)
  - `database/seeders/DatabaseSeeder.php`
  - `app/Http/Controllers/VehiculoIngresoController.php` (`create`, `crearCatalogoRapido`)
  - `app/Services/VehiculoIngreso/AxisCloudService.php` (`consultarPorPlaca`)
  - `app/Services/VehiculoIngreso/VehiculoIngresoService.php` (`resolverCatalogosRapidosDesdeTexto`)
  - `resources/js/Components/CatalogoCombobox.vue`
  - `resources/js/Pages/Vehiculos/Ingreso.vue`
  - `tests/Feature/CatalogoRapidoVehiculoTest.php`
  - `documentacion.md`
- **Comandos requeridos en local:** `php artisan db:seed --class=TipoVehiculoYServicioSeeder` y `npm run build`.

### 2026-12-01 — Combobox con búsqueda y creación al vuelo para Clase, Color y País en Ingreso de Vehículos (`CatalogoCombobox.vue`)
- **Resumen funcional:** Se reemplazaron los `<select>` estáticos de **Clase**, **Color** y **País de Origen** en `Vehiculos/Ingreso.vue` (aplicando a ingreso particular/manual, categoría empresa y bloque de campos pendientes de AxisCloud) por el componente reutilizable `CatalogoCombobox.vue`. Permite filtrar en vivo sin distinguir mayúsculas ni tildes, navegar con teclado (`↑`/`↓`/`Enter`/`Esc`), sincronizar automáticamente el texto cuando AxisCloud/OCR asigna los IDs y crear registros nuevos al vuelo (`+ Crear "<texto>"`) sin duplicar entradas existentes con diferente capitalización. Como respaldo adicional, `VehiculoIngresoService` resuelve también `nombre_clase_nuevo`, `nombre_color_nuevo` y `nombre_pais_nuevo` antes de validar `store()` si el usuario envió el formulario sin pulsar `+ Crear`.
- **Archivos creados o modificados:**
  - `resources/js/Components/CatalogoCombobox.vue` (nuevo)
  - `resources/js/Pages/Vehiculos/Ingreso.vue`
  - `app/Http/Controllers/VehiculoIngresoController.php` (`crearCatalogoRapido`)
  - `app/Services/VehiculoIngreso/VehiculoIngresoService.php` (`resolverCatalogosRapidosDesdeTexto`)
  - `routes/web.php` (`POST /vehiculos/catalogos/rapido` -> `vehiculos.catalogos.rapido`)
  - `tests/Feature/CatalogoRapidoVehiculoTest.php` (nuevo)
  - `documentacion.md`
- **Comandos requeridos en local:** `npm run build`.

### 2026-11-30 — Idempotencia segura en seeders (`firstOrCreate` sin sobrescritura en producción)
- **Resumen funcional:** Se auditaron todos los seeders en `database/seeders/` y se reemplazaron las operaciones `updateOrCreate` / `DB::table()->insert()/update()` por `firstOrCreate` para garantizar que ejecutar `php artisan db:seed --force` por accidente en producción nunca duplique registros, nunca restablezca la contraseña del administrador ni sobrescriba/desactive catálogos editados desde `/admin/catalogos`.
- **Archivos modificados:**
  - `database/seeders/RolesAndPermissionsSeeder.php` (`User::firstOrCreate` + `assignRole` condicional)
  - `database/seeders/TipoClienteSeeder.php` (`TipoCliente::firstOrCreate`)
  - `database/seeders/TipoContratoSeeder.php` (`TipoContrato::firstOrCreate`)
  - `database/seeders/TasaInteresSeeder.php` (`TasaInteres::firstOrCreate` sin desactivar otras tasas existentes)
  - `documentacion.md`

### 2026-11-29 — Módulo de Análisis y Estadísticas Comerciales y Financieras (`EstadisticasController` + `Estadisticas/Index.vue`)
- **Resumen funcional:** Se implementó el módulo `/estadisticas` (`estadisticas.index`) accesible desde la barra de navegación principal (`AuthenticatedLayout.vue`, escritorio y móvil) con filtros reactivos por rango de fechas (con presets *Este mes*, *Últimos 3 meses*, *Este año*, *Todo*), vendedor (`id_user`), fuente de venta (`id_fuente_venta`, incluyendo *Sin especificar*) y estado de venta (*Cerradas / Pagadas*, *En proceso / Reservas*, *Todas* excluyendo canceladas). Calcula en backend el costo total real (`costo_adquisicion + multas_pagadas`), facturación total, utilidad neta (`ingreso_venta - costo_total`) y margen porcentual, con gráficos interactivos en `chart.js` + `vue-chartjs` (rendimiento por vendedor, distribución por `fuente_venta` y evolución financiera mensual) y tabla de auditoría vehículo por vehículo con buscador rápido y badges de margen.
- **Seguridad y permisos:** Acceso permitido a roles `Administrador`, `Administracion`, `Contabilidad`, `Jefe de Patio` o permiso `ver reportes financieros`. Los campos confidenciales (`costo_adquisicion`, `gastos_acumulados`, `costo_total`, `ganancia_neta`, `margen_porcentaje`) se ocultan desde el backend (`null`) si el usuario no cuenta con permisos financieros (`Administrador`, `Administracion`, `Contabilidad` o `ver reportes financieros`).
- **Archivos creados o modificados:**
  - `app/Http/Controllers/EstadisticasController.php` (nuevo)
  - `routes/web.php` (`estadisticas.index`)
  - `resources/js/Layouts/AuthenticatedLayout.vue` (enlace **Estadísticas** en menú escritorio y responsive)
  - `resources/js/Pages/Estadisticas/Index.vue` (nuevo)
  - `package.json` / `package-lock.json` (`chart.js`, `vue-chartjs`)
  - `tests/Feature/EstadisticasTest.php` (nuevo)
  - `documentacion.md`
- **Comandos requeridos en local:** `npm install` y `npm run build`.

### 2026-11-29 — Puente remoto de auditoría vehicular en PC de oficina (`puente_auditoria.cjs` + `AuditoriaBridgeClient`)
- **Resumen funcional:** Para resolver el geobloqueo de portales estatales ecuatorianos desde servidores extranjeros (Render) sin contratar un proxy pago, se implementó un microservicio HTTP liviano en Node.js (`puente_auditoria.cjs`, sin dependencias npm adicionales) diseñado para ejecutarse en una PC de oficina en Ecuador y exponerse mediante Cloudflare Tunnel (`cloudflared`) autenticado con `Authorization: Bearer <AUDITORIA_REMOTE_TOKEN>`. Incluye validación estricta de placa/cédula, comparación en tiempo constante del token (`crypto.timingSafeEqual`), cola FIFO con límite de concurrencia (`AUDITORIA_BRIDGE_MAX_CONCURRENT`, por defecto 2) y endpoint de salud `GET /health`. En Laravel, `AuditoriaBridgeClient` redirige automáticamente `ejecutarAuditoriaCompleta` y `ejecutarConsultaAxis` al puente remoto cuando `AUDITORIA_REMOTE_URL` y `AUDITORIA_REMOTE_TOKEN` están configurados, manteniendo la ejecución local por defecto cuando están vacíos.
- **Archivos creados o modificados:**
  - `puente_auditoria.cjs` (nuevo)
  - `iniciar_puente_auditoria.bat` (nuevo)
  - `app/Services/VehiculoIngreso/AuditoriaBridgeClient.php` (nuevo)
  - `app/Http/Controllers/VehiculoIngresoController.php` (`ejecutarAuditoriaCompleta`, `ejecutarConsultaAxis`)
  - `app/Http/Controllers/ValidacionDocumentosController.php` (`ejecutarAuditoriaCompleta`)
  - `config/services.php` (`services.auditoria.*`)
  - `.env.example` (`AUDITORIA_REMOTE_URL`, `AUDITORIA_REMOTE_TOKEN`, `AUDITORIA_BRIDGE_PORT`)
  - `tests/Feature/AuditoriaBridgeClientTest.php` (nuevo)
  - `documentacion.md`
- **Variables de entorno en Render y PC de oficina:** Definir el mismo `AUDITORIA_REMOTE_TOKEN` en ambos lados y `AUDITORIA_REMOTE_URL=https://<tu-tunel>.trycloudflare.com` (o subdominio de Cloudflare Tunnel) en Render.

### 2026-11-29 — Migración completa y estandarización del almacenamiento permanente a Cloudflare R2 (`r2`)
- **Resumen funcional:** Se configuró `'default' => env('FILESYSTEM_DISK', 'r2')` y el disco `'r2'` (driver `s3`, `use_path_style_endpoint`, `throw => true`, `url`, `root`) en `config/filesystems.php`, y se migraron absolutamente todas las operaciones de subida, existencia, lectura, descarga y eliminación de archivos permanentes en controladores y servicios a `Storage::disk(config('filesystems.default', 'r2'))` (incluyendo Validación Documental, Ingreso, Inventario, Proveedores, Mis Ventas, Créditos, Pagarés y Constancias). Los documentos Word generados por `PhpWord` (`TemplateProcessor`) se escriben en `sys_get_temp_dir()`, se suben mediante `Storage::disk(...)->put()` y se eliminan con `@unlink` en `finally`. Las imágenes de inventario/ventas en driver `s3`/`r2` se entregan mediante `temporaryUrl(..., now()->addMinutes(30))`. Los archivos temporales de scripts Node (`storage_path('app/...')`) y las plantillas `.docx` base permanecen en disco local temporal.
- **Archivos modificados:**
  - `config/filesystems.php`
  - `.env.example`
  - `app/Http/Controllers/MisVentasController.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `app/Http/Controllers/ProveedorController.php`
  - `app/Services/ConstanciaVentaGeneratorService.php`
  - `app/Services/PagareGeneratorService.php`
  - `app/Services/Inventario/CustodiaDocumentosService.php`
  - `app/Services/Inventario/InventarioConsultaService.php`
  - `app/Services/Inventario/MultasPagosVehiculoService.php`
  - `app/Services/VehiculoIngreso/AuditoriaVehicularService.php`
  - `app/Services/VehiculoIngreso/VehiculoIngresoService.php`
  - `documentacion.md`
- **Comandos requeridos en local / despliegue:** Configurar `FILESYSTEM_DISK=r2` y variables `R2_*` en `.env` / Render y ejecutar `php artisan config:clear`.

### 2026-11-29 — Adaptación del motor de auditoría vehicular (`auditoria_completa.cjs`) para Linux / Docker / Render y soporte de proxy ecuatoriano (`AUDITORIA_PROXY_URL`)
- **Resumen funcional:** Se endureció el motor de auditoría en Node.js/Puppeteer para ejecutarse de forma estable en contenedores Linux con `/dev/shm` limitado (Render/Docker) y tolerar bloqueos WAF/geobloqueo de IPs extranjeras hacia portales de Ecuador:
  1. **Puppeteer en Linux/Docker (`auditoria_completa.cjs`):** Resolución automática de `PUPPETEER_EXECUTABLE_PATH` / `/usr/bin/chromium` en Linux (condicionando rutas de Windows solo a `process.platform === 'win32'`) y flags `--no-sandbox`, `--disable-setuid-sandbox`, `--disable-dev-shm-usage`, `--disable-gpu`, `--no-zygote`, `--disable-blink-features=AutomationControlled`.
  2. **Helper compartido (`scripts/auditoria/proxy_helper.cjs`):** Implementa `fetchConProxyOpcional` (túnel HTTP CONNECT nativo sin dependencias externas) y `abrirPaginaAislada` (`browser.createBrowserContext()` + `page.authenticate()` + cierre garantizado en `finally`) controlados por la variable de entorno opcional `AUDITORIA_PROXY_URL` (`http://usuario:password@host:puerto`).
  3. **Resiliencia y fallbacks:**
     - `propietario.cjs`: HTTP directo/proxy → fallback en pestaña aislada de Puppeteer → respaldo secundario desde SRI (`vehiculo.nombrePropietario`/`razonSocial`) o AMT (`propietario_detectado`) en `auditoria_completa.cjs`.
     - `fiscalia.cjs`: HTTP directo/proxy con captura real de `HTTP 403`/timeouts → fallback en contexto aislado con espera dinámica (`waitForFunction`, 15 s) y diagnóstico detallado en `error` y `motivo`.
     - `amt.cjs`: timeout ampliado a 18 s, detección explícita de `HTTP 403`/HTML WAF y errores de descifrado AES sin fallos silenciosos.
     - `sri.cjs`: ejecución en contexto aislado `BrowserContext` con cierre limpio en `finally`.
- **Archivos creados o modificados:**
  - `scripts/auditoria/proxy_helper.cjs` (nuevo)
  - `auditoria_completa.cjs`
  - `scripts/auditoria/propietario.cjs`
  - `scripts/auditoria/amt.cjs`
  - `scripts/auditoria/fiscalia.cjs`
  - `scripts/auditoria/sri.cjs`
  - `.env.example` (`AUDITORIA_PROXY_URL`)
  - `documentacion.md`
- **Variables de entorno opcionales en Render:** Definir `AUDITORIA_PROXY_URL=http://usuario:password@host:puerto` únicamente si los portales estatales bloquean la IP del contenedor.

### 2026-11-29 — Normalización de mayúsculas/minúsculas para compatibilidad total con Linux (PSR-4, Inertia y Git)
- **Resumen funcional:** Se corrigieron todas las discrepancias de mayúsculas y minúsculas entre el índice de Git, el autoloader PSR-4 de Composer y el resolvedor de páginas de Inertia/Vite para despliegue en servidores Linux (Docker / Render):
  1. Se renombraron mediante `git mv` los **22 modelos Eloquent** en `app/Models/` para que el nombre de archivo coincida carácter por carácter con el nombre de su clase (`Clase_Vehiculo.php`, `Cliente.php`, `Color_vehiculo.php`, `Documentos_vehiculo.php`, `Estado_vehiculo.php`, `Imagen_vehiculo.php`, `Inspeccion_detalle.php`, `Inspeccion_log.php`, `Item_inspeccion.php`, `Marca_vehiculo.php`, `Metodo_pago.php`, `Movimientos_vehiculo.php`, `Pais.php`, `Patio.php`, `Proveedor.php`, `Tipo_combustible.php`, `Tipo_movimiento.php`, `Tipo_transaccion.php`, `Transacciones_caja.php`, `Transmision.php`, `Vehiculo.php`, `Venta.php`).
  2. Se renombró mediante `git mv` el directorio `resources/js/Pages/vehiculos/` a `resources/js/Pages/Vehiculos/` (`Ingreso.vue` e `Inventario.vue`) para coincidir exactamente con `Inertia::render('Vehiculos/...')`.
  3. Se unificaron todos los `use App\Models\...` y referencias de clase en minúsculas en controladores y servicios (`MisVentasController`, `ValidacionDocumentosController`, `VehiculoIngresoController`, `AxisCloudService`, `VehiculoIngresoService`).
  4. Se restringió `PUPPETEER_CACHE_DIR` de Windows en `auditoria_completa.cjs` únicamente a `process.platform === 'win32'` y se habilitó el seguimiento en Git de `storage/app/plantillas/*.docx` en `storage/app/.gitignore`.
- **Archivos modificados / renombrados:**
  - 22 modelos en `app/Models/*.php` (`git mv`)
  - `resources/js/Pages/Vehiculos/Ingreso.vue` y `resources/js/Pages/Vehiculos/Inventario.vue` (`git mv`)
  - `app/Http/Controllers/MisVentasController.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `app/Http/Controllers/VehiculoIngresoController.php`
  - `app/Services/VehiculoIngreso/AxisCloudService.php`
  - `app/Services/VehiculoIngreso/VehiculoIngresoService.php`
  - `auditoria_completa.cjs`
  - `storage/app/.gitignore`
  - `documentacion.md`
- **Comandos requeridos para subir a producción:** `git add .`, `git commit -m "Fix Linux case sensitivity (PSR-4 & Inertia)"`, `git push`.

### 2026-11-29 — Catálogo `fuente_venta` en Mis Ventas y Panel de Administración de Catálogos Maestros
- **Resumen funcional:**
  1. Se creó el catálogo `fuente_venta` (con seeder `FuenteVentaSeeder`: Patio, Marketplace, Pauta de Instagram, Pauta de Facebook, Referido, Web / Redes Orgánicas, Otro) vinculado a `ventas.id_fuente_venta`. Al inicio de `MisVentas/Show.vue`, se incorporó el selector de **Origen de la Venta** con guardado inmediato (`PATCH /mis-ventas/{venta}/fuente-venta`) y registro automático en el Kardex (`movimientos_vehiculos`).
  2. Se implementó la sección **Configuración / Catálogos** (`/admin/catalogos`), visible y accesible exclusivamente para el rol **`Administrador`** (`middleware(['auth', 'role:Administrador'])`), permitiendo crear, editar y activar/desactivar registros de los 12 catálogos maestros (`fuente_venta`, `tipo_contrato`, `tipo_cliente`, `tasas_interes`, `patio`, `marca_vehiculo`, `clase_vehiculo`, `color_vehiculo`, `tipo_combustible`, `transmision`, `pais`, `estado_vehiculo`) sin eliminar físicamente registros referenciados por llaves foráneas.
- **Base de datos:**
  - Migración: `database/migrations/2026_11_29_140000_create_fuente_venta_and_add_activo_to_catalogs.php` (crea `fuente_venta`, agrega `ventas.id_fuente_venta` FK nullable y añade columna booleana `activo` a las 10 tablas catálogo que no la tenían).
  - Seeder: `database/seeders/FuenteVentaSeeder.php` (registrado en `DatabaseSeeder.php`).
- **Archivos creados o modificados:**
  - `database/migrations/2026_11_29_140000_create_fuente_venta_and_add_activo_to_catalogs.php` (nuevo)
  - `app/Models/FuenteVenta.php` (nuevo)
  - `app/Models/venta.php` (`id_fuente_venta`, relación `fuenteVenta()`)
  - `database/seeders/FuenteVentaSeeder.php` (nuevo)
  - `database/seeders/DatabaseSeeder.php`
  - `bootstrap/app.php` (alias de middleware Spatie `role`, `permission`, `role_or_permission`)
  - `app/Http/Controllers/MisVentasController.php` (`show`, `actualizarFuenteVenta`)
  - `app/Http/Controllers/AdminCatalogosController.php` (nuevo)
  - `routes/web.php` (`mis-ventas.fuente-venta.update`, grupo `admin.catalogos.*`)
  - `resources/js/Layouts/AuthenticatedLayout.vue` (enlace **Catálogos** solo para `Administrador`)
  - `resources/js/Pages/MisVentas/Show.vue` (selector inicial de Origen de la Venta)
  - `resources/js/Pages/Admin/Catalogos/Index.vue` (nuevo)
  - `documentacion.md`
- **Comandos requeridos en local:** `php artisan migrate`, `php artisan db:seed --class=FuenteVentaSeeder`, `npm run build`.

### 2026-11-26 — Reglas de categoría Empresa en Validación Documental e Inventario (`Contrato de compra y venta`)
- **Resumen funcional:** Para expedientes y vehículos de categoría **Empresa**:
  1. En `ValidacionDocumentos/Show.vue` (`TablaDocumentacionCard.vue`) y `ValidacionDocumentosController` (`escanearCedula`, `generarConstancia`), se deshabilitó/ocultó la subida de cédula del vendedor y la generación de constancia con el aviso *«Datos respaldados por el Proveedor registrado»*, eliminando el bloqueo de `pendiente_constancia`.
  2. En `DecisionHumanaCard.vue`, `VehiculoIngresoService::enviarEmpresaARevision` y `ValidacionDocumentosController` (`show`, `decidir`, `crearVehiculoDesdeExpediente`), se asigna y bloquea automáticamente el tipo de contrato **«Contrato de compra y venta»** (`requiere_documento = true`), propagándolo a `vehiculos` y `documentos_vehiculos`.
  3. En Inventario (`InventarioConsultaService::adjuntarIndicadoresContrato`, `InventarioVehiculoController::subirContrato` y `DetalleInformacionGeneral.vue`), todo vehículo `empresa` refleja **«Contrato de compra y venta»**, mantiene la alerta de documento pendiente hasta cargar el archivo en almacenamiento privado `local` y habilita directamente el formulario de subida del contrato.
- **Archivos modificados:**
  - `app/Services/VehiculoIngreso/VehiculoIngresoService.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `app/Services/Inventario/InventarioConsultaService.php`
  - `app/Http/Controllers/InventarioVehiculoController.php`
  - `resources/js/Pages/ValidacionDocumentos/Show.vue`
  - `resources/js/Components/ValidacionDocumentos/TablaDocumentacionCard.vue`
  - `resources/js/Components/ValidacionDocumentos/DecisionHumanaCard.vue`
  - `documentacion.md`
- **Comandos requeridos en local:** `npm run build`.

### 2026-11-26 — Gestión y Custodia Física de Llaves (Declaración del Proveedor vs. Posesión Física)
- **Resumen funcional:** Se separó en base de datos e interfaz la declaración comercial de llaves confirmadas por el proveedor (`cantidad_llaves_confirmadas`) de la custodia física real en posesión de la empresa (`llaves_en_posesion`, `cantidad_llaves_fisicas`, `fecha_recepcion_llaves`, `observacion_llaves`). En la columna **Llaves** de `Vehiculos/Inventario.vue`, los vehículos de categoría `empresa` y `nuevos` sin posesión física muestran alertas llamativas (`⚠️ Pendiente retirar llaves` / `⚠️ X conf. (Sin posesión)`), pasando a badge verde `🔑 En posesión (X)` una vez confirmada la recepción física. En `DetalleVehiculoModal.vue` (`DetalleGestionLlaves.vue`), se habilitó la sección **Gestión y Custodia de Llaves** con dos acciones directas: actualizar la cantidad de llaves confirmadas por el proveedor y confirmar la recepción física en la empresa con asiento automático en Kardex (`movimientos_vehiculos`).
- **Base de datos:**
  - Migración: `database/migrations/2026_11_26_183000_add_llaves_custody_fields_to_vehiculos_table.php` (agrega `cantidad_llaves_confirmadas`, `llaves_en_posesion`, `cantidad_llaves_fisicas`, `fecha_recepcion_llaves`, `observacion_llaves` a `vehiculos`).
- **Archivos creados o modificados:**
  - `database/migrations/2026_11_26_183000_add_llaves_custody_fields_to_vehiculos_table.php` (nuevo)
  - `app/Models/vehiculo.php`
  - `app/Http/Controllers/InventarioVehiculoController.php` (`actualizarLlavesConfirmadas`, `confirmarRecepcionLlaves`)
  - `app/Services/VehiculoIngreso/VehiculoIngresoService.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `routes/web.php` (`vehiculos.llaves.confirmadas.update`, `vehiculos.llaves.recibir`)
  - `resources/js/Pages/Vehiculos/Ingreso.vue` (campo `cantidad_llaves_confirmadas` en categoría Empresa)
  - `resources/js/Pages/Vehiculos/Inventario.vue` (alertas en columna Llaves)
  - `resources/js/Composables/useInventarioVehiculos.js` (`tieneAlertaLlaves`)
  - `resources/js/Components/Vehiculos/DetalleGestionLlaves.vue` (nuevo)
  - `resources/js/Components/Vehiculos/DetalleVehiculoModal.vue`
  - `documentacion.md`
- **Rutas y seguridad:** Nuevas rutas `PATCH /vehiculos/{vehiculo}/llaves/confirmadas` y `PATCH /vehiculos/{vehiculo}/llaves/recibir` protegidas bajo `middleware(['auth'])`, ejecutadas con `DB::transaction()` + `lockForUpdate()`.
- **Comandos requeridos en local:** `php artisan migrate`, `npm run build`.

### 2026-11-26 — Módulo de Gestión de Proveedores y ampliación de Ingreso categoría Empresa (`id_proveedor` y `lugar_retiro`)
- **Resumen funcional:** Se implementó el módulo completo de **Proveedores** accesible desde el navbar principal (`Proveedores/Index.vue`, CRUD con buscador por nombre/RUC/ciudad, filtro por tipo y carga de documentación legal privada: Cédula/RUC, Nombramiento/Contrato y Certificado Bancario). En el flujo de ingreso de vehículos categoría **Empresa** (`Vehiculos/Ingreso.vue`), se añadieron los campos obligatorios **Proveedor** (`id_proveedor`, con acceso directo a crear/gestionar proveedores) y **Lugar a retirar el vehículo** (`lugar_retiro`), persistiendo ambos en `vehiculos` y registrándolos en el Kardex (`movimientos_vehiculos`) tanto en ingreso directo como al aprobar expedientes en Validación Documental.
- **Base de datos:**
  - Migración: `database/migrations/2026_11_26_180000_expand_proveedores_and_add_lugar_retiro_to_vehiculos.php` (amplía `proveedores` con `tipo`, `ruc_cedula` único, `representante_legal`, `telefono`, `email`, `ciudad`, `ruta_cedula_ruc`, `ruta_nombramiento_contrato`, `ruta_certificado_bancario`, haciendo compatibles/opcionales columnas heredadas, y agrega `lugar_retiro` a `vehiculos`).
- **Archivos creados o modificados:**
  - `database/migrations/2026_11_26_180000_expand_proveedores_and_add_lugar_retiro_to_vehiculos.php` (nuevo)
  - `app/Models/proveedor.php` (`TIPOS`, `$fillable`, relación `vehiculos()`)
  - `app/Models/vehiculo.php` (`lugar_retiro` en `$fillable`)
  - `app/Http/Controllers/ProveedorController.php` (nuevo)
  - `app/Http/Controllers/VehiculoIngresoController.php` (prop `proveedores`)
  - `app/Services/VehiculoIngreso/VehiculoIngresoService.php` (validación y Kardex para `id_proveedor` y `lugar_retiro`)
  - `app/Http/Controllers/ValidacionDocumentosController.php` (validación de `lugar_retiro` y registro en Kardex con proveedor y lugar de retiro)
  - `routes/web.php` (`proveedores.index`, `proveedores.store`, `proveedores.update`, `proveedores.destroy`, `proveedores.documentos.descargar`)
  - `resources/js/Layouts/AuthenticatedLayout.vue` (enlace **Proveedores** en navbar escritorio y móvil)
  - `resources/js/Pages/Proveedores/Index.vue` (nuevo)
  - `resources/js/Pages/Vehiculos/Ingreso.vue` (selector de proveedor y campo `lugar_retiro` en categoría `empresa`)
  - `lang/es/validation.php` (mensajes de validación en español para duplicados y nuevos campos)
  - `documentacion.md`
- **Rutas, permisos y seguridad:** Todas las rutas `/proveedores` requieren `middleware(['auth'])` y roles `Administrador`, `Compras` o `Administracion`. Todos los documentos legales de proveedores se almacenan exclusivamente en el disco privado `local` (`storage/app/private/proveedores/...`) y se sirven únicamente vía `GET /proveedores/{proveedor}/documentos/{tipo}` con cabecera `X-Content-Type-Options: nosniff`.
- **Comandos requeridos en local:** `php artisan migrate`, `npm run build`.

### 2026-11-26 — Carga de Matrícula y RTV faltantes desde Inventario (`DetalleExpedienteDocumental.vue`)
- **Resumen funcional:** Se habilitó en el expediente documental del Inventario (`Vehiculos/Inventario.vue` → `DetalleExpedienteDocumental.vue`) la carga directa de **Matrícula** y **Revisión (RTV / Inspección)** para cualquier vehículo del inventario cuando alguno de estos documentos aún no esté subido. La carga de **Factura** se mantiene exclusiva para vehículos `Nuevos`.
- **Archivos modificados:**
  - `app/Services/Inventario/CustodiaDocumentosService.php` (`subirDocumentoVehiculoNuevo`)
  - `app/Http/Controllers/InventarioVehiculoController.php` (`subirDocumentoVehiculoNuevo`)
  - `resources/js/Components/Vehiculos/DetalleExpedienteDocumental.vue`
  - `documentacion.md`
- **Seguridad:** Los archivos se almacenan exclusivamente en el disco privado `local` (`documentos/vehiculos/{placa}/{tipo}`) y se sirven únicamente mediante la ruta protegida `vehiculos.documentos.descargar` bajo `middleware(['auth'])`.
- **Comandos requeridos en local:** `npm run build`.

### 2026-11-26 — Reversión de migración de almacenamiento a `config('filesystems.default')` / `r2`
- **Resumen funcional:** Se revirtieron los cambios de almacenamiento en los controladores y servicios PHP para restaurar el uso directo de los discos `'local'` (documentos confidenciales privados) y `'public'` (fotografías comerciales de vehículos), manteniendo intactos `Dockerfile`, `.dockerignore`, `config/filesystems.php` y `composer.json`.
- **Archivos revertidos:**
  - `app/Http/Controllers/MisVentasController.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `app/Services/ConstanciaVentaGeneratorService.php`
  - `app/Services/PagareGeneratorService.php`
  - `app/Services/Inventario/CustodiaDocumentosService.php`
  - `app/Services/Inventario/InventarioConsultaService.php`
  - `app/Services/Inventario/MultasPagosVehiculoService.php`
  - `app/Services/VehiculoIngreso/AuditoriaVehicularService.php`
  - `app/Services/VehiculoIngreso/VehiculoIngresoService.php`

### 2026-11-26 — Contenedorización para despliegue (`Dockerfile` y `.dockerignore`)
- **Resumen funcional:** Se creó un `Dockerfile` unificado basado en `php:8.3-apache` para que el servidor de despliegue instale en una sola imagen PHP 8.3 (con extensiones `pdo_mysql`, `zip`, `gd`, `intl`, `mbstring`, `xml`, `exif`, `pcntl`, `bcmath`, `opcache`), Composer 2, Node.js 22 LTS, Chromium del sistema con sus librerías gráficas (`PUPPETEER_SKIP_CHROMIUM_DOWNLOAD=true`, `PUPPETEER_EXECUTABLE_PATH=/usr/bin/chromium`), compile el frontend con Vite (`npm run build`) y soporte puerto dinámico `${PORT:-80}` en Apache. Se acompañó con `.dockerignore` excluyendo `.env`, `vendor/`, `node_modules/` y logs sin excluir `storage/app/plantillas/`.
- **Archivos creados o modificados:**
  - `Dockerfile` (nuevo)
  - `.dockerignore` (nuevo)
  - `documentacion.md`
- **Comandos requeridos en despliegue:** Configurar variables de entorno en el servidor (`APP_KEY`, `APP_URL`, `DB_*`, `FILESYSTEM_DISK=r2`, `R2_*`, `GEMINI_API_KEY`) y ejecutar `php artisan migrate --force` según corresponda.

### 2026-11-26 — Migración de almacenamiento permanente de documentos y fotos a disco configurable (`config('filesystems.default')` / Cloudflare `r2`)
- **Resumen funcional:** Se reemplazaron todas las referencias fijas a los discos `'local'` y `'public'` para documentos permanentes (matrículas, CUV, cédulas, contratos, constancias, pagarés, comprobantes de pago/abonos/multas) y fotografías comerciales de vehículos por `config('filesystems.default')` (configurado a `'r2'` vía `FILESYSTEM_DISK=r2` en `.env`). Los archivos temporales de 1 segundo usados por los scripts Node (`auditoria_completa.cjs`, `consultar_axis.cjs`, `escanear_gemini.cjs`) y la compilación temporal de plantillas Word (`PhpWord`) permanecen en `storage_path('app/...')` local y se eliminan inmediatamente en `finally`. Para el driver `s3`/`r2`, la generación de Word sube el `.docx` mediante `Storage::disk(...)->put()` (evitando `->path()` local) y las fotos comerciales se entregan mediante `temporaryUrl()` firmada (2 horas) sin requerir bucket público.
- **Archivos modificados:**
  - `app/Http/Controllers/MisVentasController.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `app/Services/ConstanciaVentaGeneratorService.php`
  - `app/Services/PagareGeneratorService.php`
  - `app/Services/Inventario/CustodiaDocumentosService.php`
  - `app/Services/Inventario/InventarioConsultaService.php`
  - `app/Services/Inventario/MultasPagosVehiculoService.php`
  - `app/Services/VehiculoIngreso/AuditoriaVehicularService.php`
  - `app/Services/VehiculoIngreso/VehiculoIngresoService.php`
  - `documentacion.md`
- **Comandos requeridos en local:** Verificar `FILESYSTEM_DISK=r2` y credenciales `R2_*` en `.env`, y ejecutar `php artisan config:clear`.

### 2026-11-26 — Corrección de cierre de sesiones y control de concurrencia local en `scripts/auditoria/cte.cjs`
- **Resumen funcional:** Se corrigió la fuga de sesiones activas en `scripts/auditoria/cte.cjs`: se eliminó el caché incompleto `cte_session.json` (que omitía las cookies de `/AutoServicioConsultaInfracciones` y dejaba sesiones abiertas tras consultas exitosas), se añadió el cierre explícito de sesión en `finally` (`salir.jsp` + limpieza de cookies de la instancia), se agregó un cerrojo local (`cte_consulta.lock`) para evitar consultas simultáneas desde el ERP y una ventana de enfriamiento (`cte_cooldown.json`) cuando el portal reporta límite de sesiones activas, marcando `requiere_revision_manual: true` sin intentar evadir controles ni desafíos anti-bot.
- **Archivos modificados:**
  - `scripts/auditoria/cte.cjs`
  - `documentacion.md`

### 2026-11-26 — Reubicación de captura de Cliente Vendedor desde `Ingreso.vue` a `ValidacionDocumentos/Show.vue` (`GenerarConstanciaModal.vue`)
- **Resumen funcional:** Se eliminó el bloque de solicitud de datos del cliente vendedor en `Vehiculos/Ingreso.vue` y se trasladó al modal **Generar Constancia** de `ValidacionDocumentos/Show.vue` (`GenerarConstanciaModal.vue`). Al generar la constancia de compra, se solicitan cédula/RUC (con búsqueda/autocompletado automático en `clientes`), nombre completo, teléfono y dirección; al confirmar, `ValidacionDocumentosController::generarConstancia()` sincroniza al cliente con rol `Vendedor` (o `Ambos` si ya era `Comprador`) y actualiza `vehiculos.id_cliente_vendedor`.
- **Archivos modificados:**
  - `resources/js/Pages/Vehiculos/Ingreso.vue`
  - `resources/js/Components/ValidacionDocumentos/GenerarConstanciaModal.vue`
  - `app/Http/Controllers/ValidacionDocumentosController.php` (`generarConstancia`)
  - `documentacion.md`
- **Comandos requeridos en local:** `npm run build`.

### 2026-11-26 — Seeder de Catálogos `tipo_combustibles` y `transmisiones` (`CombustibleYTransmisionSeeder`)
- **Resumen funcional:** Se creó el seeder idempotente `CombustibleYTransmisionSeeder` para poblar los catálogos `tipo_combustibles` (`Gasolina`, `Diésel`, `Híbrido`, `Híbrido Enchufable`, `Eléctrico`, `GLP (Gas)`) y `transmisiones` (`Manual`, `Automática`, `CVT (Variable Continua)`, `Tiptronic / Secuencial`, `Doble Embrague (DCT)`), registrado en `DatabaseSeeder` junto a `TipoClienteSeeder`.
- **Archivos creados o modificados:**
  - `database/seeders/CombustibleYTransmisionSeeder.php` (nuevo)
  - `database/seeders/DatabaseSeeder.php`
- **Comandos requeridos en local:** `php artisan db:seed` (o `php artisan db:seed --class=CombustibleYTransmisionSeeder`).

### 2026-11-25 — Módulo completo de Generación Automática de Constancias de Compra-Venta (4 Modelos `.docx`)
- **Resumen funcional:** Se implementó el generador automático de constancias de venta en `ConstanciaVentaGeneratorService` conectado con las 4 plantillas oficiales en `storage/app/plantillas/` mediante matriz 2×2 (`tipo_contrato` del vehículo × modalidad de pago):
  - `PROPIO` (`Doble contrato`, `Contrato directo`, `Propietario`, fallback) + `CONTADO` → `Contado_propio.docx`
  - `PROPIO` + `CREDITO` → `Credito-Propio.docx`
  - `PODER` (`Poder`, `Contrato de mandato`, `Firma directa`) + `CONTADO` → `Contado_poder.docx`
  - `PODER` + `CREDITO` → `credito_poder.docx`
  Incluye limpieza automática de XML (desfragmentación de `<w:r>`/`<w:proofErr>`, inserción/normalización de `${/bloque_pagos}` antes de `CUARTA`, eliminación de `QUINIENTOS ` residual en `Contado_poder.docx`, normalización de `${telefono cliente}` y reemplazo dinámico de `, soltero,` por el `estado_civil` del comprador), clonación dinámica de `${bloque_pagos}` leyendo las cuotas unificadas (`cuotas_credito`) tanto para contado como para crédito, y validación bajo demanda de campos faltantes (incluyendo propietario anterior obligatorio en modelos `PODER`, guardándolo en `clientes` y enlazándolo a `vehiculos.id_cliente_vendedor`).
- **Base de datos:** Sin nuevas migraciones; consume `ventas`, `vehiculos`, `tipo_contrato`, `clientes`, `tipo_cliente`, `creditos`, `cuotas_credito` y `pagos_credito`.
- **Archivos creados o modificados:**
  - `app/Services/ConstanciaVentaGeneratorService.php`
  - `app/Http/Controllers/MisVentasController.php` (`show`, `registrarFormaPago`, `generarConstancia`)
  - `config/app.php` (`banco_concesionario`, `cuenta_bancaria_concesionario`, `titular_cuenta_concesionario`)
  - `resources/js/Pages/MisVentas/Show.vue` (matriz visual en Paso 3, método/referencia en pagos de contado y captura bajo demanda de teléfono y propietario anterior en modelos `PODER`)
  - `tests/Feature/ConstanciaVentaGeneratorTest.php` (nuevo)
  - `documentacion.md`
- **Rutas, permisos y seguridad:** Las constancias generadas se guardan **exclusivamente** en el disco privado `local` (`storage/app/private/ventas/{id_venta}/constancias/constancia_{categoria}_{modalidad}_{placa}_{timestamp}.docx`), eliminando el archivo previo al regenerar y sirviéndose únicamente bajo `GET /mis-ventas/{venta}/constancia` con `middleware(['auth'])`, validación de acceso a la venta y cabecera `X-Content-Type-Options: nosniff`.
- **Comandos requeridos en local:** `npm run build` (y opcionalmente `php artisan test --filter=ConstanciaVentaGeneratorTest`).

### 2026-11-25 — Catálogo `tipo_cliente` y relación `vehiculos.id_cliente_vendedor` con `clientes`
- **Resumen funcional:** Se unificaron los vendedores de vehículos al concesionario dentro de la tabla `clientes` clasificados mediante el nuevo catálogo `tipo_cliente` (`Comprador`, `Vendedor`, `Ambos`), vinculando directamente cada vehículo mediante `vehiculos.id_cliente_vendedor`. Al registrar un vehículo en Compras (`Ingreso.vue`) o al aprobarlo desde Validación Documental, si la cédula no existe en `clientes` se crea como `Vendedor`, y si ya existía como `Comprador` pasa automáticamente a `Ambos` (y viceversa en `MisVentasController`), dejando constancia en el Kardex (`movimientos_vehiculos`).
- **Base de datos:**
  - Migración: `database/migrations/2026_11_25_180000_create_tipo_cliente_and_link_vehiculos_vendedor.php` (crea `tipo_cliente`, inserta `Comprador`/`Vendedor`/`Ambos`, agrega `clientes.id_tipo_cliente` con *backfill* a `Comprador`, y agrega `vehiculos.id_cliente_vendedor` FK a `clientes.id_cliente`).
  - Seeder: `database/seeders/TipoClienteSeeder.php`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_11_25_180000_create_tipo_cliente_and_link_vehiculos_vendedor.php` (nuevo)
  - `database/seeders/TipoClienteSeeder.php` (nuevo)
  - `app/Models/TipoCliente.php` (nuevo)
  - `app/Models/Cliente.php` (`tipoCliente()`, `vehiculosVendidos()`, `sincronizarConRol()`)
  - `app/Models/vehiculo.php` (`id_cliente_vendedor`, `clienteVendedor()`)
  - `app/Http/Controllers/VehiculoIngresoController.php` (`buscarClientePorCedula`)
  - `app/Services/VehiculoIngreso/VehiculoIngresoService.php` (persistencia de cliente vendedor y asiento Kardex)
  - `app/Http/Controllers/ValidacionDocumentosController.php` (persistencia de cliente vendedor al aprobar y asiento Kardex)
  - `app/Http/Controllers/MisVentasController.php` (`sincronizarClienteComprador` con promoción automática a `Ambos`, eager loading de `vehiculo.clienteVendedor.tipoCliente`)
  - `app/Services/Inventario/InventarioConsultaService.php` (carga `clienteVendedor.tipoCliente` con ocultamiento a roles sin permisos financieros)
  - `app/Services/ConstanciaVentaGeneratorService.php` (eager loading de `vehiculo.clienteVendedor.tipoCliente` y variables `${vendedor_vehiculo_nombre}` / `${vendedor_vehiculo_cedula}`)
  - `routes/web.php` (`GET /vehiculos/clientes/buscar` → `vehiculos.clientes.buscar`)
  - `resources/js/Pages/Vehiculos/Ingreso.vue` (sección Cliente Vendedor con autocompletado por cédula)
  - `resources/js/Components/Vehiculos/DetalleVehiculoModal.vue` (tarjeta Cliente Vendedor restringida por `puedeVerDatosFinancieros`)
- **Rutas, permisos y seguridad:** Nueva ruta `GET /vehiculos/clientes/buscar` protegida bajo `middleware(['auth'])`. En Inventario (`InventarioConsultaService` y `DetalleVehiculoModal.vue`), los datos del cliente vendedor se ocultan automáticamente a roles sin `puedeVerDatosFinancieros`.
- **Comandos requeridos en local:** `php artisan migrate`, `php artisan db:seed --class=TipoClienteSeeder`, `npm run build`.

### 2026-11-25 — Unificación de pagos de Contado (y abonos múltiples) en `cuotas_credito`, `pagos_credito` y `transacciones_cajas`
- **Resumen funcional:** Se unificó el registro de pagos para ventas de **contado** (pago único por 100% o múltiples comprobantes/abonos) dentro de `cuotas_credito` (`monto_capital = monto`, `monto_interes = 0`, `monto_mora = 0`, `valor_cuota = monto`, `monto_pagado = monto`, `fecha_pago_real`, `estado = 'pagada'`), `pagos_credito` (vinculado a `id_cuota_credito` y `id_transaccion_caja`) y `transacciones_cajas`, mediante una cabecera consistente en `creditos` con `modalidad = 'contado'` (o `'cuotas'`), `monto_financiado = 0`, `saldo_pendiente = 0`, `estado = 'pagado'` y `ruta_pagare = null`. No dispara aprobación de crédito ni generación de Pagaré, y permite a `ConstanciaVentaGeneratorService::obtenerCuotasVenta()` leer los pagos sin distinción de modalidad.
- **Base de datos:**
  - Migración: `database/migrations/2026_11_25_174500_unify_cuotas_credito_for_contado_sales.php` (agrega `modalidad` a `creditos` e `id_venta` con FK a `ventas` en `cuotas_credito`, incluyendo backfill de registros existentes).
- **Archivos creados o modificados:**
  - `database/migrations/2026_11_25_174500_unify_cuotas_credito_for_contado_sales.php` (nuevo)
  - `app/Models/Credito.php` (`modalidad`)
  - `app/Models/CuotaCredito.php` (`id_venta`, relación `venta()`)
  - `app/Models/Venta.php` (relación `cuotasCredito()`)
  - `app/Services/ConstanciaVentaGeneratorService.php` (`obtenerCuotasVenta()`)
  - `app/Http/Controllers/MisVentasController.php` (`show`, `registrarFormaPago`, `registrarAbonoCuota`, `persistirPagosContadoEnCuotasCredito`, `agregarAbonoContadoEnCuotasCredito`, guardas de no-pagaré en `escanearCedula` / `actualizarDatosComprador` / `generarConstancia` / `sincronizarEstadosMoraCredito`)
  - `resources/js/Pages/MisVentas/Show.vue` (soporte multi-comprobante en Contado y renderizado unificado desde `cuotas_credito` con descarga privada)
  - `tests/Feature/VentaContadoCuotasCreditoTest.php` (nuevo)
- **Rutas, permisos y seguridad:** Todos los comprobantes de contado se almacenan exclusivamente en el disco privado `local` (`storage/app/private/ventas/{id_venta}/pagos/...`) y se descargan únicamente a través de la ruta protegida `mis-ventas.credito.pagos.comprobante` bajo `middleware(['auth'])`.
- **Comandos requeridos en local:** `php artisan migrate`, `npm run build`.

### 2026-11-25 — Reestructuración del flujo de Mis Ventas (3 pasos) y servicio `ConstanciaVentaGeneratorService` por `tipo_contrato`
- **Resumen funcional:** Se reorganizó la pantalla de gestión comercial (`MisVentas/Show.vue`) en 3 pasos operativos secuenciales y se reemplazó el módulo reciclado de constancia de compra por una arquitectura dedicada a constancias de venta según el `tipo_contrato` con el que ingresó el vehículo en Compras:
  1. **Paso 1 — Identificación del Comprador:** Subida de cédula al inicio del flujo con ejecución automática en segundo plano de Gemini Vision (`escanear_gemini.cjs`), sincronizando `clientes` / `ventas` / `creditos` sin bloquear el avance si faltan campos opcionales o no legibles (`direccion`, `correo`, cónyuge).
  2. **Paso 2 — Configuración Comercial, Forma de Pago y Crédito:** Operación (`venta` / `reserva`), precio acordado (Lista/Final), forma de pago y crédito (`Crédito abierto` / `Crédito > 3 meses` con tasa fija `1.70%` / `1.50%`), con modal rápido de solo campos faltantes al emitir/descargar el Pagaré si falta algún dato obligatorio.
  3. **Paso 3 — Generación de Constancia de Venta:** Ubicado al final del flujo; muestra en pantalla el `tipo_contrato` registrado en BD (`vehiculos.id_tipo_contrato` → `tipo_contrato`) y la estrategia resuelta por `ConstanciaVentaGeneratorService` (lista para conectar las dos plantillas `.docx` definitivas y sus condicionales). Al hacer clic en «Generar Constancia», valida datos faltantes en el modal compacto y genera/descarga el `.docx`.
- **Base de datos:** Sin nuevas migraciones; consume la relación existente `vehiculos.id_tipo_contrato` → `tipo_contrato.id_tipo_contrato` (con respaldo en `documentos_vehiculos.id_tipo_contrato`).
- **Archivos creados o modificados:**
  - `app/Services/ConstanciaVentaGeneratorService.php` (nuevo)
  - `app/Http/Controllers/MisVentasController.php` (`show`, `actualizarDatosComprador`, `generarConstancia`)
  - `routes/web.php` (`PATCH /mis-ventas/{venta}/comprador` → `mis-ventas.comprador.update`)
  - `resources/js/Pages/MisVentas/Show.vue`
  - `documentacion.md`
- **Rutas, permisos y seguridad:** Nueva ruta `PATCH /mis-ventas/{venta}/comprador` bajo `middleware(['auth'])` con verificación `puedeAccederVenta`. Todas las cédulas, pagarés y constancias `.docx` generadas se guardan exclusivamente en disco privado `local` (`storage/app/private/documentos/contratos/ventas/...`).
- **Comandos requeridos en local:** `npm run build`.

### 2026-11-25 — Tasa de interés fija escalonada (1.70% mensual meses 1–12 y 1.50% desde mes 13)
- **Resumen funcional:** Se fijó la tasa de interés oficial del concesionario en **1.70% mensual** sobre el monto financiado durante los primeros 12 meses (ej. sobre \$10,000 → \$170/mes; a 10 meses = \$1,700 de interés) y con reducción automática al **1.50% mensual** a partir del mes 13 (\$150/mes sobre \$10,000) cuando el plazo supera los 12 meses.
- **Base de datos:**
  - Migración: `database/migrations/2026_11_25_165000_set_fixed_tiered_interest_rate_in_tasas_interes.php` (agrega `tasa_mensual_desde_mes_13` a `tasas_interes` y activa el plan oficial `1.70% / 1.50%`, TNA `20.40%`, TEA `22.42%`).
  - Seeder actualizado: `database/seeders/TasaInteresSeeder.php`.
- **Archivos modificados:**
  - `app/Models/TasaInteres.php`
  - `app/Http/Controllers/MisVentasController.php`
  - `app/Services/PagareGeneratorService.php`
  - `resources/js/Pages/MisVentas/Show.vue`
- **Comandos requeridos en local:** `php artisan migrate`, `php artisan db:seed --class=TasaInteresSeeder`, `npm run build`.

### 2026-11-25 — Sincronización automática Cédula (Gemini) → `clientes` → `creditos` → Pagaré `.docx`
- **Resumen funcional:** Al escanear la cédula del comprador con Gemini en `MisVentas/Show.vue`, el prompt ahora extrae también la `direccion` (reverso de la cédula ecuatoriana), conserva el archivo en disco privado `local` ante fallos de IA, sincroniza inmediatamente `clientes` (`updateOrCreate` por cédula con `nombre`, `apellido`, `direccion`, `correo`, `telefono`), enlaza `id_cliente` en `ventas` y `creditos`, y regenera automáticamente el pagaré `.docx` (eliminando el anterior) para que nunca aparezca «Pendiente de registro» una vez escaneada la cédula.
- **Archivos modificados:**
  - `app/Http/Controllers/MisVentasController.php` (`escanearCedula`, `generarConstancia`, `persistirCreditoYTablaAmortizacion`, `sincronizarClienteComprador`)
  - `app/Services/PagareGeneratorService.php` (prioridad de datos `cliente` → `datos_cedula_comprador` → fallback, y correo beneficiario)
  - `config/app.php`
  - `resources/js/Pages/MisVentas/Show.vue` (campos editables de correo COGEP y dirección domiciliaria + aviso de sincronización de pagaré)
- **Seguridad:** Cédulas y pagarés se guardan exclusivamente en disco privado `local` y se sirven bajo `middleware(['auth'])`.

### 2026-11-25 — Generador automático de Pagaré a la Orden y Tabla de Amortización (`PagareGeneratorService`)
- **Resumen funcional:** Se implementó el servicio dedicado `PagareGeneratorService` utilizando `PhpOffice\PhpWord\TemplateProcessor` sobre la plantilla oficial `storage/app/plantillas/Optimus_Pagare_Base_Casabaca 2.docx`. El servicio desfragmenta etiquetas XML partidas por Word en cuerpo y pie de página (`word/document.xml`, `word/footer1.xml`), reemplaza variables legales/financieras y corchetes (`[CORREO]`, `[VALOR NUMÉRICO]`), clona dinámicamente la tabla de amortización de 8 columnas (`cloneRow`) con cálculo exacto de días, capital inicial/final y fila de totales, y regenera automáticamente el pagaré al crear, aprobar o sincronizar los datos del cliente eliminando el archivo previo.
- **Base de datos:** Sin nuevas migraciones; consume las tablas normalizadas `creditos`, `cuotas_credito`, `tasas_interes`, `clientes`, `ventas` y `vehiculos`.
- **Archivos creados o modificados:**
  - `app/Services/PagareGeneratorService.php` (nuevo)
  - `app/Http/Controllers/MisVentasController.php`
  - `config/app.php` (`correo_beneficiario_pagare`)
  - `.env.example` (`CORREO_BENEFICIARIO_PAGARE`)
- **Rutas, permisos y seguridad:** Los pagarés generados se almacenan exclusivamente en el disco privado `local` (`storage/app/private/documentos/pagares/pagare_credito_{placa}_{id_credito}_{timestamp}.docx`) y se descargan únicamente mediante la ruta protegida `GET /mis-ventas/{venta}/credito/pagare` (`mis-ventas.credito.pagare`) bajo `middleware(['auth'])`.
- **Comandos requeridos en local:** Definir opcionalmente `CORREO_BENEFICIARIO_PAGARE` en `.env` y ejecutar `php artisan config:clear`.

### 2026-11-25 — Tasa Nominal Anual (TNA) y Tasa Efectiva Anual (TEA) en `tasas_interes`
- **Resumen funcional:** Se agregaron explícitamente `tasa_nominal_anual` (TNA) y `tasa_efectiva_anual` (TEA) al catálogo financiero `tasas_interes`, mostrando ambas tasas en el selector de planes de `/mis-ventas/{id}` y en el pagaré Word privado (`.docx`).
- **Base de datos:**
  - Migración: `database/migrations/2026_11_25_123500_add_tasa_nominal_and_efectiva_to_tasas_interes_table.php` (agrega `tasa_nominal_anual` y `tasa_efectiva_anual` a `tasas_interes` y calcula/actualiza los registros existentes).
  - Seeder actualizado: `database/seeders/TasaInteresSeeder.php`.
- **Archivos modificados:**
  - `app/Models/TasaInteres.php`
  - `app/Http/Controllers/MisVentasController.php`
  - `resources/js/Pages/MisVentas/Show.vue`
  - `documentacion.md`
- **Rutas, permisos y seguridad:** Sin cambios de rutas; el pagaré `.docx` actualizado sigue almacenándose exclusivamente en el disco privado `local` y sirviéndose bajo `auth`.
- **Comandos requeridos en local:** `php artisan migrate`, `php artisan db:seed --class=TasaInteresSeeder`, `npm run build`.


### 2026-12-01 — Flujo unificado de Entrega-Recepción de Documentación Física de Venta (Mis Ventas → Inventario Administrativo)
- **Resumen funcional:** Se conectó el cierre documental físico de ventas entre el rol **Vendedor** (`MisVentas/Show.vue`) y **Administración / Administrativo / Administrador** en el módulo de **Inventario** (`DetalleVehiculoModal.vue`), reemplazando el bloque previo de custodia de compras por el nuevo módulo de recepción física de documentos de venta:
  - **Checklist dinámico unificado en `Venta` (`DOCUMENTOS_ENTREGA_BASE` + `DOCUMENTOS_ENTREGA_CREDITO`):**
    - **Contado (4 documentos):** `constancia_venta` (Constancia de venta), `uafe` (UAFE), `acta_entrega` (Acta de entrega), `contrato_compra_venta` (Contrato de compra y venta).
    - **Crédito (6 documentos):** los 4 base más `pagare` (Pagaré) y `letra_cambio` (Letra de cambio).
  - El vendedor envía el checklist desde `MisVentas/Show.vue`, manteniendo la unidad en estado **`Pendiente entrega documentación física`** hasta que Administración confirme la recepción física.
  - En **Inventario**, el modal de detalle muestra `DetalleRecepcionDocumentacionVenta.vue` para **Administrativo / Administración / Administrador** cuando el vehículo tiene una venta activa en cierre documental o cerrada, permitiendo guardar recepción parcial o confirmar el 100% de los documentos requeridos (con código de carpeta y observaciones) para pasar atómicamente `ventas.estado = 'aprobada'` y `vehiculos.id_estado = 'Vendido'`, dejando registro en Kardex (`movimientos_vehiculos`).
- **Base de datos:** Reutiliza la columna JSON `ventas.entrega_documentacion_fisica` y el estado `'Pendiente entrega documentación física'` en `estado_vehiculos` (creados en `2026_12_01_140000_add_entrega_documentacion_fisica_to_ventas_table.php`). Sin consultas N+1 en inventario (una sola consulta eager para las ventas activas de las placas listadas).
- **Archivos creados o modificados:**
  - `app/Models/Venta.php`
  - `app/Http/Controllers/MisVentasController.php`
  - `app/Http/Controllers/InventarioVehiculoController.php`
  - `app/Services/Inventario/InventarioConsultaService.php`
  - `routes/web.php`
  - `resources/js/Pages/MisVentas/Show.vue`
  - `resources/js/Components/Vehiculos/DetalleRecepcionDocumentacionVenta.vue` (nuevo)
  - `resources/js/Components/Vehiculos/DetalleVehiculoModal.vue`
  - `tests/Feature/VentaEntregaDocumentacionFisicaTest.php`
- **Rutas, permisos y seguridad:**
  - Nueva ruta `POST /vehiculos/{vehiculo}/recepcion-documentacion-venta` (`vehiculos.recepcion-documentacion-venta.store`) protegida con `middleware(['auth'])` y validación estricta de rol en servidor (`puedeSubirContrato`: `Administrador`, `Administracion`, `Administración`, `Administrativo`; `403` para `Vendedor`).
  - No se exponen documentos confidenciales en disco `public`.
- **Comandos requeridos en local:** `php artisan migrate` (si no se ejecutó la migración `2026_12_01_140000`), `npm run build`.


### 2026-12-03 — Módulo Base, Rol y Etapa Operativa de Alistamiento (`Validación → Alistamiento → Inventario`)
- **Resumen funcional:** Se implementó la estructura base del nuevo módulo **Alistamiento** como etapa intermedia obligatoria entre la aprobación documental y la disponibilidad comercial en Inventario:
  - Al aprobar e ingresar un vehículo de categoría `Particular` o `Empresa` desde `ValidacionDocumentosController` (`decidir`, `subirComprobante`, `registrarPago`), la unidad se crea en estado **`En Alistamiento`**, genera automáticamente su registro inicial pendiente en `alistamientos_vehiculos` y registra el evento en Kardex (`Ingreso a Alistamiento`). El flujo de categoría `Nuevos` se mantiene intacto hacia `Disponible`.
  - Desde la nueva pestaña **Alistamiento** en la barra de navegación (visible para `Alistamiento`, `Jefe de Alistamiento` y `Administrador`, con contador en tiempo real de unidades pendientes), el equipo puede abrir cada vehículo, completar el checklist base de 6 puntos técnicos/estéticos (`Revisión mecánica`, `Carrocería y pintura`, `Limpieza interior y exterior`, `Llantas y frenos`, `Sistema eléctrico y luces`, `Niveles de fluidos`), guardar avances parciales (`en_proceso`) o ejecutar **"Aprobar y Enviar a Inventario"**, lo que marca el alistamiento como `completado`, cambia el vehículo a estado **`Disponible`** y deja constancia en Kardex (`Alistamiento Finalizado`).
- **Base de datos:**
  - Migración: `database/migrations/2026_12_03_184000_create_alistamientos_vehiculos_table.php` (tabla `alistamientos_vehiculos` con PK `id_alistamiento`, FK única `id_vehiculo → vehiculos.id_vehiculo` con `onDelete('cascade')`, FK nullable `user_id → users.id`, `estado`, `checklist_verificacion` JSON, `observaciones`, `fecha_inicio`, `fecha_finalizacion`, y creación idempotente de estados `En Alistamiento` y `Disponible` en `estado_vehiculos`).
  - Seeder actualizado: `database/seeders/RolesAndPermissionsSeeder.php` (crea rol `Alistamiento`, permisos `ver alistamiento`, `gestionar alistamiento`, `aprobar alistamiento`, los asigna a `Alistamiento`, `Jefe de Alistamiento` y `Administrador`, y asegura estados `En Alistamiento` y `Disponible`).
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_03_184000_create_alistamientos_vehiculos_table.php` (nuevo)
  - `database/seeders/RolesAndPermissionsSeeder.php`
  - `app/Models/AlistamientoVehiculo.php` (nuevo)
  - `app/Models/Vehiculo.php` (relación `alistamiento()`)
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `app/Http/Controllers/AlistamientoController.php` (nuevo)
  - `app/Http/Middleware/HandleInertiaRequests.php` (`alistamiento_pendientes_count`)
  - `routes/web.php`
  - `resources/js/Layouts/AuthenticatedLayout.vue`
  - `resources/js/Pages/Alistamiento/Index.vue` (nuevo)
  - `tests/Feature/AlistamientoFlujoTest.php` (nuevo)
- **Rutas, permisos y seguridad:**
  - Grupo protegido bajo `middleware(['auth', 'role:Alistamiento|Jefe de Alistamiento|Administrador'])`:
    - `GET /alistamiento` (`alistamiento.index`)
    - `POST /alistamiento/{vehiculo}/guardar` (`alistamiento.guardar`)
    - `POST /alistamiento/{vehiculo}/finalizar` (`alistamiento.finalizar`)
  - No se exponen documentos confidenciales en disco `public`.
- **Comandos requeridos en local:** `php artisan migrate`, `php artisan db:seed --class=RolesAndPermissionsSeeder`, `npm run build` (ya ejecutados).


### 2026-12-04 — Flujo Paralelo de Retiro y Planificación en Alistamiento para Categorías `Empresa` y `Nuevos`
- **Resumen funcional:** Se conectó el ingreso de vehículos de categorías **`empresa`** y **`nuevos`** (`Vehiculos/Ingreso.vue` + `VehiculoIngresoService`) con el módulo de **Alistamiento** en paralelo:
  - En `Ingreso.vue` se incorporó el selector de **Usuario responsable de retiro (Rol Alistamiento)** junto a `lugar_retiro`, disponible tanto para **Empresa** como para **Nuevos**.
  - Al registrar un vehículo **Empresa**, además de enviarse a **Validación de Documentos**, se crea en paralelo su orden en `alistamientos_vehiculos` con estado **`pendiente_retiro`**, vinculada por `validacion_documento_id`, con `user_id` asignado y `lugar_retiro`. Cuando Administración aprueba el expediente en `ValidacionDocumentosController`, la orden previa se **actualiza y vincula** con `id_vehiculo` sin crear duplicados.
  - Al registrar un vehículo **Nuevos** con `lugar_retiro` o `usuario_alistamiento_id`, se crea igualmente su orden `pendiente_retiro` en `alistamientos_vehiculos` y se deja constancia en Kardex (`movimientos_vehiculos`).
  - En `Alistamiento/Index.vue` el usuario asignado (o `Administrador` / `Jefe de Alistamiento`) visualiza de inmediato el badge **🚚 Pendiente de Retiro**, el lugar de retiro, el responsable y puede **planificar la fecha/hora de retiro** o **confirmar el retiro realizado** (`POST /alistamiento/ordenes/{alistamiento}/retiro`).
- **Base de datos:**
  - Migración: `database/migrations/2026_12_04_122000_add_retiro_planificacion_to_alistamientos_and_ingresos.php` (agrega `lugar_retiro` y `usuario_alistamiento_id` a `validacion_documentos`; `usuario_alistamiento_id` a `vehiculos`; y vuelve nullable `id_vehiculo` en `alistamientos_vehiculos` añadiendo `validacion_documento_id`, `placa_referencia`, `lugar_retiro`, `fecha_planificada_retiro` y `retiro_confirmado_en`).
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_04_122000_add_retiro_planificacion_to_alistamientos_and_ingresos.php` (nuevo)
  - `app/Models/AlistamientoVehiculo.php`
  - `app/Models/ValidacionDocumento.php`
  - `app/Models/Vehiculo.php`
  - `app/Http/Controllers/VehiculoIngresoController.php`
  - `app/Services/VehiculoIngreso/VehiculoIngresoService.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `app/Http/Controllers/AlistamientoController.php`
  - `app/Http/Middleware/HandleInertiaRequests.php`
  - `routes/web.php`
  - `resources/js/Pages/Vehiculos/Ingreso.vue`
  - `resources/js/Pages/Alistamiento/Index.vue`
  - `tests/Feature/AlistamientoFlujoTest.php`
- **Rutas, permisos y seguridad:**
  - Nueva ruta `POST /alistamiento/ordenes/{alistamiento}/retiro` (`alistamiento.retiro.planificar`) protegida con `middleware(['auth', 'role:Alistamiento|Jefe de Alistamiento|Administrador'])` y verificación de pertenencia (`user_id` del responsable asignado).
- **Comandos requeridos en local:** `php artisan migrate`, `npm run build` (ya ejecutados).


### 2026-12-04 — Recepción Física en Alistamiento (Evidencias Fotográficas + Checklist Sencillo/Completo) y Nuevo Módulo `Compras`
- **Resumen funcional:** Se amplió la recepción física de vehículos en **Alistamiento** y se creó la estructura base del módulo **Compras** conectado mediante alertas automáticas:
  - **Evidencias fotográficas privadas:** Permite subir múltiples fotos del estado del vehículo al recibirlo (golpes, rayones, daños), guardadas en el disco configurado (`config('filesystems.default', 'r2')`) bajo `alistamientos/{id}/recepcion` con limpieza ante fallos y servidas únicamente mediante la ruta protegida `alistamiento.fotos.ver` (`X-Content-Type-Options: nosniff`).
  - **Checklist de Recepción en 2 niveles:**
    - **A. Checklist Sencillo:** Gata, Llave de ruedas, **Palancas** (mostrado condicionalmente solo cuando `tipo_vehiculo` o `clase` es **Camioneta** o **Camión**, insensible a mayúsculas/tildes), Tapacubos (Presente / Faltante / N/A), selector visual por tarjetas para **Llanta de emergencia** (`Buen estado`, `Desgastada / Media vida`, `En mal estado / Pinchada`, `No tiene / Faltante`) y **Sistema Eléctrico** (interruptor `"Todo el sistema eléctrico está bien"` o selección/detalle de fallos eléctricos).
    - **B. Checklist Completo:** Verificación técnica integral de 6 puntos + campo opcional de repuestos/insumos requeridos.
  - **Alertas automáticas a `Compras`:** Al detectar artículos faltantes, llanta de emergencia dañada/ausente, fallos eléctricos o repuestos solicitados, el sistema crea o actualiza automáticamente una solicitud en `solicitudes_compra_alistamiento` visible en la nueva pestaña **Compras** del navbar (roles `Compras` y `Administrador`, con badge contador en tiempo real).
- **Base de datos:**
  - Migración: `database/migrations/2026_12_04_125000_add_recepcion_and_compras_alerts_tables.php` (agrega `checklist_sencillo`, `checklist_completo`, `fotos_recepcion`, `fecha_recepcion_fisica` a `alistamientos_vehiculos` y crea la tabla `solicitudes_compra_alistamiento`).
  - Seeder actualizado: `database/seeders/RolesAndPermissionsSeeder.php` (permisos `ver compras` y `gestionar compras` asignados a `Compras` y `Administrador`).
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_04_125000_add_recepcion_and_compras_alerts_tables.php` (nuevo)
  - `database/seeders/RolesAndPermissionsSeeder.php`
  - `app/Models/SolicitudCompraAlistamiento.php` (nuevo)
  - `app/Models/AlistamientoVehiculo.php`
  - `app/Http/Controllers/AlistamientoController.php`
  - `app/Http/Controllers/ComprasController.php` (nuevo)
  - `app/Http/Middleware/HandleInertiaRequests.php` (`compras_pendientes_count`)
  - `routes/web.php`
  - `resources/js/Layouts/AuthenticatedLayout.vue`
  - `resources/js/Pages/Alistamiento/Index.vue`
  - `resources/js/Pages/Compras/Index.vue` (nuevo)
  - `tests/Feature/AlistamientoRecepcionComprasTest.php` (nuevo)
- **Rutas, permisos y seguridad:**
  - `POST /alistamiento/ordenes/{alistamiento}/recepcion` (`alistamiento.recepcion.store`) bajo `role:Alistamiento|Jefe de Alistamiento|Administrador`.
  - `GET /alistamiento/ordenes/{alistamiento}/fotos/{indice}` (`alistamiento.fotos.ver`) bajo `role:Alistamiento|Jefe de Alistamiento|Compras|Administrador` (disco privado, sin `/storage/...`).
  - `GET /compras` (`compras.index`) y `PATCH /compras/{solicitud}/estado` (`compras.estado.update`) bajo `role:Compras|Administrador`.
- **Comandos requeridos en local:** `php artisan migrate`, `php artisan db:seed --class=RolesAndPermissionsSeeder`, `npm run build` (ya ejecutados).


### 2026-12-04 — Refactorización Arquitectónica: Nuevo Módulo y Rol `Conductor` (`Ingreso → Conductor → Alistamiento → Inventario`)
- **Resumen funcional:** Se separó la etapa logística de retiro, traslado e inspección física inicial en su propio rol, módulo y pestaña del navbar (**`Conductor`**), dejando a **`Alistamiento`** enfocado exclusivamente en la preparación técnica/estética para la venta:
  - **Ingreso (`Vehiculos/Ingreso.vue` — `empresa` y `nuevos`):** El selector junto a `lugar_retiro` ahora lista usuarios con el rol **`Conductor`** (`usuariosConductor`, `usuario_conductor_id`) y crea en paralelo la orden de retiro en `alistamientos_vehiculos` (`estado = 'pendiente_retiro'`, `conductor_user_id`).
  - **Módulo `Conductor` (`Conductor/Index.vue` + `ConductorController`):** El Conductor ve las unidades asignadas con su lugar de retiro y proveedor, planifica/inicia el traslado, sube fotos de evidencia del estado al recibir, llena el **Checklist Sencillo** (Gata, Llave de ruedas, Palancas condicional para Camioneta/Camión, selector visual de Llanta de emergencia y Fallos eléctricos) + **Checklist Completo** (disparando automáticamente alertas a **`Compras`** si falta algún ítem o repuesto), selecciona el **Patio/Taller destino** y confirma la entrega a **Alistamiento** (registrando Kardex y pasando la unidad a `En Alistamiento`).
  - **Módulo `Alistamiento` (`Alistamiento/Index.vue` + `AlistamientoController`):** Muestra únicamente las unidades en estado `En Alistamiento` ya entregadas por el Conductor (o aprobadas desde Particular), presentando en modo de solo lectura las fotos y el reporte levantado por el Conductor para completar la preparación técnica y aprobar hacia **Inventario (`Disponible`)**.
- **Base de datos:**
  - Migración: `database/migrations/2026_12_04_162500_add_conductor_stage_to_logistica_tables.php` (agrega `usuario_conductor_id` a `validacion_documentos` y `vehiculos`; `conductor_user_id`, `patio_destino_id` y `entregado_alistamiento_en` a `alistamientos_vehiculos`; y estados `Pendiente de Retiro`, `En Traslado Conductor`, `En Alistamiento`, `Disponible` en `estado_vehiculos`).
  - Seeder actualizado: `database/seeders/RolesAndPermissionsSeeder.php` (crea rol `Conductor` y permisos `ver conductor`, `gestionar traslados conductor`, `registrar recepcion conductor`).
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_04_162500_add_conductor_stage_to_logistica_tables.php` (nuevo)
  - `database/seeders/RolesAndPermissionsSeeder.php`
  - `app/Models/AlistamientoVehiculo.php`, `app/Models/ValidacionDocumento.php`, `app/Models/Vehiculo.php`
  - `app/Http/Controllers/ConductorController.php` (nuevo)
  - `app/Http/Controllers/VehiculoIngresoController.php`, `app/Services/VehiculoIngreso/VehiculoIngresoService.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`, `app/Http/Controllers/AlistamientoController.php`
  - `app/Http/Middleware/HandleInertiaRequests.php` (`conductor_pendientes_count`)
  - `routes/web.php`
  - `resources/js/Layouts/AuthenticatedLayout.vue` (pestaña `Conductor` antes de `Alistamiento`)
  - `resources/js/Pages/Vehiculos/Ingreso.vue`
  - `resources/js/Pages/Conductor/Index.vue` (nuevo)
  - `resources/js/Pages/Alistamiento/Index.vue`
  - `tests/Feature/AlistamientoFlujoTest.php`
- **Rutas, permisos y seguridad:**
  - Grupo `Conductor` protegido con `middleware(['auth', 'role:Conductor|Administrador'])`: `GET /conductor` (`conductor.index`), `POST /conductor/{alistamiento}/planificar` (`conductor.planificar`) y `POST /conductor/{alistamiento}/recibir-y-entregar` (`conductor.recibir-y-entregar`).
  - Fotos de recepción servidas desde el disco privado configurado (`config('filesystems.default', 'r2')`) por ruta protegida `alistamiento.fotos.ver` para `Conductor|Alistamiento|Jefe de Alistamiento|Compras|Administrador`.
- **Comandos requeridos en local:** `php artisan migrate`, `php artisan db:seed --class=RolesAndPermissionsSeeder`, `npm run build` (ya ejecutados).


### 2026-12-04 — Custodia de Documentos en `Conductor`, Ingreso Oficial a Inventario `En Alistamiento` y Bloqueo para `Vendedor`
- **Resumen funcional:**
  - **Entrega-recepción de documentos en `Conductor`:** Se reutilizó `<DetalleCustodiaDocumentos />` dentro de la nueva pestaña **C. Entrega de Documentos a Administración** en `Conductor/Index.vue`, filtrando destinatarios con rol `Administracion` / `Administrativo` / `Administrador`, y habilitando también su recepción para Administración dentro de `DetalleVehiculoModal.vue` en Inventario con trazabilidad completa en Kardex.
  - **Ingreso oficial en `vehiculos` al pasar a `En Alistamiento`:** Al confirmar entrega a Alistamiento desde `ConductorController::recibirYEntregar()`, si la unidad provenía de `ValidacionDocumento` (`empresa`) y aún no existía en `vehiculos`, se crea automáticamente su registro oficial en `vehiculos` en estado **`En Alistamiento`** (evitando duplicados cuando posteriormente se apruebe en `ValidacionDocumentosController`).
  - **Bloqueo estricto para `Vendedor`:** `InventarioConsultaService::obtenerDatosDashboard()` oculta los estados `En Alistamiento`, `Pendiente de Retiro`, `En Traslado Conductor` y `Adquirido` para usuarios con rol exclusivo `Vendedor` (y bloquea con `403` el acceso directo por URL a documentos en `InventarioVehiculoController::descargarDocumento`), haciéndolos visibles únicamente cuando Alistamiento los cambia a **`Disponible`**.
- **Archivos modificados:**
  - `app/Http/Controllers/ConductorController.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `app/Services/Inventario/InventarioConsultaService.php`
  - `app/Http/Controllers/InventarioVehiculoController.php`
  - `resources/js/Pages/Conductor/Index.vue`
  - `resources/js/Components/Vehiculos/DetalleVehiculoModal.vue`
  - `tests/Feature/AlistamientoFlujoTest.php`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado). Sin nuevas migraciones.


### 2026-12-04 — Alerta/Bloqueo de Venta por Validación Pendiente y Solicitud Automática de Documentos al Entregar (Conductor → Inventario)
- **Resumen funcional:**
  - **Alerta Nivel Alto y bloqueo estricto de venta por Validación de Documentos pendiente:**
    - Se agregó la regla `'pendiente_validacion_documentos' => true` en `config/alertas_inventario.php` (Nivel Alto) y se expuso `pendiente_validacion_documentos` desde `InventarioConsultaService`.
    - En `Inventario.vue` y `DetalleVehiculoModal.vue`, cualquier vehículo con expediente en `validacion_documentos` aún no aprobado (`estado_revision !== 'aprobada'`) muestra la alerta crítica **«⚠️ Pendiente aprobar filtros en Validación de Documentos — No habilitado para venta»** y deshabilita el botón de venta.
    - En `MisVentasController::iniciar()`, se habilitó también el estado `'disponible'` junto a `'en inventario'`, pero se rechaza estrictamente con error de validación cualquier intento de iniciar venta/reserva mientras la validación documental no esté en estado `'aprobada'`.
  - **Eliminación del módulo manual en `Conductor` + Solicitud Automática en `Inventario`:**
    - Se retiró `<DetalleCustodiaDocumentos />` de `Conductor/Index.vue`.
    - Al marcar **"Confirmar entrega a Alistamiento"** en `ConductorController::recibirYEntregar()`, el sistema crea automáticamente las solicitudes pendientes (`estado = 'pendiente_recepcion'`) en `custodia_documentos_vehiculos` (`matricula` y `llaves`) identificando al Conductor que entregó el vehículo y fecha/hora, visibles de inmediato en `Inventario.vue` / `DetalleVehiculoModal.vue` para que Administración confirme la recepción con 1 clic y quede registrado en Kardex.
- **Archivos modificados:**
  - `config/alertas_inventario.php`
  - `app/Services/Inventario/InventarioConsultaService.php`
  - `app/Http/Controllers/MisVentasController.php`
  - `app/Http/Controllers/ConductorController.php`
  - `resources/js/Pages/Conductor/Index.vue`
  - `resources/js/Pages/Vehiculos/Inventario.vue`
  - `resources/js/Components/Vehiculos/DetalleVehiculoModal.vue`
  - `tests/Feature/AlistamientoFlujoTest.php`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado). Sin nuevas migraciones.


### 2026-12-04 — Traslado de Asignación de Patio Definitivo de `Conductor` hacia `Alistamiento`
- **Resumen funcional:**
  - **En `Conductor` (`Conductor/Index.vue` y `ConductorController.php`):** Se eliminó el selector y campo de patio destino; al confirmar la entrega, el vehículo ingresa al inventario en estado **`En Alistamiento`** con el patio transitorio **`Alistamiento`**.
  - **En `Alistamiento` (`Alistamiento/Index.vue` y `AlistamientoController.php`):** Se incorporó la lista desplegable obligatoria **🏢 Patio Destino en Inventario** (excluyendo el patio transitorio `Alistamiento`), exigiendo seleccionar un patio real al ejecutar **"Aprobar y Enviar a Inventario"** (`AlistamientoController::finalizar()`), actualizando `vehiculos.id_patio`, pasando el estado a **`Disponible`** y registrando el patio asignado en el Kardex (`movimientos_vehiculos`).
- **Archivos modificados:**
  - `app/Http/Controllers/ConductorController.php`
  - `app/Http/Controllers/AlistamientoController.php`
  - `resources/js/Pages/Conductor/Index.vue`
  - `resources/js/Pages/Alistamiento/Index.vue`
  - `tests/Feature/AlistamientoFlujoTest.php`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado). Sin nuevas migraciones.


### 2026-12-04 — Flujo Unificado de Categoría `Nuevos` (`Ingreso → Conductor → Inventario En Alistamiento → Alistamiento + Patio → Disponible`)
- **Resumen funcional:** Se modificó el flujo de vehículos de categoría **`nuevos`** para que ya no entren directamente a `vehiculos` como disponibles al registrarse:
  1. **Ingreso (`VehiculoIngresoService::registrarVehiculoNuevo`):** Registra el expediente base en `validacion_documentos` (`categoria_ingreso = 'nuevos'`, `estado_revision = 'aprobada'`) y crea la orden `pendiente_retiro` en el módulo **`Conductor`** (sin insertar todavía en `vehiculos`).
  2. **Conductor (`ConductorController::recibirYEntregar`):** Al marcar el vehículo nuevo como **entregado**, se crea oficialmente en `vehiculos` con estado **`En Alistamiento`** (patio transitorio `Alistamiento`, visible para Administración pero oculto para `Vendedor`), adjunta sus fotos y expediente base, genera automáticamente las 3 solicitudes de custodia (**Matrícula, Llaves y RV**) para Administración y pasa la unidad a **`Alistamiento`**.
  3. **Alistamiento (`Alistamiento/Index.vue` + `AlistamientoController`):** Identifica las unidades nuevas con el badge **✨ Nuevo**, exige seleccionar el **Patio destino** definitivo y al finalizar cambia el estado a **`Disponible`** (habilitándolo para Vendedores en Inventario) con registro en Kardex.
- **Archivos modificados:**
  - `app/Services/VehiculoIngreso/VehiculoIngresoService.php`
  - `app/Http/Controllers/ConductorController.php`
  - `resources/js/Pages/Vehiculos/Ingreso.vue`
  - `resources/js/Pages/Alistamiento/Index.vue`
  - `tests/Feature/AlistamientoFlujoTest.php`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado). Sin nuevas migraciones.


### 2026-12-04 — Checklist Dinámico de Documentación y Llaves en `Conductor` → Solicitud Selectiva en `Inventario (Administración)`
- **Resumen funcional:** Se agregó la sección **«Documentación y Llaves Recibidas Físicamente»** dentro del modal de recepción de `Conductor/Index.vue` con verificación explícita de **Matrícula física** (`tiene_matricula`), **Certificado RTV** (`tiene_rtv`), **Llaves del vehículo** (`tiene_llaves` + `cantidad_llaves_recibidas`) y observación breve:
  - Al confirmar la entrega a Alistamiento en `ConductorController::recibirYEntregar()`, la solicitud automática en `custodia_documentos_vehiculos` (`estado = 'pendiente_recepcion'`) se construye **dinámicamente únicamente con los ítems marcados como recibidos por el Conductor**, anotando en observaciones los no entregados por el proveedor.
  - Si el Conductor no recibió ninguno de los 3 elementos, **no** se crea ninguna solicitud vacía en custodia y se deja constancia explícita en el Kardex (`movimientos_vehiculos`).
- **Archivos modificados:**
  - `app/Models/AlistamientoVehiculo.php` (`checklistDocumentacionPorDefecto`, `normalizarChecklistDocumentacion`)
  - `app/Http/Controllers/ConductorController.php`
  - `resources/js/Pages/Conductor/Index.vue`
  - `tests/Feature/AlistamientoFlujoTest.php`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado). Sin nuevas migraciones.


### 2026-12-07 — Nuevo Flujo de Retiro (`Ingreso → Validación "Listo para retirar" → Alistamiento asigna Conductor → Conductor → Alistamiento`)
- **Resumen funcional:** Se reordenó la coordinación de retiro para las categorías **`empresa`** y **`nuevos`**:
  1. **Ingreso (`Vehiculos/Ingreso.vue`, `VehiculoIngresoController`, `VehiculoIngresoService`):** Se eliminó el selector de Conductor y la creación inmediata de órdenes en Conductor/Alistamiento. Al guardar un ingreso de `empresa` o `nuevos`, se envía únicamente a **Validación de Documentos** conservando `lugar_retiro` como dato informativo.
  2. **Validación Documental (`ValidacionDocumentos/Show.vue`, `ValidacionDocumentosController::marcarListoParaRetirar`):** Nuevo bloque/botón exclusivo para **Administración / Administrador** (*«Configurar como Listo para Retirar / Enviar a Alistamiento»*), idempotente (sin duplicados), que crea la orden en `alistamientos_vehiculos` con estado `'listo_para_retirar'`.
  3. **Alistamiento (`Alistamiento/Index.vue`, `AlistamientoController::asignarConductor`):** Muestra los vehículos en estado `'listo_para_retirar'` con un selector de usuarios con rol **`Conductor`** (`usuariosConductor`) y el botón **«🚚 Asignar Conductor para Retiro»**, que pasa la orden a `'pendiente_retiro'` y la habilita en el módulo del Conductor seleccionado.
- **Archivos modificados:**
  - `app/Http/Controllers/VehiculoIngresoController.php`
  - `app/Services/VehiculoIngreso/VehiculoIngresoService.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `app/Http/Controllers/AlistamientoController.php`
  - `app/Http/Middleware/HandleInertiaRequests.php`
  - `routes/web.php`
  - `resources/js/Pages/Vehiculos/Ingreso.vue`
  - `resources/js/Pages/ValidacionDocumentos/Show.vue`
  - `resources/js/Pages/Alistamiento/Index.vue`
  - `tests/Feature/AlistamientoFlujoTest.php`
- **Rutas y permisos nuevos:**
  - `POST /validacion-documentos/{validacion}/listo-para-retirar` (`validacion-documentos.listo-para-retirar`) — solo `Administrador`, `Administracion`, `Administrativo` o permiso `aprobar o rechazar solicitudes de compra`.
  - `POST /alistamiento/ordenes/{alistamiento}/asignar-conductor` (`alistamiento.asignar-conductor`) — `role:Alistamiento|Jefe de Alistamiento|Administrador`.
- **Comandos requeridos en local:** `npm run build` (ya ejecutado). Sin nuevas migraciones.


---

## 2026-12-07 — Validación Documental: Control de Firmas/Posesión de Contrato e Índice Lateral Sticky

- **Resumen funcional:**
  - Se incorporó un nuevo módulo de checklist llamado **"Control de Firmas y Posesión Física del Contrato"** dentro de `ValidacionDocumentos/Show.vue` (disponible en categorías `empresa`, `particular` y `nuevos`) para registrar tres hitos independientes con badges visuales (*Completado* / *Pendiente*) y observación opcional:
    1. Firma de nosotros (Concesionario) (`firma_nosotros`).
    2. Firma del proveedor / vendedor (`firma_proveedor`).
    3. Posesión del contrato físico en nuestra oficina (`contrato_en_oficina`).
  - Al guardar el checklist, el estado se persiste en `validacion_documentos` junto con trazabilidad de usuario y fecha (`firmas_actualizado_por`, `firmas_actualizado_en`), se sincroniza automáticamente con `documentos_vehiculos` y registra un evento en el Kardex (`movimientos_vehiculos` con tipo `Control de Firmas de Contrato`) cuando el vehículo ya existe en `vehiculos`; además, si el vehículo se aprueba posteriormente, `crearVehiculoDesdeExpediente` propaga estos campos al registro de `documentos_vehiculos`.
  - Se reorganizó `ValidacionDocumentos/Show.vue` en un layout responsive de 2 columnas en escritorio (`lg:grid-cols-12`): columna izquierda (`lg:col-span-3`) con un **índice lateral sticky** dinámico según los módulos visibles, indicador de estado por sección (verde completado, ámbar pendiente, rojo alerta crítica), desplazamiento suave (`scrollIntoView`) y resaltado automático de la sección visible con `IntersectionObserver`; en móvil/tablet (`< lg`) se muestra una barra horizontal desplazable compacta en la parte superior.
- **Base de datos:**
  - Nueva migración `database/migrations/2026_12_07_143500_add_control_firmas_contrato_to_validacion_and_documentos.php` (con verificación `Schema::hasColumn`) que agrega `firma_nosotros`, `firma_proveedor`, `contrato_en_oficina`, `observacion_firmas`, `firmas_actualizado_por` (FK a `users.id` con `nullOnDelete`) y `firmas_actualizado_en` a `validacion_documentos` y `documentos_vehiculos`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_07_143500_add_control_firmas_contrato_to_validacion_and_documentos.php`
  - `app/Models/ValidacionDocumento.php`
  - `app/Models/documentos_vehiculo.php`
  - `routes/web.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `resources/js/Components/ValidacionDocumentos/ControlFirmasContratoCard.vue`
  - `resources/js/Pages/ValidacionDocumentos/Show.vue`
  - `tests/Feature/ValidacionControlFirmasTest.php`
- **Rutas, permisos y seguridad:**
  - Nueva ruta autenticada `PATCH /validacion-documentos/{validacion}/control-firmas` (`validacion-documentos.control-firmas.update`) protegida por middleware `auth`. No expone archivos privados ni altera la política de almacenamiento en disco `local`.
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ambos ya ejecutados).


---

## 2026-12-07 — Validación Documental: Confirmación Manual Explícita de "Listo para Retirar"

- **Resumen funcional:**
  - Se eliminó la creación automática de `AlistamientoVehiculo` dentro de `ValidacionDocumentosController::crearVehiculoDesdeExpediente()` para las categorías `empresa` y `nuevos` al subir el comprobante o registrar la forma de pago (`subirComprobante` / `registrarFormaPago`). Ahora subir el comprobante únicamente registra el pago/abono del expediente y aprueba el registro sin enviarlo aún a **Alistamiento**.
  - En `ValidacionDocumentos/Show.vue`, el bloque de **"Confirmar Listo para Retirar"** (ubicado justo debajo de Aprobación / Rechazo para roles `Administrador` / `Administración` / `Administrativo` en categorías `empresa` y `nuevos`) permanece deshabilitado hasta que el expediente esté aprobado y tenga el comprobante/pago registrado, y requiere un clic manual explícito para enviar el vehículo a **Alistamiento**.
  - Al confirmar manualmente en `marcarListoParaRetirar()`, se crea la orden en `alistamientos_vehiculos` en estado `listo_para_retirar`, se guarda quién y cuándo confirmó (`listo_retiro_confirmado_por`, `listo_retiro_confirmado_en`), se registra el evento en Kardex (`movimientos_vehiculos`) y la vista reemplaza el botón por el badge informativo *"✓ Confirmado como Listo para Retirar — Enviado a Alistamiento"* con fecha y usuario.
- **Base de datos:**
  - Nueva migración `database/migrations/2026_12_07_144600_add_listo_retiro_confirmado_to_validacion_documentos.php` que agrega `listo_retiro_confirmado_por` (FK a `users.id` con `nullOnDelete`) y `listo_retiro_confirmado_en` en `validacion_documentos`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_07_144600_add_listo_retiro_confirmado_to_validacion_documentos.php`
  - `app/Models/ValidacionDocumento.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `resources/js/Pages/ValidacionDocumentos/Show.vue`
  - `tests/Feature/ValidacionListoParaRetirarManualTest.php`
- **Rutas, permisos y seguridad:**
  - Reutiliza `POST /validacion-documentos/{validacion}/listo-para-retirar` (`validacion-documentos.listo-para-retirar`) protegido por `auth` y validación de rol (`Administrador`, `Administracion`, `Administración`, `Administrativo` o permiso `aprobar o rechazar solicitudes de compra`).
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ambos ya ejecutados).


---

## 2026-12-07 — Alistamiento: Visibilidad Informativa Temprana (`pendiente_validacion_documental`) y Desbloqueo Exclusivo al Confirmar "Listo para Retirar"

- **Resumen funcional:**
  - Al registrar el ingreso de vehículos de categoría `empresa` o `nuevos` (`VehiculoIngresoService::enviarEmpresaARevision` y `registrarVehiculoNuevo`), se crea de inmediato un registro informativo en `alistamientos_vehiculos` con estado `pendiente_validacion_documental` para dar visibilidad anticipada en el módulo de **Alistamiento**.
  - En `Alistamiento/Index.vue` y `AlistamientoController`, las unidades en estado `pendiente_validacion_documental` se muestran en modo **solo lectura** (badge **"🔒 Pendiente validación documental"**, sin botón de asignar conductor, checklist ni patio, y con bloqueo `409` en backend para `asignarConductor`, `guardar` y `finalizar`).
  - Al aprobar el expediente o subir el comprobante de pago en `ValidacionDocumentosController::crearVehiculoDesdeExpediente()`, la orden existente se vincula a `id_vehiculo` pero **permanece en `pendiente_validacion_documental`** sin desbloquearse.
  - Únicamente al hacer clic manual en **"Confirmar Listo para Retirar"** (`ValidacionDocumentosController::marcarListoParaRetirar()`), el mismo registro en `alistamientos_vehiculos` (sin duplicados) pasa de `pendiente_validacion_documental` a `listo_para_retirar`, habilitando la asignación de Conductor y el resto del flujo operativo.
- **Base de datos:**
  - Nueva migración `database/migrations/2026_12_07_151000_widen_estado_column_in_alistamientos_vehiculos.php` que amplía `alistamientos_vehiculos.estado` de `VARCHAR(30)` a `VARCHAR(50)` para soportar `pendiente_validacion_documental` (31 caracteres).
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_07_151000_widen_estado_column_in_alistamientos_vehiculos.php`
  - `app/Services/VehiculoIngreso/VehiculoIngresoService.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `app/Http/Controllers/AlistamientoController.php`
  - `resources/js/Pages/Alistamiento/Index.vue`
  - `tests/Feature/ValidacionListoParaRetirarManualTest.php`
- **Rutas, permisos y seguridad:**
  - Sin nuevas rutas; mantiene la protección por roles/middleware existente y añade validación de estado (`409 Conflict`) en `AlistamientoController::asignarConductor`, `guardar` y `finalizar`.
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ambos ya ejecutados).


---

## 2026-12-07 — Validación Documental: Regla de Cierre Total (100%) para Historial de Aprobaciones

- **Resumen funcional:**
  - Se modificó la clasificación entre la bandeja activa (**En proceso / Por revisar**) y el **Historial de aprobaciones** en Validación de Documentos para que un expediente aprobado **permanezca en la bandeja activa** mientras conserve al menos un punto pendiente (comprobante/cuotas de pago, documentación obligatoria, firmas y posesión física del contrato —omitiendo contratos con `requiere_documento = false` o *Firma directa*—, o confirmación manual de *Listo para retirar* en categorías `empresa` y `nuevos`).
  - Solo cuando `puntos_pendientes` está vacío (`esta_completo_para_historial === true`) el expediente pasa automáticamente al **Historial de aprobaciones**.
  - En `ValidacionDocumentos/Index.vue` se muestra el badge **"Aprobado — Con puntos pendientes"** junto con el detalle exacto (`Falta: ...`) de los requisitos pendientes por cerrar.
- **Base de datos:** Sin nuevas migraciones.
- **Archivos creados o modificados:**
  - `app/Models/ValidacionDocumento.php` (`getPuntosPendientesAttribute`, `getEstaCompletoParaHistorialAttribute`)
  - `app/Http/Controllers/ValidacionDocumentosController.php` (`index`)
  - `resources/js/Composables/useValidacionFiltros.js`
  - `resources/js/Pages/ValidacionDocumentos/Index.vue`
  - `tests/Feature/ValidacionHistorialCierreTest.php`
- **Rutas, permisos y seguridad:** Sin cambios en rutas ni permisos; mantiene las políticas vigentes.
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).


---

## 2026-12-07 — Alistamiento y Conductor: Priorización de Retiros (`Alta`, `Media`, `Baja`)

- **Resumen funcional:**
  - Se incorporó un sistema de priorización de retiros (`alta`, `media` por defecto, `baja`) al asignar Conductor en el módulo de **Alistamiento** (`Alistamiento/Index.vue` y `AlistamientoController::asignarConductor`), mostrando un selector visual de 3 niveles y un badge informativo de prioridad mientras la unidad se encuentra en estado **"Pendiente de retirar"**.
  - En el módulo **Conductor** (`ConductorController::index` y `Conductor/Index.vue`), las órdenes pendientes se ordenan automáticamente por prioridad (**Alta → Media → Baja**) y por antigüedad (`created_at ASC`) dentro de una misma prioridad (en SQL con `CASE prioridad` compatible con MySQL/SQLite y con ordenamiento de respaldo en Vue). Cada fila muestra un badge destacado (`🔴 Prioridad Alta`, `🟡 Prioridad Media`, `🔵 Prioridad Baja`) y resalta el borde izquierdo en rojo para las de prioridad **Alta**.
- **Base de datos:**
  - Nueva migración `database/migrations/2026_12_07_154000_add_prioridad_to_alistamientos_vehiculos.php` que agrega la columna `prioridad` (`VARCHAR(20)`, default `'media'`, indexada) en `alistamientos_vehiculos`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_07_154000_add_prioridad_to_alistamientos_vehiculos.php`
  - `app/Models/AlistamientoVehiculo.php`
  - `app/Http/Controllers/AlistamientoController.php`
  - `resources/js/Pages/Alistamiento/Index.vue`
  - `app/Http/Controllers/ConductorController.php`
  - `resources/js/Pages/Conductor/Index.vue`
  - `tests/Feature/AlistamientoPrioridadRetiroTest.php`
- **Rutas, permisos y seguridad:** Reutiliza `POST /alistamiento/ordenes/{alistamiento}/asignar-conductor` con validación `prioridad => ['nullable', 'string', 'in:alta,media,baja']`.
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ambos ya ejecutados).


---

## 2026-12-07 — Módulo Conductor: Refactorización Modular (`Index.vue` + `Show.vue`)

- **Resumen funcional:**
  - Se separó el módulo **Conductor** siguiendo el patrón `Index.vue` + `Show.vue` del ERP:
    - `Conductor/Index.vue` quedó como bandeja ligera enfocada únicamente en listar retiros ordenados por prioridad (`Alta → Media → Baja`), con buscador, filtros por estado y prioridad, y enlace `Link` de Inertia hacia `route('conductor.show', orden.id_alistamiento)`.
    - `Conductor/Show.vue` es la nueva ficha dedicada de inspección y entrega, organizada en 4 secciones claras: (1) Evidencia Fotográfica, (2) Checklist de Documentación y Llaves Recibidas Físicamente (solicitud dinámica a Administración), (3) Checklist Sencillo (accesorios con Palancas condicional para Camioneta/Camión, llanta de emergencia y sistema eléctrico) y (4) Checklist Completo y Observaciones (con alerta automática a Compras), más barra de acción final para guardar avance o confirmar entrega a Alistamiento.
  - En `ConductorController`, `index()` devuelve un payload liviano, `show()` valida que la orden pertenezca al Conductor (o Administrador, devolviendo `403` si pertenece a otro conductor), y `recibirYEntregar()` redirige a `route('conductor.index')` al confirmar entrega.
- **Base de datos:** Sin nuevas migraciones.
- **Archivos creados o modificados:**
  - `routes/web.php` (`GET /conductor/{alistamiento}` -> `conductor.show`)
  - `app/Http/Controllers/ConductorController.php` (`index`, `show`, `recibirYEntregar`)
  - `resources/js/Pages/Conductor/Index.vue`
  - `resources/js/Pages/Conductor/Show.vue`
  - `tests/Feature/ConductorShowTest.php`
- **Rutas, permisos y seguridad:** Nueva ruta `conductor.show` protegida por `middleware(['auth', 'role:Conductor|Administrador'])` más verificación de pertenencia `conductor_user_id` en el controlador.
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).


---

## 2026-12-07 — Módulo Conductor: Vista Única en Acordeón Modular (`Components/Conductor/*`)

- **Resumen funcional:**
  - Se consolidó el módulo **Conductor** en una única vista principal (`Conductor/Index.vue`) con tarjetas desplegables en acordeón ordenadas automáticamente por prioridad (**Alta → Media → Baja**), eliminando la ruta y página separada `conductor.show` / `Conductor/Show.vue` para que toda la gestión ocurra en la misma pantalla sin cambiar de URL.
  - Se modularizó la tarjeta desplegable en 5 subcomponentes independientes bajo `resources/js/Components/Conductor/`:
    1. `OrdenConductorCard.vue` (tarjeta acordeón y coordinación de envío/entrega).
    2. `SeccionFotosRecepcion.vue` (subida, previsualización y eliminación de fotos).
    3. `ChecklistDocumentacionLlaves.vue` (verificación física de Matrícula, RTV y Llaves con solicitud dinámica a Administración).
    4. `ChecklistSencilloConductor.vue` (accesorios con Palancas condicionales, llanta de emergencia y sistema eléctrico).
    5. `ChecklistCompletoConductor.vue` (inspección integral, repuestos con alerta a Compras y observaciones).
- **Base de datos:** Sin nuevas migraciones.
- **Archivos creados, modificados o eliminados:**
  - Eliminados: `resources/js/Pages/Conductor/Show.vue`, `tests/Feature/ConductorShowTest.php`.
  - Modificados: `routes/web.php`, `app/Http/Controllers/ConductorController.php`, `resources/js/Pages/Conductor/Index.vue`.
  - Creados: `resources/js/Components/Conductor/OrdenConductorCard.vue`, `SeccionFotosRecepcion.vue`, `ChecklistDocumentacionLlaves.vue`, `ChecklistSencilloConductor.vue`, `ChecklistCompletoConductor.vue`.
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).


---

## 2026-12-07 — Inventario: Alerta Automática de Matrícula Caducada por Último Dígito de Placa y Scheduler Mensual

- **Resumen funcional:**
  - Se implementó una alerta determinista de nivel **`alto`** en el motor de alertas de Inventario (`config/alertas_inventario.php` + `InventarioConsultaService::evaluarMatriculaCaducada`) basada en el calendario oficial de matriculación vehicular de Ecuador (`1→Feb`, `2→Mar`, `3→Abr`, `4→May`, `5→Jun`, `6→Jul`, `7→Ago`, `8→Sep`, `9→Oct`, `0→Nov`).
  - Aplica únicamente a vehículos **no vendidos** activos en inventario cuya matrícula del año en curso no conste como pagada (`ultimo_anio_matricula_pagada < añoActual`) y cuyo mes límite ya fue superado (`mesActual > mesLimite`), mostrando el badge **`🚨 Matrícula caducada — Hay que pagar`** en `Inventario.vue` y un banner con acción rápida **"✓ Marcar matrícula pagada"** (con costo opcional acumulable al costo del vehículo y registro en Kardex) en `DetalleVehiculoModal.vue`.
  - Se creó el comando Artisan `php artisan inventario:verificar-matriculas-caducadas` y se programó en `routes/console.php` para ejecutarse automáticamente el día 1 de cada mes a las 08:00 (`->monthlyOn(1, '08:00')`), dejando constancia auditable en Kardex sin duplicar notificaciones en el mismo año.
- **Base de datos:**
  - Nueva migración `database/migrations/2026_12_07_161000_add_matricula_anual_to_vehiculos.php` que agrega `ultimo_anio_matricula_pagada`, `matricula_pagada_en` y `matricula_caducada_notificada_anio` a `vehiculos`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_07_161000_add_matricula_anual_to_vehiculos.php`
  - `app/Models/vehiculo.php`
  - `config/alertas_inventario.php`
  - `app/Services/Inventario/InventarioConsultaService.php`
  - `app/Http/Controllers/InventarioVehiculoController.php`
  - `routes/web.php` (`POST /vehiculos/{vehiculo}/matricula-pagada` -> `vehiculos.matricula.pagada`)
  - `app/Console/Commands/VerificarMatriculasCaducadas.php`
  - `routes/console.php`
  - `resources/js/Pages/vehiculos/Inventario.vue`
  - `resources/js/Components/Vehiculos/DetalleVehiculoModal.vue`
  - `tests/Feature/InventarioAlertaMatriculaCaducadaTest.php`
- **Comandos requeridos en local:** `php artisan migrate --force`, `npm run build` (ambos ya ejecutados) y cron del scheduler de Laravel (`php artisan schedule:run`).


---

## 2026-12-07 — Inventario: Validación por Fecha de Ingreso en Alerta de Matrícula Caducada

- **Resumen funcional:**
  - Se agregó la validación de vigencia por fecha de ingreso (`vehiculos.created_at`) en `InventarioConsultaService::evaluarMatriculaCaducada()` (compartida por la vista en tiempo real y el comando mensual `inventario:verificar-matriculas-caducadas`):
    - Si el vehículo ingresó al inventario en el **año actual** y en un **mes posterior** al mes límite de su placa (`created_at->year === now()->year && created_at->month > $mesLimite`), se omite la alerta durante ese año de ingreso y solo se activará a partir del siguiente año una vez superado su mes límite.
    - Si ingresó antes de su mes límite en el mismo año o en un año anterior y sigue sin venderse ni registrar pago del año actual, se dispara la alerta de nivel `alto` con el mensaje `"🚨 Matrícula caducada — Hay que pagar (Dígito X venció en [Mes])"`.
- **Archivos modificados:**
  - `app/Services/Inventario/InventarioConsultaService.php`
  - `tests/Feature/InventarioAlertaMatriculaCaducadaTest.php`


---

## 2026-12-07 — Validación Documental: Trámites Opcionales (Transferencia de Dominio y Generar Matrícula)

- **Resumen funcional:**
  - Se incorporó un módulo opcional en `ValidacionDocumentos/Show.vue` (**"Trámites Opcionales: Transferencia de Dominio y Matriculación"**) e integrado en su índice lateral sticky, con dos interruptores independientes:
    1. **Añadir transferencia de dominio** (`requiere_transferencia_dominio`).
    2. **Generar matrícula** (`requiere_generar_matricula`).
  - Por defecto ambos son opcionales (`false`) y no bloquean el expediente. Al activar cualquiera de ellos, se despliega su formulario obligatorio de **monto ($) + foto/PDF del comprobante** y el trámite cuenta como punto pendiente en `ValidacionDocumento::puntos_pendientes` (impidiendo pasar al *Historial de Aprobaciones* hasta saldarlo o desmarcarlo).
  - Al saldar un trámite, el comprobante se almacena en el disco privado (`local` / `r2`, nunca `public`), se sirve únicamente vía ruta protegida autenticada con `X-Content-Type-Options: nosniff`, se sincroniza con `documentos_vehiculos`, se suma el monto al `costo_adquisicion` del vehículo (y en caso de *Generar matrícula* marca `ultimo_anio_matricula_pagada`) y se registra el movimiento en el Kardex (`movimientos_vehiculos`).
- **Base de datos:**
  - Nueva migración `database/migrations/2026_12_07_180000_add_tramites_opcionales_to_validacion_and_documentos.php` que añade las 10 columnas de estado, monto, ruta privada y fecha de saldado a `validacion_documentos` y `documentos_vehiculos`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_07_180000_add_tramites_opcionales_to_validacion_and_documentos.php`
  - `app/Models/ValidacionDocumento.php`
  - `app/Models/documentos_vehiculo.php`
  - `routes/web.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `resources/js/Components/ValidacionDocumentos/TramitesOpcionalesCard.vue`
  - `resources/js/Pages/ValidacionDocumentos/Show.vue`
  - `tests/Feature/ValidacionTramitesOpcionalesTest.php`
- **Rutas, permisos y seguridad:**
  - `PATCH /validacion-documentos/{validacion}/tramites-opcionales/configurar` (`validacion-documentos.tramites-opcionales.configurar`)
  - `POST /validacion-documentos/{validacion}/tramites-opcionales/saldar` (`validacion-documentos.tramites-opcionales.saldar`)
  - `GET /validacion-documentos/{validacion}/tramites-opcionales/{tipo}/comprobante` (`validacion-documentos.tramites-opcionales.comprobante`, protegido por `auth`, disco privado).
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ambos ya ejecutados).


---

## 2026-12-07 — Validación Documental e Inventario: Cambio Automático a Tipo de Contrato `Propio` y Matrícula Actualizada Opcional

- **Resumen funcional:**
  - Al saldar el trámite opcional **"Generar matrícula"** en `ValidacionDocumentosController::saldarTramiteOpcional()`, sin importar la categoría ni el tipo de contrato previo, el sistema busca o crea `TipoContrato` con nombre exacto **`Propio`** (`requiere_documento = false`, `cantidad_documentos = 0`), actualiza automáticamente `id_tipo_contrato` en `validacion_documentos`, `vehiculos` y `documentos_vehiculos` (y lo preserva en `crearVehiculoDesdeExpediente()` si el vehículo se crea después), y deja constancia del cambio en el Kardex (`movimientos_vehiculos`).
  - Se agregó `'Propio'` a `tipos_contrato_sin_archivo` en `config/alertas_inventario.php` para garantizar que no dispare alertas de contrato faltante en Inventario.
  - En Inventario (`DetalleExpedienteDocumental.vue` dentro de `DetalleVehiculoModal.vue`), cuando `generar_matricula_saldada === true` o `tipo_contrato === 'Propio'`, se habilita el slot estrictamente opcional **"🪪 Matrícula Actualizada (Generada)"** (sin alertas ni bloqueos si no se ha subido), con almacenamiento privado exclusivo en disco `local` (`storage/app/private/documentos/matriculas/{placa}`) y descarga protegida vía `GET /vehiculos/{vehiculo}/matricula-actualizada`.
- **Base de datos:**
  - Nueva migración `database/migrations/2026_12_07_181500_add_ruta_matricula_actualizada_to_documentos_vehiculos.php` que agrega `ruta_matricula_actualizada_pdf` (nullable) a `documentos_vehiculos`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_07_181500_add_ruta_matricula_actualizada_to_documentos_vehiculos.php`
  - `app/Models/documentos_vehiculo.php`
  - `config/alertas_inventario.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `routes/web.php`
  - `app/Http/Controllers/InventarioVehiculoController.php`
  - `app/Services/Inventario/InventarioConsultaService.php`
  - `resources/js/Components/Vehiculos/DetalleExpedienteDocumental.vue`
  - `tests/Feature/ValidacionTramitesOpcionalesTest.php`
- **Rutas, permisos y seguridad:**
  - `POST /vehiculos/{vehiculo}/matricula-actualizada` (`vehiculos.matricula-actualizada.store`) y `GET /vehiculos/{vehiculo}/matricula-actualizada` (`vehiculos.matricula-actualizada.descargar`), ambas bajo `middleware(['auth'])`, disco privado `local` y cabecera `X-Content-Type-Options: nosniff`.
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ambos ya ejecutados).



---

## 2026-12-07 — Módulo Conductor: Actualización de Sistema Eléctrico y Nueva Sección Sistema Mecánico

- **Resumen funcional:**
  - En la inspección técnica del módulo **Conductor** (`ChecklistSencilloConductor.vue` y `ModalRecepcionConductor.vue`):
    1. **Sistema Eléctrico:** Se eliminaron las opciones **Alternador**, **Tablero** y **Sensores**, y se añadió **Alertas tablero** manteniendo el resto del catálogo (`Luces`, `Batería`, `Elevavidrios`, `Aire acondicionado`, `Sistema de arranque`) y la limpieza automática de selecciones al marcar *"Todo está bien"*.
    2. **Nueva sección Sistema Mecánico:** Ubicada inmediatamente después de **Sistema Eléctrico** con la misma estructura visual e interacción (*"Todo está bien"* / fallos seleccionables / detalle), incorporando los 6 ítems obligatorios: **Aceite**, **Rulimanes**, **Pastillas de frenos**, **Bandas**, **Embrague** y **Caja**.
  - En backend (`AlistamientoVehiculo`), se persistieron `todo_mecanico_ok`, `fallos_mecanicos` y `fallos_mecanicos_detalle` dentro de la columna JSON existente `alistamientos_vehiculos.checklist_sencillo`, y se integraron los fallos mecánicos en `extraerItemsFaltantesParaCompras()` para generar alertas automáticas a **Compras** (categoría `Sistema Mecánico`).
  - En **Alistamiento** (`Alistamiento/Index.vue`), se agregó el bloque de resumen de solo lectura **«🔧 Fallos mecánicos reportados»** junto al resumen eléctrico del Conductor.
- **Base de datos:** Sin nuevas migraciones (se reutiliza la columna JSON `alistamientos_vehiculos.checklist_sencillo`).
- **Archivos creados o modificados:**
  - `app/Models/AlistamientoVehiculo.php`
  - `resources/js/Components/Conductor/ChecklistSencilloConductor.vue`
  - `resources/js/Components/Conductor/ModalRecepcionConductor.vue`
  - `resources/js/Pages/Alistamiento/Index.vue`
  - `tests/Feature/ConductorSistemaMecanicoTest.php`
- **Rutas, permisos y seguridad:** Reutiliza `POST /conductor/{alistamiento}/recibir-y-entregar` (`conductor.recibir-y-entregar`) bajo los roles y permisos vigentes.
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).



---

## 2026-12-07 — Alistamiento: Resumen Ultra-Compacto del Conductor y Alerta de Checklist Simplificado vs Completo

- **Resumen funcional:**
  - Se registró explícitamente el tipo de checklist ejecutado por el Conductor (`tipo_checklist`: `'simplificado'` o `'completo'`) al guardar o entregar en `ConductorService::registrarRecepcionYEntrega()`, determinado automáticamente por `AlistamientoVehiculo::determinarTipoChecklist()` (es `'completo'` si se marcó al menos un ítem de `checklist_completo.items` o se ingresaron repuestos requeridos; en caso contrario `'simplificado'`).
  - Se expusieron `tipo_checklist` (con fallback automático para registros históricos ya entregados) y `checklist_documentacion` en `AlistamientoController::index()`.
  - En `Alistamiento/Index.vue` se incorporó:
    - Badge en la bandeja principal: **`⚠️ Checklist Simplificado (No Completo)`** en ámbar o **`✓ Checklist Completo`** en verde.
    - Nuevo subcomponente `ResumenRecepcionConductor.vue` dentro de la ficha de Alistamiento con banner destacado en ámbar (`"⚠️ Atención: El conductor realizó únicamente el Checklist Simplificado (No el Completo) — Verificar puntos técnicos faltantes en taller"`) o badge verde de Checklist Completo, seguido de un **resumen ultra-compacto de 5 bloques** (Documentación y Llaves, solo novedades/faltantes de Accesorios o `✓ Accesorios completos`, Sistema Eléctrico, Sistema Mecánico, y contador/miniaturas rápidas de Fotos + Observación breve).
- **Base de datos:**
  - Nueva migración `database/migrations/2026_12_07_184500_add_tipo_checklist_to_alistamientos_vehiculos.php` (idempotente con `Schema::hasColumn`) que agrega `tipo_checklist` (`VARCHAR(20)`, nullable) en `alistamientos_vehiculos`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_07_184500_add_tipo_checklist_to_alistamientos_vehiculos.php`
  - `app/Models/AlistamientoVehiculo.php`
  - `app/Http/Controllers/ConductorController.php`
  - `app/Services/Conductor/ConductorService.php`
  - `app/Http/Controllers/AlistamientoController.php`
  - `resources/js/Components/Alistamiento/ResumenRecepcionConductor.vue`
  - `resources/js/Pages/Alistamiento/Index.vue`
  - `tests/Feature/ConductorSistemaMecanicoTest.php`
- **Rutas, permisos y seguridad:** Sin nuevas rutas ni cambios en la política de almacenamiento privado.
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ambos ya ejecutados).



---

## 2026-12-07 — Nuevo Módulo Bodega: Inventario de Herramientas por Placa, Solicitudes desde Conductor y Kardex Independiente

- **Resumen funcional:**
  - Se creó el módulo completo de **Bodega** para controlar las herramientas y accesorios físicos provenientes de cada vehículo (`Gata`, `Llave de ruedas`, `Palancas`, `Tapacubos`, `Llanta de emergencia`, `Extintor`, etc.), vinculados directamente por `id_vehiculo` (placa).
  - **Conexión automática desde Conductor:** Al confirmar la entrega de un vehículo en `ConductorService::registrarRecepcionYEntrega()`, `AlistamientoVehiculo::extraerItemsPresentesParaBodega()` recopila las herramientas marcadas como presentes y crea/actualiza de forma idempotente una solicitud en `bodega_solicitudes_recepcion` con `estado = 'pendiente'`.
  - **Recepción, Inventario Manual, Despacho y Kardex:** En `BodegaController` y `Bodega/Index.vue` (organizado en 3 pestañas: *Solicitudes de Recibimiento*, *Inventario por Placa* y *Kardex de Bodega*), el encargado de Bodega puede verificar ítems recibidos (definiendo `estado_fisico` y `ubicacion_bodega`), registrar ingresos manuales o despachar herramientas de vuelta al vehículo (`en_custodia = false`), asentando automáticamente cada entrada o salida en `bodega_kardex`.
  - **Navegación y contador:** Se añadió el enlace **Bodega** en `AuthenticatedLayout.vue` (escritorio y móvil) con badge contador de solicitudes pendientes (`bodega_pendientes_count` compartido desde `HandleInertiaRequests`).
- **Base de datos:**
  - `database/migrations/2026_12_07_190000_create_bodega_solicitudes_recepcion_table.php` (`bodega_solicitudes_recepcion`, PK `id`, FK `id_vehiculo` -> `vehiculos.id_vehiculo`, `orden_alistamiento_id` -> `alistamientos_vehiculos.id_alistamiento`, `conductor_user_id`/`bodeguero_user_id` -> `users.id`).
  - `database/migrations/2026_12_07_190100_create_bodega_elementos_table.php` (`bodega_elementos`, PK `id`, FK `id_vehiculo` -> `vehiculos.id_vehiculo`, `solicitud_recepcion_id` -> `bodega_solicitudes_recepcion.id`).
  - `database/migrations/2026_12_07_190200_create_bodega_kardex_table.php` (`bodega_kardex`, PK `id`, FK `bodega_elemento_id` -> `bodega_elementos.id`, `id_vehiculo` -> `vehiculos.id_vehiculo`, `user_id` -> `users.id`).
  - Seeder `RolesAndPermissionsSeeder`: nuevos permisos `'ver bodega'`, `'recibir herramientas bodega'` y `'gestionar inventario bodega'` asignados a los roles **`Bodega`** y **`Administrador`**.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_07_190000_create_bodega_solicitudes_recepcion_table.php`
  - `database/migrations/2026_12_07_190100_create_bodega_elementos_table.php`
  - `database/migrations/2026_12_07_190200_create_bodega_kardex_table.php`
  - `database/seeders/RolesAndPermissionsSeeder.php`
  - `app/Models/BodegaSolicitudRecepcion.php`
  - `app/Models/BodegaElemento.php`
  - `app/Models/BodegaKardex.php`
  - `app/Models/AlistamientoVehiculo.php`
  - `app/Services/Conductor/ConductorService.php`
  - `app/Http/Middleware/HandleInertiaRequests.php`
  - `app/Http/Controllers/BodegaController.php`
  - `routes/web.php`
  - `resources/js/Layouts/AuthenticatedLayout.vue`
  - `resources/js/Pages/Bodega/Index.vue`
  - `tests/Feature/BodegaFlujoTest.php`
- **Rutas, permisos y seguridad:**
  - Grupo bajo `middleware(['auth', 'role:Bodega|Administrador'])`:
    - `GET /bodega` (`bodega.index`)
    - `POST /bodega/solicitudes/{solicitud}/recibir` (`bodega.solicitudes.recibir`)
    - `POST /bodega/elementos` (`bodega.elementos.store`)
    - `POST /bodega/elementos/{elemento}/despachar` (`bodega.elementos.despachar`)
- **Comandos requeridos en local:** `php artisan migrate --force`, `php artisan db:seed --class=RolesAndPermissionsSeeder --force` y `npm run build` (todos ya ejecutados).



---

## 2026-12-07 — Reorganización del Navbar con Dropdowns y Estadísticas como Página Principal

- **Resumen funcional:**
  - **Estadísticas como página principal (`routes/web.php`):** Al ingresar a `/` autenticado se redirige a `/dashboard`, y `/dashboard` redirige automáticamente a `estadisticas.index` para usuarios con permiso/rol autorizado (`Administrador`, `Administracion`, `Contabilidad`, `Jefe de Patio` o permiso `ver reportes financieros`). Para roles operativos sin acceso a Estadísticas se ofrece redirección limpia a su bandeja principal (`Conductor` → `conductor.index`, `Alistamiento`/`Jefe de Alistamiento` → `alistamiento.index`, `Bodega` → `bodega.index`, `Compras` → `compras.index`) o fallback a `Dashboard`.
  - **Navbar compacto con dropdowns (`AuthenticatedLayout.vue`):** Se reorganizó la barra superior (escritorio y menú hamburguesa móvil) evitando desbordamientos:
    1. **Estadísticas** (primer enlace directo, activo en `estadisticas.*` y `dashboard`).
    2. **Vehículos** (dropdown con *Ingresar Vehículo* e *Inventario de Vehículos*, activo en `vehiculos.*`).
    3. **Operaciones** (dropdown con *Conductor*, *Alistamiento* y *Bodega*, conservando badges individuales y un badge agregado de pendientes, oculto automáticamente si el usuario no tiene acceso a ninguno de los tres).
    4. **Validación**, **Mis Ventas**, **Compras** (con badge) y dropdown **Administración** (*Proveedores*, *Usuarios*, *Catálogos*).
- **Base de datos:** Sin cambios.
- **Archivos creados o modificados:**
  - `routes/web.php`
  - `resources/js/Layouts/AuthenticatedLayout.vue`
  - `tests/Feature/DashboardRedirectTest.php`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).



---

## 2026-12-07 — Rol `Jefe de Patio` Diferenciado y Entrega-Recepción de Herramientas en Inventario (Bodega → Patio)

- **Resumen funcional:**
  - **Diferenciación de rol `Jefe de Patio` vs `Vendedor`:** Se ampliaron los permisos operativos del rol **`Jefe de Patio`** en `RolesAndPermissionsSeeder` (`ver inventario vehiculos`, `ver historico vehiculos`, `cambiar ubicacion patio`, `gestionar entrega recepcion patio`, `gestionar clientes` + permisos comerciales, manteniendo restringidos costos/multas/pagos confidenciales). En `InventarioConsultaService` y `DetalleVehiculoModal.vue` se separó claramente: el `Vendedor` conserva únicamente la vista comercial de ventas (solo `Disponible`/`Reservado`, sin transferencia de patio ni gestión de entregas), mientras **`Jefe de Patio`** (y `Administrador`) gestiona transferencias de patio y las actas de entrega-recepción de documentos/llaves y herramientas.
  - **Nueva sección "Entrega-Recepción de Herramientas y Accesorios (Bodega → Patio)":** Se creó `DetalleCustodiaHerramientas.vue` dentro de `DetalleVehiculoModal.vue` (y badges de estado rápido en la tabla de `Inventario.vue`), replicando el mismo esquema de estados de Documentos/Llaves (`Sin herramientas` / `Sin solicitar` → `Pendiente de recepción` → `Recibido / Confirmado`), conectado directamente a `bodega_elementos` y `bodega_solicitudes_recepcion` por `id_vehiculo` (placa). Al confirmar recepción física mediante checklist individual, se actualiza `bodega_elementos` (`en_custodia = false`, `ubicacion_actual = 'En Vehículo / Patio'`) y se asienta el movimiento tanto en `bodega_kardex` como en `movimientos_vehiculos`.
- **Base de datos:**
  - Nueva migración `database/migrations/2026_12_07_212000_create_custodia_herramientas_vehiculos_table.php` que crea `custodia_herramientas_vehiculos` (PK `id`, FKs `id_vehiculo` -> `vehiculos.id_vehiculo`, `usuario_entrega_id`/`usuario_recepcion_id` -> `users.id`, `patio_destino_id` -> `patios.id_patio`) y agrega `ubicacion_actual` (`VARCHAR(80)`, default `'En Bodega'`) a `bodega_elementos`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_07_212000_create_custodia_herramientas_vehiculos_table.php`
  - `database/seeders/RolesAndPermissionsSeeder.php`
  - `app/Models/CustodiaHerramientaVehiculo.php`
  - `app/Models/BodegaElemento.php`
  - `app/Services/Inventario/InventarioConsultaService.php`
  - `app/Http/Controllers/InventarioVehiculoController.php`
  - `app/Http/Controllers/BodegaController.php`
  - `routes/web.php`
  - `resources/js/Components/Vehiculos/DetalleCustodiaHerramientas.vue`
  - `resources/js/Components/Vehiculos/DetalleVehiculoModal.vue`
  - `resources/js/Pages/vehiculos/Inventario.vue`
  - `tests/Feature/JefePatioYHerramientasInventarioTest.php`
- **Rutas, permisos y seguridad:**
  - `POST /vehiculos/{vehiculo}/herramientas/solicitar` (`vehiculos.herramientas.solicitar`)
  - `PATCH /vehiculos/{vehiculo}/herramientas/{custodiaHerramienta}/recibir` (`vehiculos.herramientas.recibir`)
- **Comandos requeridos en local:** `php artisan migrate --force`, `php artisan db:seed --class=RolesAndPermissionsSeeder --force` y `npm run build` (todos ya ejecutados).



---

## 2026-12-08 — Mis Ventas: Subpestañas Superiores y Preservación de Documentos en `pendiente_documentacion_fisica`

- **Resumen funcional:**
  - Se reemplazó el reemplazo destructivo (`v-if="estaPendienteDocumentacionFisica"`) en `MisVentas/Show.vue` por una **barra de subpestañas superiores de navegación libre**:
    1. **`1. Proceso de Venta y Documentos`** (cédula del comprador, configuración de pago/crédito, comprobantes, pagaré y generación de constancia).
    2. **`2. Checklist de Entrega Física`** (resumen de venta, accesos de descarga, botón rápido de retorno a la subpestaña 1 y checklist de entrega-recepción física).
  - Al transicionar a `pendiente_documentacion_fisica`, la vista activa automáticamente la subpestaña **`2. Checklist de Entrega Física`** manteniendo siempre accesible la subpestaña **`1. Proceso de Venta y Documentos`** para subir documentos olvidados, actualizar cédula o generar/descargar constancia y pagaré sin perder el progreso del checklist.
  - En `MisVentasController::generarConstancia()`, si la venta ya se encontraba en `pendiente_documentacion_fisica`, se preserva el estado y `entrega_documentacion_fisica` sin duplicar el evento de transición en el Kardex.
- **Base de datos:** Sin cambios.
- **Archivos modificados:**
  - `resources/js/Pages/MisVentas/Show.vue`
  - `app/Http/Controllers/MisVentasController.php`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).



---

## 2026-12-08 — Inventario: Eliminación de `contrato_legalizado` en Custodia y Estado de Contrato Solo Lectura desde Validación Documental

- **Resumen funcional:**
  - Se eliminó `contrato_legalizado` de `CustodiaDocumentoVehiculo::ITEMS` y de `ITEMS_CUSTODIA` en `useInventarioVehiculos.js`, de modo que el checklist interactivo de **Entrega-Recepción de Documentos y Llaves** (y las validaciones de `InventarioVehiculoController::solicitarEntregaCustodia` / `transferirPatio`) gestionan únicamente **Matrícula**, **RTV** y **Llaves**.
  - En `InventarioConsultaService::adjuntarIndicadoresContrato()` se expone el objeto `control_firmas_contrato` alimentado automáticamente desde `validacion_documentos` / `documentos_vehiculos` (`firma_nosotros`, `firma_proveedor`, `contrato_en_oficina`, `requiere_contrato_fisico`, `completo`, `faltantes`).
  - En `DetalleCustodiaDocumentos.vue` se incorporó el bloque informativo **de solo lectura** del estado del contrato: muestra *"No requiere contrato físico (Firma directa / Propio)"* cuando no aplica, **`✓ Contrato Legalizado y en Posesión de Oficina`** cuando los 3 checks están cumplidos, o **`⚠ Contrato pendiente en Validación Documental: Falta ...`** detallando los checks pendientes.
- **Base de datos:** Sin cambios.
- **Archivos modificados:**
  - `app/Models/CustodiaDocumentoVehiculo.php`
  - `app/Services/Inventario/InventarioConsultaService.php`
  - `resources/js/Composables/useInventarioVehiculos.js`
  - `resources/js/Components/Vehiculos/DetalleCustodiaDocumentos.vue`
  - `tests/Feature/JefePatioYHerramientasInventarioTest.php`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).



---

## 2026-12-08 — Módulo Centralizado de Notificaciones ERP (Campana, Historial y Preparado para Correo)

- **Resumen funcional:**
  - Se implementó un sistema centralizado y desacoplado de notificaciones basado en **Laravel Notifications** (`notifications`) + **Spatie Permissions**, listo para activar envío por correo electrónico (`mail` + colas `ShouldQueue`) desde `.env` / `config/notificaciones_erp.php` (`NOTIFICACIONES_CANALES=database,mail`) sin modificar controladores.
  - **`NotificacionService`:** expone `enviarAUsuario()`, `enviarARol()` y `enviarAUsuarioYRol()` con deduplicación automática por `id` de usuario y tolerancia segura si algún rol no existe.
  - **Interfaz Vue 3:** se integró la campana interactiva (`CampanaNotificaciones.vue`) en el navbar de `AuthenticatedLayout.vue` (escritorio y móvil) alimentada por `auth.notificaciones` en `HandleInertiaRequests.php`, más el historial completo paginado y filtrable en `Notificaciones/Index.vue` (incluyendo preferencia personal `recibir_notificaciones_correo`).
  - **Integraciones iniciales en 5 flujos clave:**
    1. Ingreso a Validación Documental (`ValidacionDocumento::booted`) → roles `Administracion`, `Administrador`.
    2. Confirmar Listo para Retirar (`ValidacionDocumentosController::marcarListoParaRetirar`) → roles `Alistamiento`, `Jefe de Alistamiento`.
    3. Asignar Conductor (`AlistamientoController::asignarConductor`) → usuario `conductor_user_id` (con prioridad y enlace `/conductor`).
    4. Entrega del Conductor (`ConductorService`) → roles `Bodega`/`Administrador` (solicitud de herramientas) y `Compras`/`Administrador` (faltantes/repuestos).
    5. Vehículo Disponible en Patio / Solicitud de Herramientas (`AlistamientoController::finalizar`, `InventarioVehiculoController::solicitarEntregaHerramientas`) → roles `Jefe de Patio` y `Vendedor`.
- **Base de datos:**
  - Nueva migración `database/migrations/2026_12_08_132000_create_notifications_and_user_preference.php`: crea tabla estándar `notifications` (UUID PK + morphs) y agrega `recibir_notificaciones_correo` (`boolean`, default `true`) en `users`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_08_132000_create_notifications_and_user_preference.php`
  - `config/notificaciones_erp.php`
  - `app/Models/User.php`
  - `app/Notifications/ErpAlertaNotification.php`
  - `app/Services/NotificacionService.php`
  - `app/Http/Controllers/NotificacionController.php`
  - `app/Http/Middleware/HandleInertiaRequests.php`
  - `routes/web.php`
  - `resources/js/Components/CampanaNotificaciones.vue`
  - `resources/js/Layouts/AuthenticatedLayout.vue`
  - `resources/js/Pages/Notificaciones/Index.vue`
  - `app/Models/ValidacionDocumento.php`, `app/Http/Controllers/ValidacionDocumentosController.php`, `app/Http/Controllers/AlistamientoController.php`, `app/Services/Conductor/ConductorService.php`, `app/Http/Controllers/InventarioVehiculoController.php`
  - `tests/Feature/NotificacionesErpTest.php`
- **Rutas, permisos y seguridad:**
  - `GET /notificaciones` (`notificaciones.index`), `POST /notificaciones/{id}/leer` (`notificaciones.leer`), `POST /notificaciones/leer-todas` (`notificaciones.leer-todas`), `PATCH /notificaciones/preferencia-correo` (`notificaciones.preferencia-correo`), todas bajo `middleware(['auth'])` operando estrictamente sobre `$request->user()->notifications()`.
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ambos ya ejecutados).



---

## 2026-12-08 — Categoría `Particular`: Paso Obligatorio por Alistamiento (Sin Conductor) y Asignación de Patio

- **Resumen funcional:**
  - En `ValidacionDocumentosController::crearVehiculoDesdeExpediente()`, cuando un expediente es de categoría **`particular`**, al aprobar y registrar el pago el vehículo ingresa en estado **`En Alistamiento`** con patio transitorio `Alistamiento`, crea automáticamente su orden en `alistamientos_vehiculos` en estado `'pendiente'` sin conductor (`conductor_user_id = null`, `lugar_retiro = null`) y dispara la notificación al rol **`Alistamiento` / `Jefe de Alistamiento`** vía `NotificacionService`.
  - Mientras permanezca en `En Alistamiento`, el rol **`Vendedor`** no lo ve en su catálogo vendible.
  - En `AlistamientoController::asignarConductor()` se bloquea con `409 Conflict` cualquier intento de asignar conductor a una unidad `particular`.
  - En `Alistamiento/Index.vue`, las unidades `particular` nunca muestran el selector de Conductor ni prioridad de retiro; muestran el badge/banner **`🏠 Vehículo Particular — Ya en instalaciones (No requiere conductor)`**, permitiendo registrar preparación y seleccionar obligatoriamente el **Patio destino** (`id_patio`) para finalizar con el botón **`✅ Finalizar Alistamiento y Habilitar para Venta`**, momento en el que pasa a **`Disponible`** y notifica a `Jefe de Patio` y `Vendedor`.
- **Base de datos:** Sin cambios.
- **Archivos creados o modificados:**
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `app/Http/Controllers/AlistamientoController.php`
  - `resources/js/Pages/Alistamiento/Index.vue`
  - `tests/Feature/ParticularAlistamientoFlujoTest.php`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).



---

## 2026-12-09 — Alistamiento Etapa 1: Inspección Técnica Integral, Catálogos Dinámicos y Órdenes Automáticas a Compras

- **Resumen funcional:**
  - Se implementó la **Subpestaña 1: `Etapa 1 — Inspección y Requerimientos a Compras`** en `Alistamiento/Index.vue` (`Etapa1InspeccionCompras.vue`), organizada en 4 bloques colapsables compactos con contadores de requerimientos y panel lateral en tiempo real:
    1. **Bloque A (Fluidos y Placa):** Cambio de aceite, Refrigerante y Estado de placa (`Buen estado` vs `Mal estado`, generando orden con `tipo_orden = 'placa'` y `proveedor_id = null`).
    2. **Bloque B (Tapicería, Volante, Plásticos y Tapacubos):** Tapicería escalable por piezas y tarifa (`alistamiento_tapiceria_piezas`), Volante con proveedor y valor fijo parametrizable (`alistamiento_servicios_fijos`), Plásticos y Tapacubos (`1` a `4` uds., orden genérica sin proveedor).
    3. **Bloque C (Catálogo Dinámico de Repuestos):** Buscador con autocompletado sobre los 28 repuestos precargados + creación inmediata en BD (`POST /alistamiento/catalogo-repuestos`), exigiendo obligatoriamente el **Estado actual de la llanta** (`Desgastada / Lisa`, `Cortada / Golpeada`, `Faltante / No tiene`, `Caducada`) cuando se selecciona *Llantas exteriores* o *Llanta de emergencia*.
    4. **Bloque D (Catálogo Dinámico de Accesorios):** Misma arquitectura de buscador + creación en BD sobre los 8 accesorios precargados.
  - Al guardar la Etapa 1 (`POST /alistamiento/{vehiculo}/etapa1` vía `AlistamientoEtapa1Service`), se persiste `inspeccion_etapa1`, se sincronizan de forma idempotente las órdenes en `solicitudes_compra_alistamiento` (`origen = 'Alistamiento - Etapa 1'`), se registra en el Kardex (`movimientos_vehiculos`) y se notifica al rol **`Compras`** vía `NotificacionService`.
- **Base de datos:**
  - Migración `database/migrations/2026_12_09_124000_create_alistamiento_etapa1_and_catalogos_tables.php`: crea `catalogo_repuestos_alistamiento`, `alistamiento_tapiceria_piezas` y `alistamiento_servicios_fijos`; agrega `inspeccion_etapa1` y `etapa1_guardada_en` a `alistamientos_vehiculos`; agrega `origen`, `categoria_item`, `tipo_orden`, `proveedor_id` y `monto_estimado` a `solicitudes_compra_alistamiento`.
  - Seeder `database/seeders/CatalogoAlistamientoEtapa1Seeder.php` (registrado en `DatabaseSeeder`).
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_09_124000_create_alistamiento_etapa1_and_catalogos_tables.php`
  - `database/seeders/CatalogoAlistamientoEtapa1Seeder.php`, `database/seeders/DatabaseSeeder.php`
  - `app/Models/CatalogoRepuestoAlistamiento.php`, `app/Models/AlistamientoTapiceriaPieza.php`, `app/Models/AlistamientoServicioFijo.php`
  - `app/Models/AlistamientoVehiculo.php`, `app/Models/SolicitudCompraAlistamiento.php`
  - `app/Services/Alistamiento/AlistamientoEtapa1Service.php`
  - `app/Http/Controllers/AlistamientoController.php`, `app/Http/Controllers/ComprasController.php`
  - `routes/web.php`
  - `resources/js/Components/Alistamiento/Etapa1InspeccionCompras.vue`
  - `resources/js/Pages/Alistamiento/Index.vue`, `resources/js/Pages/Compras/Index.vue`
  - `tests/Feature/AlistamientoEtapa1ComprasTest.php`
- **Rutas nuevas:**
  - `POST /alistamiento/{vehiculo}/etapa1` (`alistamiento.etapa1.guardar`)
  - `POST /alistamiento/catalogo-repuestos` (`alistamiento.catalogo-repuestos.store`)
- **Comandos requeridos en local:** `php artisan migrate --force`, `php artisan db:seed --class=CatalogoAlistamientoEtapa1Seeder --force` y `npm run build` (todos ya ejecutados).



---

## 2026-12-09 — Compras: Vista Agrupada por Vehículo y Saldado Documental Privado (Factura + Comprobante)

- **Resumen funcional:**
  - Se reestructuró `ComprasController@index` y `Compras/Index.vue` para agrupar todas las solicitudes de compra por **`id_vehiculo`** (placa) en tarjetas desplegables tipo acordeón, priorizando los vehículos con mayor cantidad de requerimientos pendientes (`total_pendientes`, `total_saldados`, `monto_total_comprado`), mostrando la alerta destacada `⚠️ X requerimiento(s) de compra pendiente(s)` o el badge verde `✓ Todos los requerimientos saldados`.
  - Se implementó el flujo individual de **Saldado / Registro de Compra** (`POST /compras/{solicitud}/saldar`) exigiendo obligatoriamente **Proveedor**, **Monto real pagado ($)**, **Archivo de Factura (PDF/imagen)** y **Archivo de Comprobante de Pago (PDF/imagen)** (más N.° de factura opcional).
  - Al saldar dentro de `DB::transaction()` con `lockForUpdate()`:
    - Almacena ambos documentos exclusivamente en el **disco privado `local`** (`storage/app/private/compras/{placa}/`, con limpieza ante fallos) y los expone mediante ruta protegida `GET /compras/{solicitud}/archivo/{tipo}` con `X-Content-Type-Options: nosniff`.
    - Suma el `monto_final` al `costo_adquisicion` del vehículo en `vehiculos` y asienta el movimiento en `movimientos_vehiculos` (Kardex).
    - Cuando `total_pendientes` del vehículo llega a `0`, notifica automáticamente al rol **`Alistamiento` / `Jefe de Alistamiento`** vía `NotificacionService`.
- **Base de datos:**
  - Nueva migración `database/migrations/2026_12_09_130000_add_saldado_fields_to_solicitudes_compra_alistamiento.php`: agrega `monto_final`, `numero_factura`, `ruta_factura`, `ruta_comprobante`, `saldado_por_user_id` (FK -> `users.id`) y `fecha_saldado` en `solicitudes_compra_alistamiento`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_09_130000_add_saldado_fields_to_solicitudes_compra_alistamiento.php`
  - `app/Models/SolicitudCompraAlistamiento.php`
  - `app/Http/Controllers/ComprasController.php`
  - `routes/web.php`
  - `resources/js/Pages/Compras/Index.vue`
  - `tests/Feature/ComprasAgrupadoYSaldadoTest.php`
- **Rutas, permisos y seguridad:**
  - `POST /compras/{solicitud}/saldar` (`compras.saldar`) y `GET /compras/{solicitud}/archivo/{tipo}` (`compras.archivo.ver`) bajo `middleware(['auth', 'role:Compras|Administrador'])`, almacenamiento estricto en disco privado `local`.
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ambos ya ejecutados).



---

## 2026-12-09 — Módulo Centralizado de OCR de Comprobantes con Gemini Vision (`ComprobanteOcrService` + `LectorComprobanteForm.vue` + `registro_pagos`)

- **Resumen funcional:**
  - Se creó el servicio desacoplado **`ComprobanteOcrService`** reutilizando el motor `escanear_gemini.cjs` (`gemini-3.8-flash`, `temperature: 0.0`, `responseMimeType: application/json`) con preprocesamiento automático de contraste y nitidez en PHP/GD para fotos borrosas o de cámara móvil.
  - Extrae **Fecha** (`fecha_comprobante`), **Realizado por / Ordenante** (`nombre_pagador`), **N.º de Comprobante / Referencia** (`numero_comprobante`), **Monto** (`monto`) y **Banco/Entidad** (`banco_entidad`), junto con el objeto `confianza` por campo, `campos_dudosos` y `observacion_legibilidad`.
  - Si cualquier campo clave llega con confianza `baja`/`ilegible` o vacío, activa determinísticamente `requiere_revision_manual = true` para alertar y resaltar en amarillo únicamente los campos dudosos sin bloquear al usuario.
  - Se creó el endpoint universal **`POST /ocr/comprobante`** (`ocr.comprobante`, `ComprobanteOcrController@analizar`) y el componente Vue reutilizable **`LectorComprobanteForm.vue`**, integrado inicialmente en el modal de saldado de **Compras** (`Compras/Index.vue` y `ComprasController::saldar`), persistiendo los datos tanto en `solicitudes_compra_alistamiento` como en la nueva tabla centralizada **`registro_pagos`**.
- **Base de datos:**
  - Migraciones `database/migrations/2026_12_09_131500_add_ocr_comprobante_and_registro_pagos_table.php` y `database/migrations/2026_12_09_133000_drop_hora_comprobante_from_compras_and_registro_pagos.php`: agregan `fecha_comprobante`, `nombre_pagador`, `numero_comprobante`, `monto_comprobante`, `banco_comprobante`, `lectura_manual_forzada` y `datos_ocr_comprobante` en `solicitudes_compra_alistamiento` (sin columna de hora), y crean la tabla centralizada `registro_pagos` (PK `id`, FKs `id_vehiculo` -> `vehiculos.id_vehiculo`, `proveedor_id` -> `proveedores.id_proveedor`, `user_id` -> `users.id`).
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_09_131500_add_ocr_comprobante_and_registro_pagos_table.php`
  - `app/Models/RegistroPago.php`, `app/Models/SolicitudCompraAlistamiento.php`
  - `app/Services/ComprobanteOcrService.php`
  - `app/Http/Controllers/ComprobanteOcrController.php`, `app/Http/Controllers/ComprasController.php`
  - `routes/web.php`
  - `resources/js/Components/Comprobantes/LectorComprobanteForm.vue`, `resources/js/Pages/Compras/Index.vue`
  - `tests/Feature/ComprobanteOcrTest.php`
- **Rutas, permisos y seguridad:**
  - `POST /ocr/comprobante` (`ocr.comprobante`) bajo `middleware(['auth'])`; archivos de comprobante y factura conservan almacenamiento privado exclusivo en disco `local`.
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ambos ya ejecutados).



---

## 2026-12-09 — Módulo de Pagos y Costos por Vehículo (`costos_vehiculos` + `CostoVehiculoService` + Comparativa vs. Precio de Venta)

- **Resumen funcional:**
  - Se creó el módulo centralizado **Pagos y Costos por Vehículo** (`CostosVehiculos/Index.vue` y `CostosVehiculos/Show.vue`) para consolidar y auditar el **Costo de Adquisición** + todos los **Gastos Acumulados** (repuestos, taller/mecánica, estética/tapicería/lavado, trámites/matrícula/multas y gastos menores/varios), calculando automáticamente `Costo Total Real = Costo Adquisición + Gastos Acumulados`, comparándolo contra el `Precio de Venta` (final si el vehículo tiene venta cerrada en `ventas`, o sugerido en inventario) y mostrando la **Utilidad Neta ($ y %)**.
  - `CostoVehiculoService` sincroniza de forma idempotente y sin duplicar los gastos saldados en **Compras** (`solicitudes_compra_alistamiento`), **Validación Documental** (transferencia de dominio y generación de matrícula) e **Inventario** (matrícula anual y multas pagadas) hacia `costos_vehiculos`, manteniendo puro `vehiculos.costo_adquisicion` y recalculando automáticamente `vehiculos.gastos_acumulados` (también reflejado en `EstadisticasController`).
  - En `CostosVehiculos/Show.vue` se integró directamente el componente reutilizable **`<LectorComprobanteForm />`** (OCR con Gemini Vision, alertas de baja legibilidad en amarillo y registro en `registro_pagos`), guardando comprobantes y facturas exclusivamente en disco privado `local` y asentando cada alta, edición o eliminación en el Kardex (`movimientos_vehiculos`).
- **Base de datos:**
  - Nueva migración `database/migrations/2026_12_09_140000_create_costos_vehiculos_and_gastos_acumulados.php`: agrega `gastos_acumulados` (`decimal(12,2)`, default `0`) en `vehiculos` y crea `costos_vehiculos` (PK `id`, FKs `id_vehiculo` -> `vehiculos.id_vehiculo`, `user_id` -> `users.id`, `proveedor_id` -> `proveedores.id_proveedor`, índice único por `(id_vehiculo, origen_modulo, referencia_origen_id)`).
  - Seeder actualizado: `database/seeders/RolesAndPermissionsSeeder.php` agrega `ver costos vehiculos` y `gestionar costos vehiculos` a `Administrador`, `Administracion` y `Contabilidad`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_09_140000_create_costos_vehiculos_and_gastos_acumulados.php`
  - `database/seeders/RolesAndPermissionsSeeder.php`
  - `app/Models/CostoVehiculo.php`, `app/Models/vehiculo.php`
  - `app/Services/Costos/CostoVehiculoService.php`
  - `app/Http/Controllers/CostosVehiculoController.php`, `app/Http/Controllers/ComprasController.php`, `app/Http/Controllers/ValidacionDocumentosController.php`, `app/Http/Controllers/InventarioVehiculoController.php`, `app/Http/Controllers/EstadisticasController.php`
  - `app/Services/Inventario/MultasPagosVehiculoService.php`
  - `routes/web.php`
  - `resources/js/Layouts/AuthenticatedLayout.vue`
  - `resources/js/Pages/CostosVehiculos/Index.vue`, `resources/js/Pages/CostosVehiculos/Show.vue`
  - `tests/Feature/CostosVehiculosTest.php`, `tests/Feature/ComprasAgrupadoYSaldadoTest.php`, `tests/Feature/ValidacionTramitesOpcionalesTest.php`, `tests/Feature/InventarioAlertaMatriculaCaducadaTest.php`
- **Rutas, permisos y seguridad:**
  - `GET /costos-vehiculos` (`costos-vehiculos.index`), `GET /costos-vehiculos/{vehiculo}` (`costos-vehiculos.show`), `POST /costos-vehiculos/{vehiculo}` (`costos-vehiculos.store`), `PUT /costos-vehiculos/{vehiculo}/{costo}` (`costos-vehiculos.update`), `DELETE /costos-vehiculos/{vehiculo}/{costo}` (`costos-vehiculos.destroy`) y `GET /costos-vehiculos/{vehiculo}/{costo}/archivo/{tipo}` (`costos-vehiculos.archivo.ver`) protegidas con `middleware(['auth', 'role:Administrador|Administracion|Contabilidad'])`; comprobantes y facturas almacenados exclusivamente en disco privado `local` y servidos con `X-Content-Type-Options: nosniff`.
- **Comandos requeridos en local:** `php artisan migrate --force`, `php artisan db:seed --class=RolesAndPermissionsSeeder --force` y `npm run build` (todos ya ejecutados).



---

## 2026-12-09 — Inventario: Columna Compacta de Posesión Física de Documentación (Administración y Administrador)

- **Resumen funcional:**
  - Se incorporó en el dashboard de **Inventario** (`Inventario.vue`) la columna compacta **`Posesión Docs`**, visible exclusivamente para los roles **Administrador** y **Administración / Administrativo** (y completamente oculta y omitida del payload para `Vendedor`).
  - `InventarioConsultaService` precarga con eager loading (sin consultas N+1) los roles de `usuarioEntrega` y `usuarioRecepcion` de `custodia_documentos_vehiculos` y genera el objeto ligero `posesion_documentos` (`poseedor_nombre`, `poseedor_rol`, `destinatario_nombre`, `estado_posesion`: `'en_posesion' | 'en_transito' | 'sin_registro'`, `documentos_en_posesion`: `['Matrícula', 'RTV']`).
  - Al hacer clic en la celda de **Posesión Docs**, se abre `DetalleVehiculoModal.vue` y se desplaza automáticamente hacia la sección `#sec-custodia-docs` (**Entrega-Recepción de Documentos**).
- **Base de datos:** Sin cambios.
- **Archivos creados o modificados:**
  - `app/Services/Inventario/InventarioConsultaService.php`
  - `resources/js/Pages/Vehiculos/Inventario.vue`
  - `resources/js/Components/Vehiculos/DetalleVehiculoModal.vue`
  - `tests/Feature/InventarioPosesionDocumentosTest.php`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).



---

## 2026-12-09 — Conductor / Compras: Generación de Solicitudes de Compra Individuales por Herramienta Faltante

- **Resumen funcional:**
  - Se reemplazó la creación agrupada en paquete por la sincronización individual idempotente `SolicitudCompraAlistamiento::sincronizarDesdeRecepcion(...)`, aplicada tanto en **Conductor** (`ConductorService`) como en la recepción de **Alistamiento** (`AlistamientoController::registrarRecepcion`).
  - Ahora cada herramienta, accesorio o novedad faltante (ej. *Gata hidráulica / mecánica*, *Llave de ruedas*, *Tapacubos*, *Palancas*, *Llanta de emergencia*, *Sistema Eléctrico*, *Sistema Mecánico*) genera su propia fila independiente en `solicitudes_compra_alistamiento` (`origen = 'Conductor - Recepción'`, `categoria_item`, `items_faltantes => [$item]`, `estado = 'pendiente'`), evitando duplicados si la orden se vuelve a guardar y permitiendo liquidar cada ítem con su propio proveedor, factura y comprobante en `Compras/Index.vue`.
  - La notificación a **Compras** ahora incluye la placa, el conteo exacto de requerimientos individuales y el listado de ítems reportados.
- **Base de datos:** Sin cambios.
- **Archivos creados o modificados:**
  - `app/Models/SolicitudCompraAlistamiento.php`
  - `app/Services/Conductor/ConductorService.php`
  - `app/Http/Controllers/AlistamientoController.php`
  - `tests/Feature/ConductorSistemaMecanicoTest.php`, `tests/Feature/AlistamientoRecepcionComprasTest.php`, `tests/Feature/AlistamientoFlujoTest.php`
- **Comandos requeridos en local:** Ninguno adicional.



---

## 2026-12-09 — Alistamiento Etapa 2: Preparación para la Venta (Lavandería, Pintura, Electrónica y Mecánica) + Catálogos de Proveedores

- **Resumen funcional:**
  - Se incorporó la **Subpestaña 2: `Etapa 2 — Preparación para la Venta`** en `Alistamiento/Index.vue` (`Etapa2PreparacionVenta.vue`) con los 4 bloques vinculados a `id_vehiculo`:
    1. **Lavandería:** Selector conectado a `proveedores_lavanderia` (con tarifa referencial) y liquidación con Factura + Comprobante.
    2. **Pintura (Opcional + Escalable por piezas):** Selector conectado a `proveedores_pintura`, campo `cantidad_piezas`, sugerencia automática `piezas × tarifa_por_pieza` y opción *No requiere pintura*.
    3. **Electrónica (Opcional + Auto-Arrastre Conductor):** Precarga automáticamente los fallos marcados por el Conductor en **Sistema Eléctrico** (incluyendo `Alertas tablero`) y permite saldar con Factura + Comprobante o marcar *Resuelto sin costo externo*.
    4. **Mecánica (Opcional + Auto-Arrastre Conductor):** Precarga automáticamente las novedades marcadas por el Conductor en **Sistema Mecánico** (`Aceite`, `Rulimanes`, `Pastillas de frenos`, `Bandas`, `Embrague`, `Caja`).
  - Cada servicio saldado exige Factura y Comprobante (integrando el componente reutilizable **`<LectorComprobanteForm />`** con Gemini Vision), guarda ambos archivos exclusivamente en disco privado `local` (`storage/app/private/alistamiento/etapa2/{placa}/`), asienta el costo en `costos_vehiculos` (`origen_modulo = 'Alistamiento - Etapa 2'`), recalcula `vehiculos.gastos_acumulados`, inserta en `registro_pagos` y registra el movimiento en el Kardex (`movimientos_vehiculos`).
  - Se integraron las pestañas **Proveedores de Lavandería** y **Proveedores de Pintura** en **Catálogos** (`AdminCatalogosController` y `Admin/Catalogos/Index.vue`), habilitadas para `Administrador` y `Administracion`.
- **Base de datos:**
  - Nueva migración `database/migrations/2026_12_09_143000_create_alistamiento_etapa2_tables.php`: crea `proveedores_lavanderia`, `proveedores_pintura` y `alistamiento_preparacion_servicios` (PK `id`, FKs `id_vehiculo` -> `vehiculos.id_vehiculo`, `orden_alistamiento_id` -> `alistamientos_vehiculos.id_alistamiento`, `proveedor_lavanderia_id` -> `proveedores_lavanderia.id`, `proveedor_pintura_id` -> `proveedores_pintura.id`, `saldado_por_user_id` -> `users.id`, índice único `(id_vehiculo, tipo_servicio)`).
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_09_143000_create_alistamiento_etapa2_tables.php`
  - `app/Models/ProveedorLavanderia.php`, `app/Models/ProveedorPintura.php`, `app/Models/AlistamientoPreparacionServicio.php`
  - `app/Services/Alistamiento/AlistamientoEtapa2Service.php`, `app/Services/Costos/CostoVehiculoService.php`
  - `app/Http/Controllers/AlistamientoController.php`, `app/Http/Controllers/AdminCatalogosController.php`
  - `routes/web.php`
  - `resources/js/Components/Alistamiento/Etapa2PreparacionVenta.vue`, `resources/js/Pages/Alistamiento/Index.vue`, `resources/js/Pages/Admin/Catalogos/Index.vue`, `resources/js/Layouts/AuthenticatedLayout.vue`
  - `tests/Feature/AlistamientoEtapa2PreparacionTest.php`
- **Rutas, permisos y seguridad:**
  - `POST /alistamiento/{vehiculo}/etapa2/configurar` (`alistamiento.etapa2.configurar`) y `POST /alistamiento/{vehiculo}/etapa2/saldar` (`alistamiento.etapa2.saldar`) bajo `role:Alistamiento|Jefe de Alistamiento|Administrador`; `GET /alistamiento/etapa2/servicios/{servicio}/archivo/{tipo}` (`alistamiento.etapa2.archivo.ver`) bajo `role:Alistamiento|Jefe de Alistamiento|Administrador|Administracion|Contabilidad` con `X-Content-Type-Options: nosniff` desde disco privado `local`.
  - Catálogos (`/admin/catalogos`) habilitado para `role:Administrador|Administracion`.
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ambos ya ejecutados).



---

## 2026-12-11 — Inventario (Categoría Nuevos): Escaneo Discreto de Matrícula con IA, Autocompletado de Ficha y Reemplazo Seguro de Placa Temporal

- **Resumen funcional:**
  - Se implementó el flujo exclusivo para vehículos ingresados bajo la categoría **`Nuevos`** (`metodo_ingreso === 'nuevos'`) que nacen con placa temporal (`NVOXXXX`) y ficha técnica parcial:
    - En `Inventario.vue` se muestra un indicador discreto (`Matrícula / ficha pendiente`) debajo de la placa temporal sin añadir columnas ni saturar la tabla, y desaparece automáticamente al completar la matrícula y ficha.
    - Dentro de la ficha del vehículo (`DetalleExpedienteDocumental.vue`), únicamente cuando `metodo_ingreso === 'nuevos'`, el slot de subida de **Matrícula** ofrece el botón compacto **`Subir y Autocompletar Ficha con IA`** (con checkbox activo por defecto).
    - `CompletarFichaMatriculaNuevoService` guarda la matrícula exclusivamente en disco privado `local` (`storage/app/private/documentos/matriculas/{placa}/`), reutiliza `GeminiMatriculaOcrService` para extraer `placa` (normalizada a `^[A-Z]{3}\d{3,4}$`), `chasis`, `motor`, `cilindraje`, `clase`, `pais`, `marca`, `modelo`, `anio`, `color`, `tipo_vehiculo` y `servicio`, rellena únicamente los campos faltantes sin sobrescribir datos ya ingresados, reemplaza atómicamente la placa temporal (`NVOXXXX` -> placa definitiva) en `vehiculos` y en todas las tablas relacionadas dentro de `DB::transaction()`, y asienta el cambio en el Kardex (`movimientos_vehiculos`).
- **Base de datos:** Sin nuevas migraciones (se actualiza en cascada transaccional `id_vehiculo` / `placa` / `placa_referencia` respetando todas las llaves foráneas).
- **Archivos creados o modificados:**
  - `app/Services/Inventario/CompletarFichaMatriculaNuevoService.php`
  - `app/Services/VehiculoIngreso/GeminiMatriculaOcrService.php`
  - `app/Services/Inventario/InventarioConsultaService.php`, `app/Services/Inventario/CustodiaDocumentosService.php`
  - `app/Http/Controllers/InventarioVehiculoController.php`
  - `routes/web.php`
  - `resources/js/Pages/Vehiculos/Inventario.vue`, `resources/js/Components/Vehiculos/DetalleVehiculoModal.vue`, `resources/js/Components/Vehiculos/DetalleExpedienteDocumental.vue`
  - `tests/Feature/InventarioMatriculaNuevoOcrTest.php`
- **Rutas, permisos y seguridad:**
  - `POST /vehiculos/{vehiculo}/matricula-nuevo` (`vehiculos.matricula-nuevo.store`) bajo `middleware(['auth'])`, restringido con `403` exclusivamente a `metodo_ingreso === 'nuevos'`; archivo guardado en disco privado `local` y servido con `X-Content-Type-Options: nosniff`.
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).


---

## 2026-12-11 — Ingreso de Vehículos (Categoría Nuevos): Proveedor y Lugar de Retiro Obligatorios

- **Resumen funcional:**
  - En `resources/js/Pages/Vehiculos/Ingreso.vue`, al seleccionar la categoría **`Nuevo`** (`nuevos`), se habilitó la sección **`Proveedor y Lugar de Retiro`** con el selector obligatorio `Proveedor *` (`form.id_proveedor`, conectado a `props.proveedores` con enlace rápido a `proveedores.index`) y el campo obligatorio `Lugar a retirar el vehículo *` (`form.lugar_retiro`), conservando ambos valores de forma limpia al cambiar entre categorías.
  - En `VehiculoIngresoService::registrarVehiculoNuevo()`, se añadieron las validaciones `id_proveedor` (`required|integer|exists:proveedores,id_proveedor`) y `lugar_retiro` (`required|string|max:255`), persistiendo ambos en `validacion_documentos` (`datos_ingreso` y `lugar_retiro`) y `alistamientos_vehiculos.lugar_retiro` para su propagación automática hacia Validación Documental, Alistamiento, Conductor y `vehiculos`.
- **Base de datos:** Sin nuevas migraciones.
- **Archivos creados o modificados:**
  - `resources/js/Pages/Vehiculos/Ingreso.vue`
  - `app/Services/VehiculoIngreso/VehiculoIngresoService.php`
  - `tests/Feature/VehiculoNuevoPlacaTemporalTest.php`
  - `documentacion.md`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).


---

## 2026-12-11 — Alistamiento Etapa 3: Acabado Final (Pulido, Limpieza de Interiores y Nivel de Combustible) + Catálogos

- **Resumen funcional:**
  - Se añadió la tercera subpestaña **`Etapa 3 — Acabado Final y Combustible`** (`Etapa3AcabadoCombustible.vue`) en el modal de `Alistamiento/Index.vue`, con 3 bloques vinculados a `id_vehiculo`:
    1. **Orden de Pulido (Opcional):** Selector rápido *No requiere pulido* vs. *Requiere pulido*, catálogo de `Proveedores de Pulido` (con tarifa referencial), detalle del trabajo y liquidación con Factura + Comprobante.
    2. **Orden de Limpieza de Interiores (Opcional):** Selector rápido *No requiere limpieza de interiores* vs. *Requiere limpieza de interiores*, catálogo de `Proveedores de Limpieza de Interiores`, observaciones y liquidación con Factura + Comprobante.
    3. **Nivel de Combustible y Alerta Automática a Compras (`< 1/2` tanque):** Medidor visual segmentado (`Reserva`, `1/4 de tanque`, `1/2 tanque`, `3/4 de tanque`, `Tanque lleno`). Cuando se selecciona `Reserva` o `1/4 de tanque`, muestra aviso inmediato y, al guardar (controlado por `alerta_combustible_enviada` para evitar duplicados), genera automáticamente una solicitud pendiente en `solicitudes_compra_alistamiento` (`origen = 'Alistamiento - Etapa 3'`, `categoria_item = 'Combustible'`), dispara notificación de prioridad alta al rol **`Compras`** vía `NotificacionService::enviarARol('Compras', ...)` y asienta el evento en el Kardex (`movimientos_vehiculos`).
  - Cada servicio saldado exige Factura y Comprobante mediante `<LectorComprobanteForm modulo="alistamiento_etapa3" />`, almacena ambos archivos en disco privado `local` (`storage/app/private/alistamiento/etapa3/{placa}/`), registra el costo en `costos_vehiculos` (`origen_modulo = 'Alistamiento - Etapa 3'`), recalcula `vehiculos.gastos_acumulados`, inserta en `registro_pagos` y registra el movimiento en el Kardex.
  - Se agregaron las pestañas **Proveedores de Pulido** y **Proveedores de Limpieza de Interiores** en **Catálogos** (`AdminCatalogosController` y `Admin/Catalogos/Index.vue`).
- **Base de datos:**
  - Migración `database/migrations/2026_12_11_150000_create_alistamiento_etapa3_tables.php`: crea `proveedores_pulido` y `proveedores_limpieza_interiores`, añade `proveedor_pulido_id` y `proveedor_limpieza_interiores_id` a `alistamiento_preparacion_servicios`, y añade `nivel_combustible` y `alerta_combustible_enviada` a `alistamientos_vehiculos`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_11_150000_create_alistamiento_etapa3_tables.php`
  - `app/Models/ProveedorPulido.php`, `app/Models/ProveedorLimpiezaInteriores.php`, `app/Models/AlistamientoPreparacionServicio.php`, `app/Models/AlistamientoVehiculo.php`
  - `app/Services/Alistamiento/AlistamientoEtapa3Service.php`
  - `app/Http/Controllers/AlistamientoController.php`, `app/Http/Controllers/AdminCatalogosController.php`
  - `routes/web.php`
  - `resources/js/Components/Alistamiento/Etapa3AcabadoCombustible.vue`, `resources/js/Pages/Alistamiento/Index.vue`, `resources/js/Pages/Admin/Catalogos/Index.vue`
  - `tests/Feature/AlistamientoEtapa3AcabadoTest.php`
- **Rutas, permisos y seguridad:**
  - `POST /alistamiento/{vehiculo}/etapa3/configurar` (`alistamiento.etapa3.configurar`), `POST /alistamiento/{vehiculo}/etapa3/saldar` (`alistamiento.etapa3.saldar`) y `POST /alistamiento/{vehiculo}/etapa3/combustible` (`alistamiento.etapa3.combustible`) bajo `role:Alistamiento|Jefe de Alistamiento|Administrador`.
  - `GET /alistamiento/etapa3/servicios/{servicio}/archivo/{tipo}` (`alistamiento.etapa3.archivo.ver`) bajo `role:Alistamiento|Jefe de Alistamiento|Administrador|Administracion|Contabilidad`, servido desde disco privado `local` con `X-Content-Type-Options: nosniff`.
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ambos ejecutados).


---

## 2026-12-11 — Alistamiento Etapa 4: Refactorización de Control de Pruebas y Asignación de Patio

- **Resumen funcional:**
  - Se refactorizó el cierre de alistamiento en el componente dedicado `resources/js/Components/Alistamiento/Etapa4CierrePatio.vue`, integrado como la cuarta y última subpestaña (**`Etapa 4 — Control de Pruebas y Patio`**) dentro de `Alistamiento/Index.vue` junto a Etapa 1, Etapa 2 y Etapa 3.
  - Incluye un **resumen informativo rápido** (no bloqueante y clickeable para saltar a cada etapa) del estado de Etapa 1 (requerimientos en Compras), Etapa 2 (servicios sin saldar) y Etapa 3 (acabados y nivel de combustible), conservando el **selector obligatorio de Patio Destino (`id_patio`)** y el **checklist básico de pruebas** arrastrado.
  - Al confirmar **«Finalizar Alistamiento y Asignar Patio»** en `AlistamientoController::finalizar()`, dentro de `DB::transaction()` se actualiza `vehiculos.id_patio` y `id_estado = Disponible`, se cierra la orden, se registra en el Kardex (`movimientos_vehiculos`) y se notifica a `Jefe de Patio` y `Vendedor` que la unidad completó sus 4 etapas de Alistamiento.
- **Archivos creados o modificados:**
  - `resources/js/Components/Alistamiento/Etapa4CierrePatio.vue` (nuevo)
  - `resources/js/Pages/Alistamiento/Index.vue`
  - `app/Http/Controllers/AlistamientoController.php`
  - `documentacion.md`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).


---

## 2026-12-11 — Rediseño Visual del Dashboard de Alistamiento (Progreso Global + Stepper Interactivo de 4 Etapas)

- **Resumen funcional:**
  - Se creó `App\Services\Alistamiento\AlistamientoProgresoService` invocado desde `AlistamientoController@index` (sin consultas N+1, apoyado en `withCount` de compras totales/saldadas/activas) para calcular `progreso_etapas` en cada vehículo:
    - **Porcentaje global (`0%–100%`)** ponderado entre recepción en instalaciones y las 4 etapas de alistamiento.
    - **Estado y checklist visual por etapa** (`completado`, `en_progreso`, `pendiente`) detallando ítems cumplidos vs. pendientes en Etapa 1 (fluidos, placa, estética, compras X/Y), Etapa 2 (Lavandería, Pintura, Electrónica, Mecánica), Etapa 3 (Pulido, Limpieza Interiores y semáforo de Combustible) y Etapa 4 (Asignación de Patio).
  - Se creó el componente visual `resources/js/Components/Alistamiento/TarjetaVehiculoAlistamiento.vue` con cabecera de identificación (miniatura, placa estilo matrícula ecuatoriana, categoría, prioridad y tiempo), barra de progreso global animada (`transition-all duration-500`) y stepper interactivo de 4 mini-tarjetas donde al hacer clic en cualquier etapa se abre directamente esa subpestaña en el modal.
  - Se rediseñaron los 4 KPIs superiores clickeables en `Alistamiento/Index.vue`: *Total en Alistamiento*, *Esperando Retiro Conductor*, *Compras / Servicios Pendientes* y *Listos para Asignar Patio (Etapa 4)*.
- **Archivos creados o modificados:**
  - `app/Services/Alistamiento/AlistamientoProgresoService.php` (nuevo)
  - `app/Http/Controllers/AlistamientoController.php`
  - `resources/js/Components/Alistamiento/TarjetaVehiculoAlistamiento.vue` (nuevo)
  - `resources/js/Pages/Alistamiento/Index.vue`
  - `tests/Feature/AlistamientoEtapa3AcabadoTest.php`
  - `documentacion.md`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).


---

## 2026-12-11 — Ingreso y Validación Documental: Tarjetas de Auditoría Integral Clickeables hacia Portales Oficiales

- **Resumen funcional:**
  - Se actualizaron tanto la vista en vivo `resources/js/Pages/Vehiculos/Ingreso.vue` (`resultadoAuditoria`) como el panel guardado en `ValidacionDocumentos/Show.vue` (`resources/js/Components/ValidacionDocumentos/AuditoriaIntegralPanel.vue`) con `abrirPortalVerificacion()` para que todas las tarjetas de auditoría (**Autority**, **SRI**, **AMT**, **CTE**, **ATM**, **Fiscalía Placa**, **Fiscalía Cédula**, **SUPA**, **SATJE** y **AxisCloud**) abran el portal oficial correspondiente en una nueva pestaña (`noopener,noreferrer`) al hacer clic.
  - Al hacer clic se copia automáticamente al portapapeles la **placa** (o **cédula** en Fiscalía Cédula, SUPA y SATJE) mostrando un aviso temporal (`✓ Placa/Cédula copiada — abriendo portal...`).
  - Las alertas en rojo destacan con `cursor-pointer hover:ring-2 hover:ring-red-400` y el badge **`Verificar en sitio oficial ↗`**; los listados detallados (`<ul>`) incorporan `@click.stop` y `select-text` para poder copiar números de citación/NDD sin disparar apertura accidental.
- **Archivos modificados:**
  - `resources/js/Pages/Vehiculos/Ingreso.vue`
  - `resources/js/Components/ValidacionDocumentos/AuditoriaIntegralPanel.vue`
  - `documentacion.md`
- **Comandos requeridos en local:** `npm run build` (ejecutado).


---

## 2026-12-11 — Catálogos de Proveedores de Alistamiento (Tapicería, Volantes, Placas, Plásticos) + Tarifario por Tipo de Vehículo (Etapa 1 → Compras → Costos)

- **Resumen funcional:**
  - Se amplió el grupo **Alistamiento y Talleres** en **Catálogos** (`AdminCatalogosController` y `Admin/Catalogos/Index.vue`) con 4 nuevos rubros: **Proveedores de Tapicería**, **Proveedores de Volantes**, **Proveedores de Placas** y **Proveedores de Plásticos**, con modalidad principal (`por_orden` vs. `por_pieza`) y `tarifa_base`.
  - Se implementó el **Tarifario Diferenciado por Tipo/Clase de Vehículo** (`proveedor_alistamiento_tarifas` vinculado a `clase_vehiculos.id_clase`), editable en una tabla dinámica dentro del modal de Catálogos para todos los rubros de proveedores de Alistamiento.
  - En **Alistamiento (Etapa 1)** (`AlistamientoEtapa1Service`, `AlistamientoController`, `Etapa1InspeccionCompras.vue`), los bloques de **Placa**, **Tapicería**, **Volante** y **Plásticos** permiten seleccionar un proveedor de Catálogos y calculan en vivo (según `vehiculo.id_clase`, `modalidad_cobro` y `cantidad_piezas`) el monto estimado, enviando `proveedor_alistamiento_id`, `cantidad_piezas`, `modalidad_cobro` y `monto_estimado` a **Compras**.
  - En **Compras** (`ComprasController`, `Compras/Index.vue`), cada solicitud muestra su proveedor preasignado, modalidad, piezas y monto sugerido precargado, permitiendo saldar seleccionando tanto talleres de `proveedores_alistamiento` como proveedores generales (sincronizando el proveedor en `proveedores` al saldar) y registrando automáticamente en `costos_vehiculos` y `vehiculos.gastos_acumulados` con concepto detallado por modalidad y clase de vehículo.
- **Base de datos:**
  - Migración `database/migrations/2026_12_11_190000_create_proveedores_alistamiento_y_tarifas_tables.php`: crea `proveedores_alistamiento` y `proveedor_alistamiento_tarifas` (FK `id_clase` -> `clase_vehiculos.id_clase`) y añade `proveedor_alistamiento_id`, `proveedor_alistamiento_nombre`, `cantidad_piezas` y `modalidad_cobro` a `solicitudes_compra_alistamiento`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_11_190000_create_proveedores_alistamiento_y_tarifas_tables.php`
  - `app/Models/ProveedorAlistamiento.php`, `app/Models/ProveedorAlistamientoTarifa.php`, `app/Models/SolicitudCompraAlistamiento.php`
  - `app/Services/Alistamiento/TarifarioAlistamientoService.php`, `app/Services/Alistamiento/AlistamientoEtapa1Service.php`, `app/Services/Costos/CostoVehiculoService.php`
  - `app/Http/Controllers/AdminCatalogosController.php`, `app/Http/Controllers/AlistamientoController.php`, `app/Http/Controllers/ComprasController.php`
  - `resources/js/Pages/Admin/Catalogos/Index.vue`, `resources/js/Pages/Alistamiento/Index.vue`, `resources/js/Components/Alistamiento/Etapa1InspeccionCompras.vue`, `resources/js/Pages/Compras/Index.vue`
  - `tests/Feature/ProveedoresAlistamientoTarifarioFlujoTest.php`
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ejecutados).


---

## 2026-12-11 — Alistamiento Etapa 1 y Compras: Detalle de Placas Físicas (Cantidad 1/2 y Restauración vs. Fabricación desde cero)

- **Resumen funcional:**
  - En el Bloque A de **Alistamiento Etapa 1** (`Etapa1InspeccionCompras.vue` + `AlistamientoEtapa1Service.php`), al marcar la placa con novedad (`mal_estado`), se habilitaron los controles compactos de **`cantidad_placas`** (`1 placa` vs. `2 placas — Delantera y Posterior`) y **`tipo_trabajo_placa`** (`Restauración`, `Fabricación desde cero` o `Mixto: 1 Restauración + 1 Fabricación desde cero` cuando son 2 placas).
  - Si el proveedor de Placas seleccionado cobra `por_pieza`, el estimador multiplica automáticamente `cantidad_placas × precio_unitario` (tarifa por clase de vehículo o tarifa base).
  - En **Compras** (`ComprasController.php` + `Compras/Index.vue`), la solicitud generada describe explícitamente la cantidad y el tipo de trabajo (ej. *"Placas físicas (2 placas: 1 Restauración + 1 Fabricación desde cero)"*), mostrando badges dedicados tanto en la lista desplegable como en el modal de liquidación.
- **Base de datos:**
  - Migración `database/migrations/2026_12_11_193000_add_placa_detalle_to_alistamiento_y_compras_tables.php`: añade `cantidad_placas` (`unsignedTinyInteger`) y `tipo_trabajo_placa` (`varchar(40)`) en `alistamientos_vehiculos` y `solicitudes_compra_alistamiento`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_11_193000_add_placa_detalle_to_alistamiento_y_compras_tables.php`
  - `app/Models/AlistamientoVehiculo.php`, `app/Models/SolicitudCompraAlistamiento.php`
  - `app/Services/Alistamiento/AlistamientoEtapa1Service.php`, `app/Http/Controllers/ComprasController.php`
  - `resources/js/Components/Alistamiento/Etapa1InspeccionCompras.vue`, `resources/js/Pages/Compras/Index.vue`
  - `tests/Feature/ProveedoresAlistamientoTarifarioFlujoTest.php`, `documentacion.md`
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ejecutados).


---

### 2026-12-11 — Alistamiento Etapa 1, Catálogos y Compras: Diferenciación de Piezas de Tapicería vs. Piezas de Esponja
- **Resumen funcional:** En el Bloque B (*Tapicería*) de la Etapa 1 de Alistamiento se incorporó un segundo campo numérico independiente para **Número de piezas de esponja** (`piezas_esponja`) justo debajo de **Número de piezas de tapicería** (`tapiceria_cantidad_piezas`). En Catálogos (*Proveedores de Tapicería*) se habilitó la configuración opcional de tarifas diferenciadas para pieza de esponja tanto a nivel base (`tarifa_esponja_base`) como por clase de vehículo (`precio_esponja`), aplicando la fórmula `(piezas_tapiceria × tarifa_tapiceria) + (piezas_esponja × tarifa_esponja)` (con respaldo a la tarifa de tapicería cuando no se defina una tarifa específica de esponja). La orden generada en **Compras** muestra el desglose explícito (ej. `"Tapicería: 3 piezas tapicería + 2 piezas esponja (SUV)"`) y al saldarse registra dicho concepto detallado en `costos_vehiculos` y `vehiculos.gastos_acumulados`.
- **Base de datos:**
  - Migración `database/migrations/2026_12_11_194500_add_esponja_fields_to_alistamiento_y_tarifas_tables.php`: agrega `tarifa_esponja_base` (`decimal(10,2)`, nullable) en `proveedores_alistamiento`, `precio_esponja` (`decimal(10,2)`, nullable) en `proveedor_alistamiento_tarifas`, y `piezas_esponja` (`unsignedInteger`, default `0`) en `alistamientos_vehiculos` y `solicitudes_compra_alistamiento` (con guardas `Schema::hasTable` / `Schema::hasColumn`).
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_11_194500_add_esponja_fields_to_alistamiento_y_tarifas_tables.php`
  - `app/Models/ProveedorAlistamiento.php`, `app/Models/ProveedorAlistamientoTarifa.php`, `app/Models/AlistamientoVehiculo.php`, `app/Models/SolicitudCompraAlistamiento.php`
  - `app/Http/Controllers/AdminCatalogosController.php`, `app/Services/Alistamiento/TarifarioAlistamientoService.php`, `app/Services/Alistamiento/AlistamientoEtapa1Service.php`, `app/Http/Controllers/ComprasController.php`
  - `resources/js/Pages/Admin/Catalogos/Index.vue`, `resources/js/Components/Alistamiento/Etapa1InspeccionCompras.vue`, `resources/js/Pages/Compras/Index.vue`
  - `tests/Feature/ProveedoresAlistamientoTarifarioFlujoTest.php`
- **Rutas, permisos y seguridad:** Sin nuevas rutas ni permisos; las facturas y comprobantes al saldar en Compras continúan almacenándose en el disco privado `local`.
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ejecutados).


---

### 2026-12-12 — Navbar Adaptativo (Plano vs. Agrupado) y Bloqueo de "Mis Ventas" para Administración
- **Resumen funcional:**
  1. Se revocó/ocultó el módulo **Mis Ventas** para el rol `Administracion` (y alias legados `Administrativo` / `Administración`), protegiendo además el grupo de rutas `/mis-ventas` en `routes/web.php` mediante middleware `role_or_permission:Vendedor|Jefe de Patio|Administrador|vender vehiculo|reservar vehiculo` para bloquear el acceso directo por URL con HTTP `403`.
  2. Se implementó lógica adaptativa en `resources/js/Layouts/AuthenticatedLayout.vue` (escritorio y menú móvil): los roles con `<= 6` módulos secundarios visibles (como `Administracion`, `Vendedor`, `Jefe de Patio`, `Alistamiento`, `Conductor`, `Bodega`, `Compras` y `Contabilidad`) muestran cada módulo como pestaña independiente directa (`<NavLink>` / `<ResponsiveNavLink>`) sin comprimirlos en dropdowns por categoría; los roles con `> 6` módulos secundarios visibles (`Administrador`) conservan la agrupación en dropdowns desplegables.
- **Base de datos:** Sin nuevas migraciones; se actualizó el seeder `database/seeders/RolesAndPermissionsSeeder.php`.
- **Archivos creados o modificados:**
  - `database/seeders/RolesAndPermissionsSeeder.php`
  - `routes/web.php`
  - `app/Http/Controllers/MisVentasController.php`
  - `resources/js/Layouts/AuthenticatedLayout.vue`
  - `tests/Feature/AdministracionMisVentasAccesoTest.php`
- **Rutas, permisos y seguridad:** Todas las rutas `mis-ventas.*` quedaron protegidas por middleware `role_or_permission:Vendedor|Jefe de Patio|Administrador|vender vehiculo|reservar vehiculo` y verificación en `MisVentasController::puedeUsarModuloVentas()`.
- **Comandos requeridos en local:** `php artisan db:seed --class=RolesAndPermissionsSeeder`, `php artisan permission:cache-reset` y `npm run build` (ejecutados).


---

### 2026-12-12 — Rediseño Guiado de Validación de Documentos (Stepper de 3 Pasos + Sidebar en 2 Grupos)
- **Resumen funcional:** Se reorganizó visualmente `resources/js/Pages/ValidacionDocumentos/Show.vue` en un flujo guiado y progresivo separando el **Flujo Principal Obligatorio (3 Pasos)** de los **Módulos de Seguimiento / Opcionales**:
  1. **Stepper Interactivo Superior (3 Pasos):** `Paso 1: Documentación y Análisis` → `Paso 2: Aprobación / Rechazo` → `Paso 3: Pagos y Comprobantes`, con estados visuales (`✓` completado, `!` alerta/rechazo, badge `Paso Actual`) y navegación directa.
  2. **Enfoque Progresivo:** El paso activo se resalta con `ring-2 ring-yellow-400 border-yellow-500` y badge `Paso Actual`; los pasos ya completados muestran un resumen compacto colapsable con botón *Ver / Editar detalle* para evitar saturación visual.
  3. **Barra Lateral (`Sticky Sidebar`) en 2 Grupos:** **Grupo A · Flujo Principal (1–3)** y **Grupo B · Seguimiento / Opcional** (*Resumen y Datos de Ingreso*, *Firmas y Contrato* con aviso de no requerido para *Firma directa* / *Propio*, *Trámites Opcionales*, y *Llaves y Retiro* para *Empresa* / *Nuevos*), con indicadores `✓`, `●`, `!` y `—`.
- **Base de datos:** Sin cambios de esquema; se conservaron intactos todos los endpoints, props, permisos y reglas por categoría (`particular`, `empresa`, `nuevos`) de `ValidacionDocumentosController`.
- **Archivos creados o modificados:**
  - `resources/js/Pages/ValidacionDocumentos/Show.vue`
- **Rutas, permisos y seguridad:** Sin nuevas rutas; todos los archivos (matrícula, CUV, RTV, comprobantes y trámites opcionales) permanecen en almacenamiento privado (`local`) servidos mediante rutas protegidas con `auth`.
- **Comandos requeridos en local:** `npm run build` (ejecutado).


---

### 2026-12-12 — Validación Documental: Normalización Posicional Estricta de Placas (`0` vs `O`) y Corrección Manual de Lectura IA
- **Resumen funcional:**
  1. Se reforzó el prompt de Gemini Vision (matrícula en `GeminiMatriculaOcrService` y CUV en `ValidacionDocumentosController`) con la regla estricta de placa ecuatoriana: 3 letras iniciales (`0 → O`) seguidas de 3 o 4 números (`O → 0`).
  2. Se amplió la normalización posicional obligatoria en `GeminiMatriculaOcrService::normalizarPlacaEcuatoriana()` (`0→O, 1→I, 8→B, 5→S, 2→Z` en posiciones 0–2; `O→0, D→0, Q→0, I→1, L→1, B→8, S→5, Z→2` desde la posición 3 en adelante) y se persiste la placa ya normalizada en `datos_documento['placa']` antes de consultar fuentes oficiales o evaluar discrepancias.
  3. Se añadió el endpoint `PATCH /validacion-documentos/{validacion}/corregir-lectura-ia` (`ValidacionDocumentosController::corregirLecturaMatricula` + `AuditoriaVehicularService::reAuditarConLecturaCorregida`) y los controles inline en `ValidacionDocumentos/Show.vue` (banner de discrepancia) y `DatosExtraidosPanel.vue` (tabla *Matrícula vs Axis*) con botón **"Corregir lectura IA"**, normalización posicional en vivo, **"Guardar corrección y re-auditar"** y botón rápido de 1 clic **"Usar placa ingresada en el expediente"**.
- **Base de datos:** Sin cambios de esquema; actualiza los campos JSON cifrados `datos_documento`, `datos_oficiales`, `comparacion`, `resumen_auditoria` y `alertas_criticas` en `validacion_documentos`.
- **Archivos creados o modificados:**
  - `app/Services/VehiculoIngreso/GeminiMatriculaOcrService.php`
  - `app/Services/VehiculoIngreso/AuditoriaVehicularService.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `routes/web.php`
  - `resources/js/Components/ValidacionDocumentos/DatosExtraidosPanel.vue`
  - `resources/js/Pages/ValidacionDocumentos/Show.vue`
  - `tests/Feature/CorregirLecturaPlacaIaTest.php`
- **Rutas, permisos y seguridad:** Nueva ruta `PATCH /validacion-documentos/{validacion}/corregir-lectura-ia` (`validacion-documentos.corregir-lectura-ia`) bajo middleware `auth` y estado `pendiente`.
- **Comandos requeridos en local:** `npm run build` (ejecutado).


---

### 2026-12-12 — Validación de Documentos: Integración de Lector IA de Comprobantes (`LectorComprobanteForm`) y Sincronización con Pagos y Costos
- **Resumen funcional:** Se integró el componente compartido `resources/js/Components/Comprobantes/LectorComprobanteForm.vue` (el mismo de Compras conectado a `route('ocr.comprobante')`) dentro de `GestionPagosCard.vue` en **Validación de Documentos** para pagos **De contado**, **Por cuotas** y **Abonos adicionales**. Al adjuntar el comprobante, Gemini Vision autocompleta fecha, ordenante, N.º de comprobante, banco y monto (resaltando campos dudosos en amarillo si hay baja legibilidad). Al guardar, los metadatos OCR y el comprobante privado se guardan en `pagos_vehiculos` y se sincronizan automáticamente e idempotentemente hacia `costos_vehiculos` (`origen_modulo = 'Validación Documental'`, `categoria = 'Adquisición de Vehículo'`), excluyendo esa categoría de `vehiculos.gastos_acumulados` para no duplicar `costo_adquisicion`.
- **Base de datos:**
  - Migración `database/migrations/2026_12_12_100000_add_ocr_columns_to_pagos_vehiculos_table.php`: agrega `fecha_comprobante`, `nombre_pagador`, `numero_comprobante`, `banco_comprobante`, `lectura_manual_forzada` y `datos_ocr_comprobante` en `pagos_vehiculos` (con guardas `Schema::hasTable` / `Schema::hasColumn`).
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_12_100000_add_ocr_columns_to_pagos_vehiculos_table.php`
  - `app/Models/PagoVehiculo.php`
  - `app/Services/Costos/CostoVehiculoService.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `resources/js/Components/ValidacionDocumentos/GestionPagosCard.vue`
  - `tests/Feature/ValidacionDocumentosPagoOcrCostosTest.php`
- **Rutas, permisos y seguridad:** Reutiliza `POST /ocr/comprobante` (`ocr.comprobante`) y las rutas existentes de pago; los comprobantes permanecen en almacenamiento privado (`local` / `r2`, nunca `public`) servidos con `auth` y cabecera `X-Content-Type-Options: nosniff`.
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ejecutados).


---

### 2026-12-14 — Auditoría SRI: Extracción y Visualización de Fechas de Transferencias de Dominio
- **Resumen funcional:** Al consultar `/consultaPagos/obtenerPorPlacaCampvCpn` en el SRI (`scripts/auditoria/sri.cjs`), además de contabilizar `total_transferencias` cuyo `tipoDeuda` incluye `TRANSFERENCIA DE DOMINIO`, ahora se extrae `fechaDePago` en `fechas_transferencias` (ordenadas descendentemente y sin duplicados vacíos). `AuditoriaVehicularService::procesarTransferenciasSri()` expone `fechas_transferencias` dentro de `propietarios` (con respaldo de conteo si `total_transferencias` llegara en 0), y las vistas `Ingreso.vue` y `AuditoriaIntegralPanel.vue` renderizan cada fecha como badge compacto en la tarjeta de *Historial de Propietarios / Traspasos*.
- **Base de datos:** Sin cambios de esquema; el arreglo se almacena dentro del JSON cifrado `resumen_auditoria.propietarios`.
- **Archivos creados o modificados:**
  - `scripts/auditoria/sri.cjs`
  - `auditoria_completa.cjs`
  - `app/Services/VehiculoIngreso/AuditoriaVehicularService.php`
  - `resources/js/Pages/vehiculos/Ingreso.vue`
  - `resources/js/Components/ValidacionDocumentos/AuditoriaIntegralPanel.vue`
  - `tests/Feature/SriTransferenciasDominioFechasTest.php`
- **Rutas, permisos y seguridad:** Sin cambios en rutas ni permisos.
- **Comandos requeridos en local:** `npm run build` (ejecutado).


---

### 2026-12-14 — Validación de Documentos: CUV Obligatorio para Categoría `Particular`
- **Resumen funcional:** Se implementó la obligatoriedad estricta del **CUV (Certificado Único Vehicular)** exclusivamente para expedientes de categoría **`Particular`**, manteniendo su carácter opcional para **`Empresa`** y **`Nuevos`**:
  - **Backend (`ValidacionDocumentosController::decidir`):** Bloquea tanto `aprobada` como `rechazada` con error de validación (`cuv`) si `categoria_ingreso === 'particular'` y `ruta_cuv` está vacío/nulo.
  - **Frontend (`DecisionHumanaCard.vue` y `Show.vue`):** Muestra el badge **`Obligatorio para Particular`** (o **`✓ CUV Cargado`**), deshabilita ambos botones (**Aprobar documento** y **Rechazar documento**) mediante `faltaCuvObligatorio` y muestra un aviso de bloqueo con scroll rápido hacia el bloque del CUV; al subir y analizar el CUV se desbloquean automáticamente.
- **Base de datos:** Sin cambios de esquema; el CUV continúa almacenándose en disco privado (`local` / `r2`, nunca `public`).
- **Archivos creados o modificados:**
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `resources/js/Components/ValidacionDocumentos/DecisionHumanaCard.vue`
  - `resources/js/Pages/ValidacionDocumentos/Show.vue`
  - `tests/Feature/CuvObligatorioParticularTest.php`
- **Rutas, permisos y seguridad:** Sin nuevas rutas; validación aplicada en el servidor sobre `PATCH /validacion-documentos/{validacion}`.
- **Comandos requeridos en local:** `npm run build` (ejecutado).


---

### 2026-12-14 — Lectura OCR y Auditoría Comparativa: Lugar de Matriculación y Lugar de Emisión del CUV
- **Resumen funcional:**
  1. Se amplió el prompt de Gemini Vision en `GeminiMatriculaOcrService` para extraer `lugar_matricula` de la matrícula física, guardarlo en `validacion_documentos.lugar_matricula` (y propagarlo a `vehiculos.lugar_matricula` al crear el vehículo) y mostrarlo en el resumen de auditoría de `Ingreso.vue`.
  2. Se amplió el prompt y procesamiento del escáner de CUV en `ValidacionDocumentosController::escanearYCompararCuv()` para extraer `lugar_matricula` (guardado en `lugar_matricula_cuv` y comparado activamente contra el de la matrícula física en la tabla *Matrícula vs. CUV* con normalización de tildes, mayúsculas y prefijos de localidad) y `lugar_emision_cuv` (guardado en `lugar_emision_cuv` y mostrado como dato informativo neutro en `DecisionHumanaCard.vue`).
- **Base de datos:**
  - Migración `database/migrations/2026_12_14_160000_add_lugar_matricula_and_cuv_fields_to_validacion_y_vehiculos.php`: agrega `lugar_matricula`, `lugar_matricula_cuv` y `lugar_emision_cuv` (`string(180)`, nullable) en `validacion_documentos` y `vehiculos` (con guardas `Schema::hasTable` / `Schema::hasColumn`).
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_14_160000_add_lugar_matricula_and_cuv_fields_to_validacion_y_vehiculos.php`
  - `app/Models/ValidacionDocumento.php`, `app/Models/vehiculo.php`
  - `app/Services/VehiculoIngreso/GeminiMatriculaOcrService.php`, `app/Services/VehiculoIngreso/AuditoriaVehicularService.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `resources/js/Pages/vehiculos/Ingreso.vue`, `resources/js/Components/ValidacionDocumentos/DecisionHumanaCard.vue`
  - `tests/Feature/LugarMatriculaYCuvTest.php`
- **Rutas, permisos y seguridad:** Sin nuevas rutas; archivos CUV y matrícula se mantienen en almacenamiento privado (`local` / `r2`).
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ejecutados).


---

### 2026-12-14 — Refinamiento OCR `lugar_matricula` (Tabla `.:Historia de Cambios:.` + Normalización de Ciudad/Cantón)
- **Resumen funcional:** Se afinó el prompt de Gemini Vision tanto en `GeminiMatriculaOcrService` (Matrícula) como en `ValidacionDocumentosController::escanearYCompararCuv()` (CUV) para leer la tabla `.:Historia de Cambios:.` (fila más reciente cuyo `TIPO` contenga `MATRICULACION`, columna `INSTITUCIÓN`) y mantener la extracción informativa de `lugar_emision_cuv`. Se añadió `GeminiMatriculaOcrService::normalizarLugarMatricula()` para extraer el cantón/ciudad limpio en mayúsculas (ej. `"DTM-DIRECCIÓN DE TRÁNSITO TRANSPORTE Y MOVILIDAD DE AMBATO"` → `"AMBATO"`, `AMT` → `QUITO`, `ATM` → `GUAYAQUIL`, `EMOV` → `CUENCA`) antes de guardar y comparar Matrícula vs. CUV.
- **Base de datos:** Sin cambios de esquema.
- **Archivos creados o modificados:**
  - `app/Services/VehiculoIngreso/GeminiMatriculaOcrService.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `tests/Feature/LugarMatriculaYCuvTest.php`
- **Rutas, permisos y seguridad:** Sin cambios.


---

### 2026-12-14 — Inventario: Alerta Post-Venta de Traspaso a los 30 Días y Verificación con `propietario.cjs`
- **Resumen funcional:** Se implementó el seguimiento post-venta para vehículos vendidos bajo **Contrato Propio** (`Contrato de compra y venta`, `Contrato directo`, `Doble contrato`, `Propietario`, `Propio`, excluyendo `Poder`, `Contrato de mandato` y `Firma directa`): cuando el vehículo está en estado `Vendido` / `Entregado`, han transcurrido `>= 30` días desde su fecha de venta y aún no tiene `traspaso_propietario_verificado = true`, se muestra en `Inventario.vue` (para `Administrador` y `Administración`) el badge clickeable **`⚠ Verificar traspaso (Xd vendido)`**. Al abrir `VerificarTraspasoModal.vue`, se ejecuta `scripts/auditoria/propietario.cjs` en servidor (timeout 15s), muestra el propietario oficial frente al comprador registrado y permite confirmar **"✓ Confirmar: Ya es otra persona"**, registrando la verificación en `vehiculos` y en el Kardex (`movimientos_vehiculos`) y eliminando la alerta definitivamente.
- **Base de datos:**
  - Migración `database/migrations/2026_12_14_170000_add_traspaso_postventa_columns_to_vehiculos_table.php`: agrega `traspaso_propietario_verificado` (`boolean`, default `false`), `traspaso_verificado_at` (`timestamp`, nullable), `traspaso_verificado_por_user_id` (`unsignedBigInteger`, nullable, FK `users.id`) y `ultimo_propietario_consultado` (`string(180)`, nullable) en `vehiculos`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_14_170000_add_traspaso_postventa_columns_to_vehiculos_table.php`
  - `app/Models/vehiculo.php`
  - `scripts/auditoria/propietario.cjs`
  - `app/Services/Inventario/InventarioConsultaService.php`
  - `app/Http/Controllers/InventarioVehiculoController.php`
  - `routes/web.php`
  - `resources/js/Components/Vehiculos/VerificarTraspasoModal.vue`
  - `resources/js/Pages/vehiculos/Inventario.vue`
  - `tests/Feature/AlertaTraspasoPostventaTest.php`
- **Rutas, permisos y seguridad:** Nuevas rutas `POST /vehiculos/{vehiculo}/consultar-propietario-postventa` y `POST /vehiculos/{vehiculo}/confirmar-traspaso-propietario` bajo `auth` y validación de rol `Administrador` / `Administración`.
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ejecutados).


---

### 2026-12-14 — Traslado de Generación de Matrícula y Transferencia de Dominio a Inventario (Exclusivo Administración)
- **Resumen funcional:**
  1. Se retiró el bloque de **Trámites Opcionales** de `ValidacionDocumentos/Show.vue` (conservando intactos los métodos backend históricos en `ValidacionDocumentosController`).
  2. Se creó el panel administrativo `SeccionTramitesAdministrativos.vue` en **Inventario** (`DetalleVehiculoModal.vue` e `Inventario.vue`), visible únicamente para **`Administración`** y **`Administrador`**:
     - Permite solicitar y saldar **Generación de Matrícula** y **Transferencia de Dominio** mediante `<LectorComprobanteForm />`, guardando comprobantes en disco privado `local`, registrando el gasto en **Pagos y Costos** (`costos_vehiculos`), actualizando automáticamente el tipo de contrato a `Propio` al saldar matrícula y asentando el movimiento en el Kardex.
     - Al solicitar **Generación de Matrícula**, habilita el bloque **`Subir / Actualizar Archivo de Matrícula`** en disco privado `local` con descarga segura.
     - Al tener solicitada **Transferencia de Dominio** o **Generación de Matrícula**, muestra el badge clickeable **`⚠ Verificar propietario (Trámite)`** y reutiliza `VerificarTraspasoModal.vue` en modo `compra_concesionario` (`scripts/auditoria/propietario.cjs` vía `exec()`) para confirmar **`"✓ Confirmar: El propietario ya somos nosotros"`**, eliminando la alerta al instante y registrándolo en el Kardex.
- **Base de datos:**
  - Migración `database/migrations/2026_12_14_190000_add_tramites_inventario_columns_to_vehiculos_table.php`: agrega `solicitar_matricula`, `matricula_tramite_saldada`, `monto_tramite_matricula`, `ruta_comprobante_tramite_matricula`, `matricula_actualizada_at`, `ruta_matricula_actualizada`, `solicitar_transferencia`, `transferencia_tramite_saldada`, `monto_tramite_transferencia`, `ruta_comprobante_tramite_transferencia`, `transferencia_empresa_verificada`, `transferencia_empresa_verificada_at` y `propietario_empresa_confirmado` en `vehiculos` (con guardas `Schema::hasColumn`).
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_14_190000_add_tramites_inventario_columns_to_vehiculos_table.php`
  - `app/Models/vehiculo.php`, `app/Services/Inventario/InventarioConsultaService.php`, `app/Http/Controllers/InventarioVehiculoController.php`, `routes/web.php`
  - `resources/js/Pages/ValidacionDocumentos/Show.vue`
  - `resources/js/Components/Vehiculos/SeccionTramitesAdministrativos.vue`, `resources/js/Components/Vehiculos/VerificarTraspasoModal.vue`, `resources/js/Components/Vehiculos/DetalleVehiculoModal.vue`, `resources/js/Pages/vehiculos/Inventario.vue`
  - `tests/Feature/TramitesAdministrativosInventarioTest.php`
- **Rutas, permisos y seguridad:** Nuevas rutas `PATCH /vehiculos/{vehiculo}/tramites-admin/configurar`, `POST /vehiculos/{vehiculo}/tramites-admin/saldar`, `GET /vehiculos/{vehiculo}/tramites-admin/{tipo}/comprobante` y `POST /vehiculos/{vehiculo}/confirmar-propietario-empresa` bajo `auth` y restricción exclusiva a `Administrador` / `Administración`; todos los comprobantes y matrículas se almacenan en disco privado `local`.
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ejecutados).


---

### 2026-12-14 — Forma de Pago en Ingreso Particular y Precarga en Validación de Documentos
- **Resumen funcional:**
  1. En **Ingreso de Vehículos** (`Ingreso.vue` y `VehiculoIngresoService.php`), se agregó un selector obligatorio de **Forma de Pago** (`De contado`, `Crédito`, `Cuotas de contado`) visible exclusivamente para la categoría **`Particular`**, junto al campo **Costo de Adquisición** (tanto en el flujo con auditoría como en el formulario manual). Al cambiar a `Empresa` o `Nuevos` se oculta y limpia el campo.
  2. El valor elegido se valida en servidor (`required` solo para `particular`) y se persiste en `validacion_documentos.forma_pago` y en `datos_ingreso`.
  3. En **Validación de Documentos** (`GestionPagosCard.vue` y `ValidacionDocumentosController.php`), los expedientes de categoría **`Particular`** precargan automáticamente la forma de pago definida en el ingreso mostrando un resumen claro (`"Forma de pago definida en ingreso: ..."`) junto con un botón discreto **`✎ Cambiar`** para corregir errores de captura sin afectar a las categorías `Empresa` ni `Nuevos`.
  4. `ValidacionDocumentosController::registrarFormaPago()` acepta `cuotas_contado` y lo normaliza internamente a `cuotas` para mantener total compatibilidad con `PagoVehiculo` y `CostoVehiculoService`.
- **Base de datos:** Sin migraciones nuevas (se reutilizó la columna existente `validacion_documentos.forma_pago`).
- **Archivos creados o modificados:**
  - `resources/js/Pages/vehiculos/Ingreso.vue`
  - `app/Services/VehiculoIngreso/VehiculoIngresoService.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `resources/js/Components/ValidacionDocumentos/GestionPagosCard.vue`
  - `tests/Feature/FormaPagoIngresoParticularTest.php`
- **Rutas, permisos y seguridad:** Sin cambios de rutas; comprobantes de pago continúan almacenándose exclusivamente en disco privado `local`.
- **Comandos requeridos en local:** `npm run build` (ejecutado).


---

### 2026-12-14 — Descuento por Multas en Ingreso Particular y Detalle de Inventario
- **Resumen funcional:**
  1. En **Ingreso de Vehículos** (`Ingreso.vue`), exclusivamente para la categoría **`Particular`**, se agregó el checkbox **`"¿Existe descuento por multas?"`** justo después de **Costo de Adquisición**. Al marcarlo, se despliega el campo numérico **Valor del descuento por multas ($)** con precarga opcional desde el total de deudas detectado en auditoría (`resultadoAuditoria.total_deudas`); al desmarcarlo o cambiar a `Empresa`/`Nuevos` se resetea automáticamente.
  2. Se validó y normalizó en `VehiculoIngresoService::registrarIngreso()` (`descuento_multas` obligatorio cuando `tiene_descuento_multas` es `true` en `particular`, y `false`/`0.00` en caso contrario), trasladándolo también desde `validacion_documentos.datos_ingreso` hacia `vehiculos` al crear el vehículo en `ValidacionDocumentosController::crearVehiculoDesdeExpediente()`.
  3. En la ficha de detalle del vehículo (`DetalleInformacionGeneral.vue`), se muestra el badge **Descuento por multas aplicado** junto al Precio de adquisición para usuarios con acceso a datos financieros (oculto para `Vendedor` en `InventarioConsultaService.php`).
- **Base de datos:**
  - Migración `database/migrations/2026_12_14_215000_add_descuento_multas_columns_to_vehiculos_table.php`: agrega `tiene_descuento_multas` (`boolean`, default `false`) y `descuento_multas` (`decimal(10, 2)`, default `0.00`) en `vehiculos` con guardas `Schema::hasColumn`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_14_215000_add_descuento_multas_columns_to_vehiculos_table.php`
  - `app/Models/vehiculo.php`
  - `app/Services/VehiculoIngreso/VehiculoIngresoService.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `app/Services/Inventario/InventarioConsultaService.php`
  - `resources/js/Pages/vehiculos/Ingreso.vue`
  - `resources/js/Components/Vehiculos/DetalleInformacionGeneral.vue`
  - `tests/Feature/DescuentoMultasIngresoParticularTest.php`
- **Rutas, permisos y seguridad:** Sin cambios de rutas; datos financieros del descuento ocultos para el rol `Vendedor`.
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ejecutados).


---

### 2026-12-14 — Inclusión Automática de Descuento por Multas en Generar Constancia (.docx y Vista Previa)
- **Resumen funcional:**
  1. En **Validación de Documentos** (`ValidacionDocumentosController::show()`), se envían a la vista `tiene_descuento_multas`, `descuento_multas`, `saldo_neto_vendedor`, `detalle_multas_auditoria` (citaciones detectadas en `resumen_auditoria`) y `clausulas_pago_constancia` (desglose ordinal de pagos + rubro de retención por multas cuando aplica).
  2. En `ValidacionDocumentosController::generarConstancia()`, cuando `tiene_descuento_multas` está activo y `descuento_multas > 0`, se inyectan automáticamente en la cláusula `CUARTA` del `.docx` generado los ítems ordinales de pago y la cláusula de retención por concepto de descuento de multas de tránsito con monto en números y letras en mayúsculas. Si no existe descuento por multas, el texto del `.docx` se conserva intacto.
  3. En `GenerarConstanciaModal.vue`, se incorporó la tarjeta **"Resumen automático de pagos para la constancia"** mostrando el total pactado, los pagos/abonos, el rubro destacado **Descuento / Retención por Multas de Tránsito** (`-$XX.XX`), el saldo líquido al vendedor y un listado colapsable de citaciones detectadas en la auditoría.
- **Base de datos:** Sin migraciones nuevas (reutiliza `vehiculos.tiene_descuento_multas`, `vehiculos.descuento_multas` y `validacion_documentos.resumen_auditoria`).
- **Archivos creados o modificados:**
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `resources/js/Components/ValidacionDocumentos/GenerarConstanciaModal.vue`
  - `tests/Feature/DescuentoMultasIngresoParticularTest.php`
- **Rutas, permisos y seguridad:** Sin cambios de rutas; el contrato `.docx` generado continúa almacenándose exclusivamente en almacenamiento privado.
- **Comandos requeridos en local:** `npm run build` (ejecutado).


---

### 2026-12-15 — Extracción de Beneficiario con Gemini OCR y Detalle de Pagos `De Contado` en Constancia (.docx)
- **Resumen funcional:**
  1. Se incorporó el campo **`beneficiario`** al motor OCR de comprobantes (`ComprobanteOcrService.php`) con instrucción explícita para distinguir al beneficiario/receptor del ordenante/pagador, y se agregó el input editable **Beneficiario (Receptor del pago)** en `<LectorComprobanteForm />`.
  2. Se persiste `beneficiario` en `pagos_vehiculos` desde **Validación de Documentos** (`GestionPagosCard.vue`, `ValidacionDocumentosController::registrarFormaPago()` y `registrarAbonoCuota()`), tanto en **De contado** como en **Cuotas de contado** y abonos.
  3. Se actualizó `ValidacionDocumentosController::generarConstancia()` y `construirClausulasPagoConstancia()` para que el bloque dinámico de pagos en la cláusula `CUARTA` del `.docx` y la vista previa de `GenerarConstanciaModal.vue` detallen todos los comprobantes registrados **incluyendo la modalidad `De contado`**, indicando **Cantidad (en letras y números)**, **Beneficiario** (con respaldo en el vendedor si el registro es antiguo) y **Número de Comprobante**, manteniendo la cláusula adicional de **Descuento / Retención por Multas** cuando aplica.
- **Base de datos:**
  - Migración `database/migrations/2026_12_15_122000_add_beneficiario_to_pagos_vehiculos_table.php`: agrega columna `beneficiario` (`string(180)`, nullable) en `pagos_vehiculos` con guarda `Schema::hasColumn`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_15_122000_add_beneficiario_to_pagos_vehiculos_table.php`
  - `app/Models/PagoVehiculo.php`
  - `app/Services/ComprobanteOcrService.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `resources/js/Components/Comprobantes/LectorComprobanteForm.vue`
  - `resources/js/Components/ValidacionDocumentos/GestionPagosCard.vue`
  - `resources/js/Components/ValidacionDocumentos/GenerarConstanciaModal.vue`
  - `tests/Feature/DescuentoMultasIngresoParticularTest.php`
- **Rutas, permisos y seguridad:** Sin cambios de rutas; comprobantes y contratos `.docx` continúan en almacenamiento privado.
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ejecutados).


---

### 2026-12-15 — Control de Firmas ("Generación de actas", "Enviado al proveedor / En posesión de notaría") y Sincronización de Posesión hacia Inventario
- **Resumen funcional:**
  1. En **Validación de Documentos** (`ControlFirmasContratoCard.vue` y `ValidacionDocumentosController::guardarControlFirmas()`), se reorganizó la secuencia de seguimiento contractual iniciando con el nuevo check **`Generación de actas`** (`generacion_actas`), renombrando la etapa del proveedor a **`Enviado al proveedor / En posesión de notaría`**, manteniendo **Firma de nosotros (Concesionario)** y cerrando con **`Contrato en posesión de nosotros`**.
  2. Al confirmar **`Contrato en posesión de nosotros`**, el backend registra automáticamente la fecha/hora (`contrato_posesion_at`) y el usuario (`contrato_posesion_user_id`), sincroniza el estado en `validacion_documentos`, `vehiculos` y `documentos_vehiculos`, asienta el evento en el **Kardex** (`movimientos_vehiculos`) y muestra debajo del check la confirmación `"✓ Confirmado en posesión nuestra el [fecha/hora] por [Usuario]"`. Si se desmarca, limpia esos campos de auditoría para mantener consistencia.
  3. En **Inventario** (`InventarioConsultaService.php`, `useInventarioVehiculos.js`, `Inventario.vue` y `DetalleCustodiaDocumentos.vue`), al confirmarse la posesión física desaparece automáticamente la alerta **Falta contrato físico** y se muestra en la tabla/ficha el estado **Contrato en posesión** con usuario y fecha de registro.
- **Base de datos:**
  - Migración `database/migrations/2026_12_15_124000_add_generacion_actas_and_contrato_posesion_columns.php`: agrega `generacion_actas`, `contrato_posesion_at` y `contrato_posesion_user_id` en `validacion_documentos` y `documentos_vehiculos`, y `contrato_en_posesion`, `contrato_posesion_at` y `contrato_posesion_user_id` en `vehiculos` con guardas `Schema::hasColumn`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_15_124000_add_generacion_actas_and_contrato_posesion_columns.php`
  - `app/Models/ValidacionDocumento.php`, `app/Models/vehiculo.php`, `app/Models/documentos_vehiculo.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`, `app/Services/Inventario/InventarioConsultaService.php`
  - `resources/js/Components/ValidacionDocumentos/ControlFirmasContratoCard.vue`, `resources/js/Pages/ValidacionDocumentos/Show.vue`
  - `resources/js/Composables/useInventarioVehiculos.js`, `resources/js/Pages/vehiculos/Inventario.vue`, `resources/js/Components/Vehiculos/DetalleCustodiaDocumentos.vue`
  - `tests/Feature/ControlFirmasPosesionContratoTest.php`
- **Rutas, permisos y seguridad:** Sin cambios de rutas; control sincronizado sobre tablas existentes.
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ejecutados).


---

### 2026-12-15 — Unificación de Asignación de Conductor en Alistamiento para Categoría `Particular` (con opción `Ya en concesionario`)
- **Resumen funcional:**
  1. Los vehículos aprobados bajo categoría **`Particular`** ingresan ahora al módulo de **Alistamiento** en estado **`listo_para_retirar`** igual que **`Empresa`** y **`Nuevos`** (`ValidacionDocumentosController::crearVehiculoDesdeExpediente()`).
  2. En el modal de **Asignación de Conductor** (`Alistamiento/Index.vue` y `AlistamientoController::asignarConductor()`), únicamente para **`Particular`** se muestra la casilla **`"El vehículo ya se encuentra en el concesionario (No requiere conductor)"`** (`ya_en_concesionario`):
     - Si se marca (`true`), se oculta el selector de conductor, se registra `ya_en_concesionario = true`, se asienta el movimiento en el **Kardex** (`movimientos_vehiculos`) y el vehículo avanza directamente a **Etapa 1 de Alistamiento** (`pendiente`).
     - Si no se marca (`false`), o en las categorías **`Empresa`** y **`Nuevos`**, se exige asignar **Conductor** y **Prioridad** para pasar a `pendiente_retiro`.
- **Base de datos:**
  - Migración `database/migrations/2026_12_15_140000_add_ya_en_concesionario_to_vehiculos_and_alistamientos.php`: agrega `ya_en_concesionario` (`boolean`, default `false`) en `vehiculos` y `alistamientos_vehiculos` con guardas `Schema::hasColumn`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_15_140000_add_ya_en_concesionario_to_vehiculos_and_alistamientos.php`
  - `app/Models/vehiculo.php`, `app/Models/AlistamientoVehiculo.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`, `app/Http/Controllers/AlistamientoController.php`, `app/Services/Alistamiento/AlistamientoProgresoService.php`
  - `resources/js/Components/Alistamiento/TarjetaVehiculoAlistamiento.vue`, `resources/js/Pages/Alistamiento/Index.vue`
  - `tests/Feature/ParticularAlistamientoFlujoTest.php`
- **Rutas, permisos y seguridad:** Sin cambios de rutas; validación estricta en servidor para impedir omitir conductor fuera de categoría `particular`.
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ejecutados).


---

### 2026-12-15 — Resiliencia en Subida de CUV Obligatorio (Fallback ante Fallo de IA)
- **Resumen funcional:**
  1. En `ValidacionDocumentosController::escanearYCompararCuv()`, el archivo CUV se valida (hasta 10 MB), se almacena primero en disco privado y se persiste inmediatamente en `validacion_documentos.ruta_cuv` **antes** de invocar a Gemini Vision.
  2. Si Gemini falla por falta de clave, error de conexión, timeout, cuota, HTTP 503 o JSON ilegible, el archivo CUV **no se descarta**; el endpoint responde HTTP `200` con `ok = true`, `ia_disponible = false`, `cuv_url` y el mensaje de contingencia para revisión manual.
  3. También se soporta `reintentar_ia = true` leyendo el CUV ya almacenado sin obligar a seleccionar el archivo nuevamente.
  4. En `DecisionHumanaCard.vue`, al persistirse el CUV se muestra el badge verde **`✓ CUV Cargado`**, se desbloquean de inmediato los botones **Aprobar** y **Rechazar** en categoría `Particular` (sin exigir análisis JSON de IA), y si la IA no estuvo disponible se despliega un aviso ámbar no bloqueante con botón **`↻ Reintentar análisis con IA`**.
- **Base de datos:** Sin migraciones nuevas.
- **Archivos creados o modificados:**
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `resources/js/Components/ValidacionDocumentos/DecisionHumanaCard.vue`
  - `tests/Feature/CuvFallbackResilienteTest.php`
- **Rutas, permisos y seguridad:** Sin cambios de rutas; el archivo CUV continúa guardándose exclusivamente en almacenamiento privado.
- **Comandos requeridos en local:** `npm run build` (ejecutado).


---

### 2026-12-15 — Seeder Idempotente de Proveedor por Defecto (`Fideicomiso`)
- **Resumen funcional:**
  - Se creó `ProveedorSeeder` con verificación case-insensitive e idempotente (`firstOrCreate`) para asegurar que el proveedor **`Fideicomiso`** (`tipo = 'Vehiculo'`) quede sembrado por defecto en la tabla `proveedores` sin generar duplicados al re-ejecutar `db:seed`.
  - Se registró `ProveedorSeeder::class` en `DatabaseSeeder.php`.
- **Base de datos:** Sin migraciones; siembra sobre `proveedores` (`id_proveedor`).
- **Archivos creados o modificados:**
  - `database/seeders/ProveedorSeeder.php`
  - `database/seeders/DatabaseSeeder.php`
- **Comandos requeridos en local:** `php artisan db:seed --class=ProveedorSeeder` (ejecutado).


---

### 2026-12-15 — Separación Estricta entre Constancia de Compra y Contrato Legal en Inventario
- **Resumen funcional:**
  1. Se corrigió el bug en `ValidacionDocumentosController::generarConstancia()` donde al generar la **Constancia de compra** se sobreescribía `documentos_vehiculos.ruta_contrato`; ahora escribe únicamente `ruta_constancia`.
  2. Se eliminó el fallback de `contrato` hacia `validacion.ruta_contrato_generado` en `InventarioConsultaService.php` y `CustodiaDocumentosService.php`, además de ignorar registros históricos donde `ruta_contrato === ruta_constancia` o `ruta_contrato_generado` para no bloquear la carga del contrato legal real.
  3. En `DetalleInformacionGeneral.vue` se separaron dos bloques independientes: **Constancia de Compra** (solo descarga `Constancia_de_compra_{PLACA}.docx`) y **Tipo de Contrato** (subida y descarga independiente `Contrato_{PLACA}.{ext}` cuando el tipo requiere documento).
- **Base de datos:** Sin migraciones nuevas.
- **Archivos creados o modificados:**
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `app/Services/Inventario/InventarioConsultaService.php`
  - `app/Services/Inventario/CustodiaDocumentosService.php`
  - `resources/js/Components/Vehiculos/DetalleInformacionGeneral.vue`
  - `tests/Feature/SeparacionConstanciaContratoInventarioTest.php`
- **Rutas, permisos y seguridad:** Sin cambios de rutas; ambos archivos se mantienen en almacenamiento privado con nombres de descarga diferenciados (`Constancia_de_compra_{PLACA}.docx` vs `Contrato_{PLACA}.{ext}`).
- **Comandos requeridos en local:** `npm run build` (ejecutado).


---

### 2026-12-15 — Paso Intermedio Obligatorio de Checklist de Recepción (Vendedor) Previo a Comprobantes en `Particular`
- **Resumen funcional:**
  1. Para expedientes aprobados de categoría **`Particular`**, se agregó un paso previo obligatorio antes de la carga de comprobantes de pago (`Aprobado -> Checklist de Recepción (Vendedor) -> Subida de Comprobantes`), reciclando directamente los componentes `<ChecklistDocumentacionLlaves />` y `<ChecklistSencilloConductor />` del módulo Conductor dentro de `ChecklistRecepcionVendedorCard.vue`.
  2. Mientras el `Vendedor` (o `Administrador`) no haya guardado el checklist, `GestionPagosCard.vue` y los endpoints `registrarFormaPago` / `subirComprobante` bloquean la subida de comprobantes con un aviso claro. Al guardarse, se desbloquea inmediatamente para `Vendedor` y `Administración`, se sincroniza `checklist_sencillo` hacia `alistamientos_vehiculos` y se registra el movimiento en el **Kardex** (`movimientos_vehiculos`).
  3. Las categorías **`Empresa`** y **`Nuevos`** no se ven afectadas.
- **Base de datos:**
  - Migración `database/migrations/2026_12_15_144000_add_checklist_recepcion_columns_to_validacion_documentos_table.php`: agrega `checklist_recepcion_completado`, `checklist_recepcion_at`, `checklist_recepcion_user_id` (FK `users`) y `checklist_recepcion_datos` (`json`) en `validacion_documentos` con guardas `Schema::hasColumn`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_15_144000_add_checklist_recepcion_columns_to_validacion_documentos_table.php`
  - `app/Models/ValidacionDocumento.php`, `routes/web.php`, `app/Http/Controllers/ValidacionDocumentosController.php`
  - `resources/js/Components/ValidacionDocumentos/ChecklistRecepcionVendedorCard.vue`, `resources/js/Pages/ValidacionDocumentos/Show.vue`, `resources/js/Components/ValidacionDocumentos/GestionPagosCard.vue`
  - `tests/Feature/ChecklistRecepcionVendedorDocumentosTest.php`
- **Rutas, permisos y seguridad:** Nueva ruta `POST /validacion-documentos/{validacion}/checklist-recepcion` protegida con `middleware(['auth', 'role:Vendedor|Administrador'])` y validación estricta en `registrarFormaPago()` / `subirComprobante()`.
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ejecutados).


---

### 2026-12-15 — Conexión Operativa Completa del Checklist de Recepción del Vendedor con Inventario (Tabla Nativa de Custodia) y Compras
- **Resumen funcional:**
  1. **Conexión con Compras:** Al guardar el Checklist de Recepción del Vendedor (`ValidacionDocumentosController::guardarChecklistRecepcion()`), se extraen los ítems faltantes/fallos con `AlistamientoVehiculo::extraerItemsFaltantesParaCompras()` y se crean automáticamente solicitudes individuales en `solicitudes_compra_alistamiento` vía `SolicitudCompraAlistamiento::sincronizarDesdeChecklistVendedor()` (sin duplicados, notificando a `Compras`/`Administrador`, vinculándose al `id_vehiculo`/`id_alistamiento` al ingresar el vehículo y registrándolo en el Kardex).
  2. **Integración Nativa en `C. Entrega - Recepción de Documentos y Llaves por Patio` (sin tarjeta extra ni Word):** Al guardar el checklist del Vendedor (o al crearse el vehículo en `crearVehiculoDesdeExpediente()`), `CustodiaDocumentosService::registrarRecepcionDesdeChecklistVendedor()` registra directamente en `custodia_documentos_vehiculos` los ítems marcados (`matricula`, `rtv`, `llaves` con cantidad de llaves) en estado `en_poder_asesor` con `usuario_entrega_id` del Vendedor.
  3. **Flujo nativo de entrega-recepción:** En `DetalleCustodiaDocumentos.vue`, cada fila en estado `En poder del asesor` muestra el botón **`Entregar`** en la columna `ACCIÓN` (y el botón rápido *Seleccionar ítems en poder del asesor* en los checklists inferiores) para que el Vendedor envíe la solicitud interna (`POST /vehiculos/{vehiculo}/custodia/solicitar`) hacia Administración, quien la confirma desde la misma tabla (`PATCH /vehiculos/{vehiculo}/custodia/{custodia}/recibir`). También se habilitó la sección `C` en `DetalleVehiculoModal.vue` cuando el Vendedor posee ítems en custodia.
- **Base de datos:**
  - Migración `database/migrations/2026_12_15_150000_add_recepcion_asesor_and_orden_entrega_docs_to_vehiculos_table.php`: agrega `llaves_recibidas_asesor`, `documentos_recibidos_asesor`, `checklist_recepcion_asesor_user_id`, `checklist_recepcion_asesor_at` (y columnas históricas de seguimiento) en `vehiculos` con guardas `Schema::hasColumn`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_15_150000_add_recepcion_asesor_and_orden_entrega_docs_to_vehiculos_table.php`
  - `app/Models/vehiculo.php`, `app/Models/SolicitudCompraAlistamiento.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`, `app/Http/Controllers/InventarioVehiculoController.php`, `routes/web.php`
  - `app/Services/Inventario/CustodiaDocumentosService.php`, `app/Services/Inventario/InventarioConsultaService.php`
  - `resources/js/Components/Vehiculos/DetalleCustodiaDocumentos.vue`, `resources/js/Components/Vehiculos/DetalleVehiculoModal.vue`
  - `tests/Feature/ChecklistRecepcionVendedorDocumentosTest.php`
- **Rutas, permisos y seguridad:** Se reutilizan exclusivamente las rutas nativas `vehiculos.custodia.solicitar` y `vehiculos.custodia.recibir` bajo `middleware(['auth'])` (se eliminó la ruta y generación externa de Word).
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ejecutados).



---

### 2026-12-15 — Exportación del Inventario de Vehículos a Excel (`.xlsx`) con Respeto de Permisos por Rol
- **Resumen funcional:**
  1. Se instaló `phpoffice/phpspreadsheet` para generar directamente en memoria el archivo `.xlsx` del inventario completo (`Inventario_Vehiculos_YYYY-MM-DD_HHmm.xlsx`) con encabezados en negrita (`#111827` / texto blanco), formato moneda (`$#,##0.00`), formato numérico (`#,##0`) en kilometraje, autoajuste de columnas, fila 1 inmovilizada (`A2`) y autofiltro.
  2. **Seguridad y confidencialidad por rol:** Usuarios con permisos administrativos/financieros (`Administrador`, `Administración`, `editar costo adquisicion`, `ver reportes financieros`) exportan las 21 columnas completas incluyendo costos, gastos acumulados, costo total, margen estimado, proveedor y alertas. El rol `Vendedor` exporta únicamente las 10 columnas comerciales permitidas (`Placa`, `Marca`, `Modelo`, `Año`, `Color`, `Clase`, `Kilometraje`, `Patio / Ubicación`, `Estado`, `Precio Venta ($)`), sin exponer costos ni multas.
  3. En `Inventario.vue` se añadió el botón verde esmeralda **`📊 Exportar a Excel`** en la cabecera de acciones con estado breve `Exportando...`.
- **Base de datos:** Sin cambios de esquema; reutiliza `InventarioConsultaService::obtenerDatosDashboard()`.
- **Archivos creados o modificados:**
  - `composer.json`, `composer.lock` (`phpoffice/phpspreadsheet`)
  - `routes/web.php`, `app/Http/Controllers/InventarioVehiculoController.php`
  - `app/Services/Inventario/InventarioExcelExportService.php`
  - `resources/js/Pages/vehiculos/Inventario.vue`
  - `tests/Feature/InventarioExportExcelTest.php`
- **Rutas, permisos y seguridad:** Nueva ruta `GET /vehiculos/inventario/exportar-excel` (`vehiculos.inventario.exportar-excel`) bajo `middleware(['auth'])`, declarada antes de rutas con parámetro `{vehiculo}`.
- **Comandos requeridos en local:** `composer install` (o `composer require phpoffice/phpspreadsheet`) y `npm run build` (ejecutados).



---

### 2026-12-15 — Separación de Flujo Servicios Externos (Alistamiento) vs. Herramientas/Repuestos (Compras → Bodega)
- **Resumen funcional:**
  1. **Clasificación automática (`categoria_solicitud`):** `SolicitudCompraAlistamiento::determinarCategoriaSolicitud()` distingue entre `'servicio'` (tapicería, volantes, placas, plásticos, fluidos, lavandería, pintura, pulido, enderezada, eléctrico, mecánico) y `'repuesto_herramienta'` (gata, llave de ruedas, faros, repuestos, accesorios).
  2. **Servicios Externos en Alistamiento:** Los requerimientos de `'servicio'` ya no aparecen en Compras; se gestionan en la nueva pestaña **`🛠️ Servicios Externos / Pendientes`** de `Alistamiento/Index.vue` (`ServiciosExternosTab.vue`) mediante el endpoint `POST /alistamiento/servicios/{solicitud}/completar`, exigiendo proveedor, factura, comprobante con `<LectorComprobanteForm />` y cargando el gasto automáticamente a `costos_vehiculos` y el Kardex del vehículo.
  3. **Disparador Compras → Bodega:** `ComprasController@index` muestra únicamente `'repuesto_herramienta'`. Al saldar una compra (`ComprasController@saldar`), se activa `pendiente_recepcion_bodega = true`, se notifica a `Bodega` y el ítem aparece en la pestaña **`🛒 Recepción de Repuestos Comprados`** de `Bodega/Index.vue`, donde `BodegaController@confirmarRecepcionCompra` registra `recibido_bodega = true`, crea el elemento en `bodega_elementos`, el movimiento en `bodega_kardex` y el registro en `movimientos_vehiculos`.
- **Base de datos:**
  - Migración `database/migrations/2026_12_15_160000_add_categoria_solicitud_y_recepcion_bodega_to_solicitudes_compra_table.php`: agrega `categoria_solicitud`, `servicio_completado_at`, `servicio_completado_user_id`, `pendiente_recepcion_bodega`, `recibido_bodega`, `recibido_bodega_at`, `recibido_bodega_user_id` y `observacion_bodega` en `solicitudes_compra_alistamiento` con guardas `Schema::hasColumn` y backfill para registros previos.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_15_160000_add_categoria_solicitud_y_recepcion_bodega_to_solicitudes_compra_table.php`
  - `app/Models/SolicitudCompraAlistamiento.php`, `app/Services/Alistamiento/AlistamientoEtapa1Service.php`
  - `app/Http/Controllers/AlistamientoController.php`, `app/Http/Controllers/ComprasController.php`, `app/Http/Controllers/BodegaController.php`, `routes/web.php`
  - `resources/js/Components/Alistamiento/ServiciosExternosTab.vue`, `resources/js/Pages/Alistamiento/Index.vue`, `resources/js/Pages/Bodega/Index.vue`
  - `tests/Feature/FlujoServiciosComprasBodegaTest.php`
- **Rutas, permisos y seguridad:**
  - `POST /alistamiento/servicios/{solicitud}/completar` (`role:Alistamiento|Jefe de Alistamiento|Administrador`), `GET /alistamiento/servicios/{solicitud}/archivo/{tipo}` (`role:Alistamiento|Jefe de Alistamiento|Administrador|Administracion|Contabilidad`) con almacenamiento privado en disco `local`, y `POST /bodega/recepciones-compra/{solicitud}/confirmar` (`role:Bodega|Administrador`).
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ejecutados).



---

### 2026-12-15 — Alistamiento Etapa 2 como Solicitud de Servicios + Verificación Eléctrica Obligatoria en Pestaña Servicios
- **Resumen funcional:**
  1. **Etapa 2 desacoplada de liquidación:** Se eliminaron los formularios de proveedor, factura y comprobante de `Etapa2PreparacionVenta.vue`. Ahora los 4 servicios opcionales (`Lavandería`, `Pintura`, `Electrónica`, `Mecánica`) se seleccionan con observación opcional y al pulsar **"Guardar Etapa 2 y Enviar a Servicios"** (`POST /alistamiento/{vehiculo}/etapa2/guardar`) generan solicitudes idempotentes en `solicitudes_compra_alistamiento` con `categoria_solicitud = 'servicio'` y `origen = 'Etapa 2'`.
  2. **Paso 1 obligatorio (Sistema Eléctrico) antes de cerrar cualquier servicio:** En `ServiciosExternosTab.vue` y `AlistamientoController::completarServicio()`, se exige completar únicamente la sección **Sistema Eléctrico** del checklist del Conductor (`POST /alistamiento/servicios/{solicitud}/checklist-electrico`) antes de habilitar la liquidación con proveedor, factura y `<LectorComprobanteForm />` (retornando validación `422` si no se ha completado). Al guardarse, sincroniza los ítems eléctricos hacia `alistamientos_vehiculos.checklist_sencillo` y asienta el movimiento en el Kardex. Al liquidar un servicio de `origen = 'Etapa 2'`, se actualiza automáticamente `alistamiento_preparacion_servicios.estado = 'saldado'`.
- **Base de datos:**
  - Migración `database/migrations/2026_12_15_170000_add_checklist_electrico_to_solicitudes_compra_table.php`: agrega `checklist_electrico_completado`, `checklist_electrico_datos`, `checklist_electrico_at` y `checklist_electrico_user_id` (FK `fk_sol_comp_elec_user` a `users`) en `solicitudes_compra_alistamiento` con guardas `Schema::hasColumn`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_15_170000_add_checklist_electrico_to_solicitudes_compra_table.php`
  - `app/Models/SolicitudCompraAlistamiento.php`, `app/Services/Alistamiento/AlistamientoEtapa2Service.php`, `app/Http/Controllers/AlistamientoController.php`, `routes/web.php`
  - `resources/js/Components/Alistamiento/Etapa2PreparacionVenta.vue`, `resources/js/Components/Alistamiento/ServiciosExternosTab.vue`
  - `tests/Feature/FlujoServiciosComprasBodegaTest.php`, `tests/Feature/ProveedoresAlistamientoTarifarioFlujoTest.php`
- **Rutas, permisos y seguridad:** `POST /alistamiento/{vehiculo}/etapa2/guardar` y `POST /alistamiento/servicios/{solicitud}/checklist-electrico` bajo `middleware(['auth', 'role:Alistamiento|Jefe de Alistamiento|Administrador'])`. Facturas y comprobantes permanecen en almacenamiento privado (`local`).
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ejecutados).



---

### 2026-12-15 — Auditoría AMT: Detección Explícita de Vehículo No Registrado (`codRetorno: "0002"`)
- **Resumen funcional:**
  1. En `scripts/auditoria/amt.cjs`, cuando el portal AMT responde `ok: false` con `codRetorno: "0002"` o `message` indicando *"No se encontro vehículo"*, el script ahora retorna `no_registrado_amt: true`, `mostrar_multas: false`, `total: null`, `total_multas: null` y `mensaje: "No se encontró vehículo registrado en AMT"` en lugar de reportar `$0.00`.
  2. En `AuditoriaVehicularService::procesarFuenteMultaDirecta()` se propaga `no_registrado_amt: true`, `mostrar_multas: false` y `total: null` (con respaldo por retrocompatibilidad para respuestas crudas con `codRetorno: "0002"` o mensaje *"No se encontro vehículo"*).
  3. En `AuditoriaIntegralPanel.vue` (usado por `ValidacionDocumentos/Show.vue`) e `Ingreso.vue`, cuando `no_registrado_amt === true`, se oculta el monto `$0.00` y el listado de multas, mostrando únicamente la tarjeta informativa neutra **`ℹ️ Vehículo no registrado en AMT`**.
- **Base de datos:** Sin cambios de esquema.
- **Archivos creados o modificados:**
  - `scripts/auditoria/amt.cjs`
  - `app/Services/VehiculoIngreso/AuditoriaVehicularService.php`
  - `resources/js/Components/ValidacionDocumentos/AuditoriaIntegralPanel.vue`
  - `resources/js/Pages/vehiculos/Ingreso.vue`
- **Comandos requeridos en local:** `npm run build` (ejecutado).


---

## 2026-12-15 — Mis Ventas: Acta de Entrega Dinámica (.docx) con Detalles y Acuerdos de la Negociación

- **Resumen funcional:**
  - Se implementó la generación dinámica del **Acta de Entrega y Recepción de Vehículo (`.docx`)** en el módulo de **Mis Ventas**, incorporando un cuadro de texto editable para que el vendedor redacte los **detalles y acuerdos particulares de la negociación** antes de emitir o actualizar el acta.
  - El documento `Acta_de_Entrega_{PLACA}_{FECHA}.docx` combina dinámicamente los datos de las partes y operación, identificación técnica del vehículo, documentación y llaves de Inventario (`documentos_vehiculos` / `custodia_documentos_vehiculos`), equipamiento/herramientas (`vehiculo_equipamiento` si existe, `bodega_elementos` y `alistamientos_vehiculos`), y agrega la sección **`5. DETALLES Y OBSERVACIONES DE LA NEGOCIACIÓN`** justo antes de la cláusula de conformidad y las firmas (**Entrega — Vendedor / Concesionario** y **Recibe Conforme — Comprador**).
  - Si el vendedor deja el campo vacío, el documento imprime la leyenda estándar *"Sin observaciones ni acuerdos adicionales fuera de lo detallado en la presente acta."* Al regenerar el acta, se elimina el `.docx` anterior del disco privado (`local`) y se reemplaza por el actualizado.
- **Base de datos:**
  - Nueva migración `database/migrations/2026_12_15_180000_add_detalles_negociacion_and_acta_entrega_to_ventas_table.php` (verificando `Schema::hasColumn`): agrega `detalles_negociacion` (`text`, nullable) y `ruta_acta_entrega` (`varchar(255)`, nullable) a la tabla `ventas`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_15_180000_add_detalles_negociacion_and_acta_entrega_to_ventas_table.php`
  - `app/Models/Venta.php`
  - `app/Services/ActaEntregaVehiculoService.php`
  - `app/Http/Controllers/MisVentasController.php` (`show`, `generarActaEntrega`, `descargarActaEntrega`)
  - `routes/web.php`
  - `resources/js/Pages/MisVentas/Show.vue`
  - `tests/Feature/ActaEntregaNegociacionTest.php`
- **Rutas, permisos y seguridad:**
  - `POST /mis-ventas/{venta}/generar-acta-entrega` (`mis-ventas.generar.acta-entrega`) y `GET /mis-ventas/{venta}/acta-entrega` (`mis-ventas.acta-entrega`), protegidas bajo `middleware(['auth', 'role_or_permission:Vendedor|Jefe de Patio|Administrador|vender vehiculo|reservar vehiculo'])` y validación de acceso `puedeAccederVenta()`.
  - Almacenamiento confidencial exclusivo en disco privado `local` (`storage/app/private/documentos/actas-entrega/ventas/...`) y descarga servida con cabecera `X-Content-Type-Options: nosniff`.
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ambos ejecutados).


---

## 2026-12-15 — Alistamiento (Etapa 4): Registro y Validación de Kilometraje Actual junto a Asignación de Patio

- **Resumen funcional:**
  - En la **Etapa 4 — Asignación de Patio** del módulo de **Alistamiento**, se añadió el campo numérico obligatorio **`Kilometraje actual (km)`** junto al selector de patio destino, precargado con el kilometraje registrado del vehículo (`vehiculos.kilometraje`).
  - Al guardar avance o finalizar la Etapa 4, el backend valida que el kilometraje sea un entero mayor o igual al kilometraje previo registrado (`min:kilometraje_previo`) para evitar retrocesos accidentales del odómetro, actualiza `vehiculos.kilometraje` junto con `vehiculos.id_patio` y registra en el Kardex (`movimientos_vehiculos`) el patio asignado y el kilometraje verificado al cierre del alistamiento.
- **Base de datos:** Sin nuevas migraciones (se utiliza la columna existente `vehiculos.kilometraje`).
- **Archivos creados o modificados:**
  - `app/Http/Controllers/AlistamientoController.php` (`guardar`, `finalizar`)
  - `resources/js/Pages/Alistamiento/Index.vue`
  - `resources/js/Components/Alistamiento/Etapa4CierrePatio.vue`
  - `tests/Feature/AlistamientoEtapa4KilometrajeTest.php`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).


---

## 2026-12-16 — Roles, Permisos, Rutas Protegidas y Desglose Directo del Navbar (`Compras`, `Bodega`, `Alistamiento`, `Vendedor` y `Administración`)

- **Resumen funcional:**
  - Se reestructuró y sincronizó la matriz de permisos Spatie, middlewares de rutas, redirecciones post-login y navegación superior/móvil:
    - **`Administración` / `Administrativo` / `Administracion`:** Sincronizados en Spatie con acceso completo administrativo e **Ingresar Vehículo** (`ingresar vehiculo`), manteniendo bloqueado `Mis Ventas`.
    - **`Vendedor`:** Conserva **Ingresar Vehículo**, **Inventario comercial**, su acceso parcial a **Documentos**, **Mis Ventas** y ahora accede a **Estadísticas** filtradas exclusivamente a sus propias ventas (sin datos financieros internos ni otros vendedores).
    - **`Compras`, `Bodega` y `Alistamiento`:** Acceso exclusivo a su módulo operativo e **Inventario de Vehículos** en consulta (sin botón ni permiso de **Ingresar Vehículo**, bloqueado con `403 Forbidden`, y sin acceso a Documentos, Proveedores, Catálogos ni módulos ajenos).
    - **Desglose directo en Navbar (1 clic) sincronizado vía `?tab=...`:**
      - `Compras`: *Requerimientos Pendientes* (con badge), *Historial / Saldados*, *Inventario de Vehículos*.
      - `Bodega`: *Recepción de Herramientas* (con badge), *Inventario de Bodega*, *Kardex de Bodega*, *Inventario de Vehículos*.
      - `Alistamiento`: *Panel de Vehículos* (con badge), *Servicios Externos* (con badge), *Listos para Patio (Etapa 4)*, *Inventario de Vehículos*.
- **Base de datos / Seeders:**
  - Actualizado `database/seeders/RolesAndPermissionsSeeder.php` (permiso `ingresar vehiculo`, roles sincronizados con `firstOrCreate` y `syncPermissions`).
- **Archivos creados o modificados:**
  - `database/seeders/RolesAndPermissionsSeeder.php`
  - `routes/web.php`
  - `app/Http/Middleware/HandleInertiaRequests.php`
  - `app/Http/Controllers/EstadisticasController.php`
  - `app/Http/Controllers/ProveedorController.php`
  - `app/Services/Inventario/InventarioConsultaService.php`
  - `resources/js/Layouts/AuthenticatedLayout.vue`
  - `resources/js/Pages/Compras/Index.vue`
  - `resources/js/Pages/Bodega/Index.vue`
  - `resources/js/Pages/Alistamiento/Index.vue`
  - `resources/js/Pages/vehiculos/Inventario.vue`
  - `tests/Feature/RolesPermisosMatrizTest.php`
- **Comandos requeridos en local:** `php artisan db:seed --class=RolesAndPermissionsSeeder`, `php artisan permission:cache-reset` y `npm run build` (todos ejecutados).


---

## 2026-12-16 — Validación Documental (Particular) → Compras: Envío Inmediato de Faltantes sin Requerir Registro Previo en `vehiculos`

- **Resumen funcional:**
  - Se corrigió el flujo entre el **Checklist de Recepción del Vendedor (categoría `Particular`)** y el módulo de **Compras** para que los faltantes reportados antes de subir comprobantes de pago (cuando el vehículo aún no existe en `vehiculos`) se creen, persistan y muestren inmediatamente en **Compras** vinculados al expediente (`validacion_documento_id`), con `placa_referencia` y `vehiculo_descripcion` (`"Marca Modelo Año"`).
  - En `ComprasController::index()` se cargó la relación directa `validacionDocumento` y se expusieron `placa_mostrar`, `vehiculo_mostrar` y `en_documentos_particular` (mostrando el badge **`📋 Ingreso Particular - En Documentos`** en `Compras/Index.vue` mientras aún no ingresa a patio).
  - Al ingresar el vehículo definitivamente en `vehiculos` (`ValidacionDocumentosController::crearVehiculoDesdeExpediente()`), se realiza la vinculación retroactiva automática mediante `validacion_documento_id` (y fallback por `placa_referencia`) sin duplicar solicitudes.
- **Base de datos:**
  - Nueva migración `database/migrations/2026_12_16_160000_add_validacion_and_vehiculo_desc_to_solicitudes_compra_table.php`: agrega `validacion_documento_id` (FK nullable a `validacion_documentos` con `nullOnDelete()`) y `vehiculo_descripcion` (`varchar(255)`, nullable) a `solicitudes_compra_alistamiento`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_16_160000_add_validacion_and_vehiculo_desc_to_solicitudes_compra_table.php`
  - `app/Models/SolicitudCompraAlistamiento.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `app/Http/Controllers/ComprasController.php`
  - `resources/js/Pages/Compras/Index.vue`
  - `tests/Feature/ChecklistParticularComprasSinVehiculoTest.php`
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ambos ejecutados).


---

## 2026-12-17 — Ingreso de Vehículos y Auditoría: Extractor Automático Fallback desde el Campo `Modelo` (AxisCloud/SRI)

- **Resumen funcional:**
  - Se creó el servicio compartido `AxisModeloParser` (`app/Services/VehiculoIngreso/AxisModeloParser.php`) para inferir **Cilindraje** (litros → cc, ej. `2.8` → `2800`), **Transmisión** (`TA`/`AT`/`CVT`/`TIPTRONIC`/`DSG` → `Automática`; `TM`/`MT`/`MEC`/`MANUAL` → `Manual`) y **Tipo de Combustible** (`DIESEL`/`TDI`/`CRDI` → `Diésel`; `HIBRIDO`/`HYBRID` → `Híbrido`; `ELECTRICO`/`EV` → `Eléctrico`; `GLP`; `GASOLINA`/`GAS`/`FLEX` → `Gasolina`) desde el texto del campo `Modelo` **únicamente cuando AxisCloud/SRI no entreguen esas etiquetas explícitamente**.
  - Si AxisCloud/SRI sí devuelven valores oficiales, se respetan sin sobrescribirlos. La resolución en `tipo_combustibles` y `transmisiones` normaliza mayúsculas y tildes para evitar duplicados (ej. `DIESEL` vs `Diésel`).
  - Integrado en `AxisCloudService::consultarPorPlaca()`, `AuditoriaVehicularService` (`datos_oficiales` + respuesta JSON de `escanearYCompararMatricula`) y como respaldo en `ValidacionDocumentosController::show()`.
  - En `resources/js/Pages/vehiculos/Ingreso.vue` se añadieron copias reactivas `listaCombustibles` y `listaTransmisiones`, autocompletando `cilindraje`, `id_tipo_combustible` e `id_transmision` tanto al consultar por placa como al finalizar la auditoría OCR, manteniendo siempre editables todos los campos.
- **Base de datos:** Sin nuevas migraciones.
- **Archivos creados o modificados:**
  - `app/Services/VehiculoIngreso/AxisModeloParser.php`
  - `app/Services/VehiculoIngreso/AxisCloudService.php`
  - `app/Services/VehiculoIngreso/AuditoriaVehicularService.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `resources/js/Pages/vehiculos/Ingreso.vue`
  - `tests/Feature/AxisModeloParserTest.php`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).


---

## 2026-12-17 — Validación Documental: Corrección de Subida de CUV PDF con MIME Alternativo (`application/octet-stream` / `application/x-pdf`)

- **Resumen funcional:**
  - Se flexibilizó la validación de `documento_cuv` en `ValidacionDocumentosController::escanearYCompararCuv()` y `decidir()` reemplazando la regla estricta `mimes:` por `extensions:pdf,jpg,jpeg,png,webp` + `mimetypes:application/pdf,application/x-pdf,application/acrobat,applications/vnd.pdf,text/pdf,text/x-pdf,application/octet-stream,image/jpeg,image/png,image/webp` y límite de `20 MB` (`max:20480`), con mensajes claros en español.
  - Al persistir el archivo CUV en almacenamiento privado, se usa `storeAs()` preservando explícitamente la extensión `.pdf` (evitando que Laravel lo guarde como `.bin` cuando `finfo` devuelve `application/octet-stream`), y se normaliza `$mimeType` a `'application/pdf'` antes de enviarlo a Gemini Vision (tanto en subida inicial como en reintento IA).
  - En `DecisionHumanaCard.vue` se amplió `accept` a `.pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/*`, se validó por extensión además de `file.type`, y se agregó manejo claro de errores HTTP `413` y `422`.
- **Base de datos:** Sin nuevas migraciones.
- **Archivos creados o modificados:**
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `resources/js/Components/ValidacionDocumentos/DecisionHumanaCard.vue`
  - `tests/Feature/ValidacionCuvPdfMimeAlternativoTest.php`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).


---

## 2026-12-17 — Flujo de Llaves y Seguimiento de Duplicado (Checklist Documentos/Conductor + Columna Llaves en Inventario)

- **Resumen funcional:**
  - Se actualizó el registro de llaves en el componente compartido `ChecklistDocumentacionLlaves.vue` (usado tanto en **Validación de Documentos — categoría `Particular`** como en **Conductor / Alistamiento**) con un flujo guiado de 2 preguntas y 3 escenarios:
    1. **Duplicado recibido (`recibido`):** 2+ llaves, `recibio_duplicado = true`, `tiene_segunda_llave = true`, sin alerta en Inventario (`🔑 2 llaves`).
    2. **Sin duplicado pero tiene 2da llave pendiente (`pendiente_seguimiento`):** 1 llave, `recibio_duplicado = false`, `tiene_segunda_llave = true`, muestra alerta **`⚠ 1 llave · Pedir duplicado`** en la columna de Llaves de Inventario con clic rápido para confirmar recepción posterior.
    3. **Sin duplicado y no tiene 2da llave (`sin_duplicado`):** 1 llave por defecto, `recibio_duplicado = false`, `tiene_segunda_llave = false`, sin alerta (`🔑 1 llave`).
  - Se añadió el endpoint `POST /vehiculos/{vehiculo}/confirmar-duplicado-llave` (`vehiculos.confirmar-duplicado-llave`) que actualiza a 2 llaves, marca `recibido`, apaga la alerta y registra el movimiento en el Kardex (`movimientos_vehiculos`).
- **Base de datos:**
  - Nueva migración `database/migrations/2026_12_17_100000_add_duplicado_llave_columns_to_vehiculos_and_validacion_table.php`: agrega `recibio_duplicado` (`boolean`, default `false`), `tiene_segunda_llave` (`boolean`, default `false`) y `estado_duplicado_llave` (`varchar(30)`, nullable, indexado) en `vehiculos` y `validacion_documentos`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_17_100000_add_duplicado_llave_columns_to_vehiculos_and_validacion_table.php`
  - `app/Models/vehiculo.php`, `app/Models/ValidacionDocumento.php`, `app/Models/AlistamientoVehiculo.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`, `app/Services/Conductor/ConductorService.php`
  - `app/Services/Inventario/InventarioConsultaService.php`, `app/Http/Controllers/InventarioVehiculoController.php`, `routes/web.php`
  - `resources/js/Components/Conductor/ChecklistDocumentacionLlaves.vue`, `ModalRecepcionConductor.vue`
  - `resources/js/Components/ValidacionDocumentos/ChecklistRecepcionVendedorCard.vue`
  - `resources/js/Pages/vehiculos/Inventario.vue`
  - `tests/Feature/DuplicadoLlaveSeguimientoTest.php`
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ambos ejecutados).


---

## 2026-12-17 — Inventario: Estado de Custodia y Poseedor Actual en Columna de Llaves

- **Resumen funcional:**
  - En `InventarioConsultaService`, se añadieron `llaves_custodia_estado`, `llaves_custodia_estado_raw`, `llaves_poseedor_nombre` y `llaves_pendiente_recibir` leídos directamente desde la misma tabla de custodia (`custodia_documentos_vehiculos` / `custodia_actual`) usada por **Matrícula** y **RTV**.
  - En la columna **Llaves** de `resources/js/Pages/vehiculos/Inventario.vue`, cuando `llaves_pendiente_recibir` es `true` (en poder del asesor/vendedor o solicitud pendiente de confirmar), la celda cambia a alerta **ámbar** mostrando cantidad de llaves, **`⚠ Pendiente recibir`**, **`Tiene: [Nombre]`** y (si aplica) el botón **`⚠ Pedir duplicado`**. Cuando la recepción está confirmada, muestra el badge **verde** con cantidad y **`👤 [Custodio]`**. Hacer clic en la celda abre directamente `sec-custodia-docs`.
- **Archivos modificados:**
  - `app/Services/Inventario/InventarioConsultaService.php`
  - `resources/js/Pages/vehiculos/Inventario.vue`
  - `tests/Feature/DuplicadoLlaveSeguimientoTest.php`


---

## 2026-12-17 — Validación Documental: Subida Opcional de RTV en Grupo B Sincronizada con Inventario

- **Resumen funcional:**
  - Se reutilizó la columna existente `ruta_revision` (`validacion_documentos` y `documentos_vehiculos`) y los endpoints `validacion-documentos.revision.store` / `validacion-documentos.revision` para habilitar la subida opcional de **Revisión Técnica Vehicular (RTV)** dentro del **Grupo B** de `ValidacionDocumentos/Show.vue`, ubicada entre `Resumen y Datos de Ingreso` (después del Paso 3) y `Control de firmas y posesión del contrato` (con entrada en la barra lateral).
  - En `ValidacionDocumentosController::guardarRevision()`, si el vehículo ya existe en `vehiculos`, la RTV se sincroniza inmediatamente en `documentos_vehiculos.ruta_revision` y se registra en el Kardex (`movimientos_vehiculos`); si aún no ha ingresado, `crearVehiculoDesdeExpediente()` la transfiere automáticamente al crearlo.
  - En `show()` y `descargarRevision()`, se hace lectura bidireccional priorizando `validacion_documentos.ruta_revision` y con fallback a `documentos_vehiculos.ruta_revision` (almacenamiento privado exclusivo, `max:10240`, MIME flexibles para PDF/imágenes).
- **Base de datos:** Sin nuevas migraciones (se reutilizan `validacion_documentos.ruta_revision` y `documentos_vehiculos.ruta_revision`).
- **Archivos modificados:**
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `resources/js/Pages/ValidacionDocumentos/Show.vue`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).


---

## 2026-12-17 — Validación Documental (Particular): Nuevo Paso 4 Obligatorio — Entrega-Recepción de Documentos Físicos a Administración

- **Resumen funcional:**
  - Se añadió el **Paso 4 obligatorio** en el stepper superior, barra lateral (**Grupo A**) y cuerpo de `ValidacionDocumentos/Show.vue` **exclusivamente para expedientes de categoría `Particular`** (para `Empresa` y `Nuevos` el flujo se mantiene en 3 pasos).
  - Permite marcar y enviar a **Administración** los 4 documentos físicos: **`Acta de entrega`** (`acta_entrega`), **`UAFE`** (`uafe`), **`Constancia firmada`** (`constancia_firmada`) y **`Contrato firmado`** (`contrato_firmado`), más observación opcional.
  - Al enviar (`POST /validacion-documentos/{validacion}/enviar-docs-fisicos-admin`), se registran los 4 ítems directamente en la tabla existente **`custodia_documentos_vehiculos`** (`estado = 'pendiente_recepcion'`), apareciendo automáticamente en la sección **`C. Entrega - Recepción de Documentos y Llaves por Patio`** de Inventario (si el vehículo aún no existe en `vehiculos`, se sincronizan automáticamente al ejecutar `crearVehiculoDesdeExpediente()`). También se registra el evento en el Kardex y se notifica a Administración.
  - Cuando **Administración** confirma la recepción de cada ítem en Inventario, el estado del Paso 4 en `ValidacionDocumentos/Show.vue` pasa en vivo de **ámbar (En espera)** a **verde (Completado)** mostrando receptor y fecha/hora de cada documento.
- **Base de datos:**
  - Nueva migración `database/migrations/2026_12_17_101500_add_checklist_docs_fisicos_to_validacion_documentos_table.php`: agrega `checklist_docs_fisicos_enviado`, `checklist_docs_fisicos_enviado_at`, `checklist_docs_fisicos_enviado_user_id` (FK a `users`) y `checklist_docs_fisicos_datos` (`json`) en `validacion_documentos`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_17_101500_add_checklist_docs_fisicos_to_validacion_documentos_table.php`
  - `app/Models/CustodiaDocumentoVehiculo.php`, `app/Models/ValidacionDocumento.php`
  - `app/Services/Inventario/CustodiaDocumentosService.php`, `app/Services/Inventario/InventarioConsultaService.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`, `routes/web.php`
  - `resources/js/Pages/ValidacionDocumentos/Show.vue`
  - `tests/Feature/Paso4DocsFisicosAdminTest.php`
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ambos ejecutados).


---

## 2026-12-17 — Compras: Soporte para Compras a Crédito con Proveedores y Pestaña "Créditos / Docs. Pendientes"

- **Resumen funcional:**
  - En el modal de saldado de **Compras** (`Compras/Index.vue`), se añadió el checkbox **`"Esta compra es a crédito con el proveedor"`** (`es_credito`).
  - Cuando `es_credito = true`: exige seleccionar proveedor, vuelve opcionales **Factura** y **Comprobante de pago** (y el monto si aún no se conoce), confirma la compra inmediatamente, mantiene el envío de recepción física a **Bodega** (`pendiente_recepcion_bodega = true`), marca `docs_credito_pendientes = true` mientras falte cualquiera de los dos respaldos y registra el evento en el Kardex (`movimientos_vehiculos`). Sin marcar crédito, factura y comprobante siguen siendo obligatorios.
  - Se agregó el **banner informativo ámbar** cuando `totalCreditoPendientes > 0`, el badge **`💳 Crédito · Docs pendientes`** en el listado general, la nueva pestaña **`💳 Créditos / Docs. Pendientes`** (con contador badge dinámico y sincronización `?tab=creditos`), y el modal + endpoint `POST /compras/{solicitud}/subir-docs-credito` (`compras.subir-docs-credito`) para adjuntar factura, comprobante o ambos (almacenados exclusivamente en disco privado `local`). Al completarse ambos documentos, `docs_credito_pendientes` pasa a `false`, se registra `docs_credito_regularizado_at` y queda constancia en el Kardex.
- **Base de datos:**
  - Nueva migración `database/migrations/2026_12_17_111500_add_credito_columns_to_solicitudes_compra_table.php`: agrega `es_credito` (`boolean`, default `false`), `docs_credito_pendientes` (`boolean`, default `false`) y `docs_credito_regularizado_at` (`timestamp`, nullable) en `solicitudes_compra_alistamiento`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_17_111500_add_credito_columns_to_solicitudes_compra_table.php`
  - `app/Models/SolicitudCompraAlistamiento.php`
  - `app/Http/Controllers/ComprasController.php` (`index`, `saldar`, `subirDocsCredito`)
  - `routes/web.php`
  - `resources/js/Pages/Compras/Index.vue`
  - `tests/Feature/ComprasCreditoProveedorTest.php`
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ambos ejecutados).


---

## 2026-12-17 — Compras: Soporte para Compras a Crédito con Proveedores y Pestaña de Regularización

- **Resumen funcional:**
  - En el modal de saldado de **Compras** (`Compras/Index.vue`), se añadió el checkbox **`Esta compra es a crédito con el proveedor`** (`es_credito`).
    - Sin marcar: mantiene factura y comprobante obligatorios.
    - Marcado: exige proveedor, vuelve opcionales factura, comprobante y monto en ese momento, confirma la compra y dispara normalmente el envío a **Bodega** (`pendiente_recepcion_bodega = true`), marcando `docs_credito_pendientes = true` cuando falte factura o comprobante y registrando el evento en el Kardex.
  - Se agregó el banner informativo ámbar superior cuando `totalCreditoPendientes > 0`, el badge **`💳 Crédito · Docs pendientes`** en el listado general, y la nueva pestaña **`💳 Créditos / Docs. Pendientes`** (con contador badge y sincronización `?tab=creditos`) que lista cada compra a crédito pendiente con badges `⚠ Falta Factura` / `⚠ Falta Comprobante` y el modal **Regularizar Compra a Crédito** (`POST /compras/{solicitud}/subir-docs-credito`).
  - Al adjuntar ambos respaldos (en disco privado `local`), se limpia `docs_credito_pendientes`, se asigna `docs_credito_regularizado_at = now()`, se actualiza el costo del vehículo si corresponde y se registra la regularización en el Kardex.
- **Base de datos:**
  - Nueva migración `database/migrations/2026_12_17_111500_add_credito_columns_to_solicitudes_compra_table.php`: agrega `es_credito`, `docs_credito_pendientes` y `docs_credito_regularizado_at` en `solicitudes_compra_alistamiento`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_17_111500_add_credito_columns_to_solicitudes_compra_table.php`
  - `app/Models/SolicitudCompraAlistamiento.php`
  - `app/Http/Controllers/ComprasController.php`, `routes/web.php`
  - `resources/js/Pages/Compras/Index.vue`
  - `tests/Feature/ComprasCreditoProveedorTest.php`
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ambos ejecutados).


---

## 2026-12-17 — Compras: Soporte para Compras a Crédito con Proveedores y Pestaña "Créditos / Docs. Pendientes"

- **Resumen funcional:**
  - En el modal de **Saldar / Registrar Compra** (`Compras/Index.vue`), se añadió el checkbox **`Esta compra es a crédito con el proveedor`** (`es_credito`).
  - Cuando `es_credito` es `true`: exige **Proveedor**, convierte **Factura** y **Comprobante de pago** (y monto si aún no se conoce) en opcionales, confirma la compra de inmediato, mantiene el envío automático de recepción física hacia **Bodega** (`pendiente_recepcion_bodega = true`), marca `docs_credito_pendientes = true` si falta alguno de los dos documentos y registra el evento en el Kardex (`movimientos_vehiculos`).
  - Si `es_credito` es `false`, el comportamiento sigue exigiendo factura, comprobante y monto obligatorios.
  - Se añadió un **banner informativo ámbar** en cabecera, la nueva pestaña **`💳 Créditos / Docs. Pendientes`** (con contador badge dinámico) y el badge **`💳 Crédito · Docs pendientes`** en las filas del listado general.
  - Nuevo endpoint `POST /compras/{solicitud}/subir-docs-credito` (`compras.subir-docs-credito`) y modal **`Regularizar Compra a Crédito`** (reutilizando `<LectorComprobanteForm />` con `:requerido="false"`) para subir solo factura, solo comprobante o ambos en almacenamiento privado `local`. Al completar ambos documentos, actualiza `docs_credito_pendientes = false`, asigna `docs_credito_regularizado_at = now()` y registra la regularización en el Kardex.
- **Base de datos:**
  - Nueva migración `database/migrations/2026_12_17_111500_add_credito_columns_to_solicitudes_compra_table.php`: agrega `es_credito` (`boolean`, default `false`), `docs_credito_pendientes` (`boolean`, default `false`) y `docs_credito_regularizado_at` (`timestamp`, nullable) a `solicitudes_compra_alistamiento`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_17_111500_add_credito_columns_to_solicitudes_compra_table.php`
  - `app/Models/SolicitudCompraAlistamiento.php`
  - `app/Http/Controllers/ComprasController.php` (`index`, `saldar`, `subirDocsCredito`)
  - `routes/web.php`
  - `resources/js/Pages/Compras/Index.vue`
  - `tests/Feature/ComprasCreditoProveedorTest.php`
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ejecutados).


---

## 2026-12-17 — Alistamiento: Nueva Función «Crear Orden de Compras» Adicional (Reciclaje Bloques C y D)

- **Resumen funcional:**
  - Se extrajeron los **Bloques C (Catálogo Dinámico de Repuestos)** y **D (Catálogo Dinámico de Accesorios)** de `Etapa1InspeccionCompras.vue` al componente reutilizable `resources/js/Components/Alistamiento/BloquesRepuestosAccesorios.vue` (sin duplicar lógica ni estilos).
  - Se añadió el botón **`🛒 Crear orden de compras`** (siempre habilitado) en la cabecera de `Alistamiento/Index.vue`, que abre `CrearOrdenCompraModal.vue` con buscador/selector obligatorio de **Vehículo / Placa** (incluyendo vehículos que ya pasaron la Etapa 1) y los Bloques C y D reciclados.
  - El endpoint `POST /alistamiento/ordenes-compra` (`AlistamientoController::crearOrdenCompra`) reutiliza `AlistamientoEtapa1Service::normalizarInspeccion()` y `construirOrdenesCompras()`, crea las solicitudes individuales en `solicitudes_compra_alistamiento` con `categoria_solicitud = 'repuesto_herramienta'` y `origen = 'Alistamiento - Orden adicional'`, registra el movimiento en el Kardex y notifica a Compras/Administrador.
- **Base de datos:** Sin nuevas migraciones.
- **Archivos creados o modificados:**
  - `routes/web.php`, `app/Http/Controllers/AlistamientoController.php`
  - `resources/js/Components/Alistamiento/BloquesRepuestosAccesorios.vue` (nuevo)
  - `resources/js/Components/Alistamiento/CrearOrdenCompraModal.vue` (nuevo)
  - `resources/js/Components/Alistamiento/Etapa1InspeccionCompras.vue`
  - `resources/js/Pages/Alistamiento/Index.vue`
  - `tests/Feature/AlistamientoOrdenCompraAdicionalTest.php`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).

## 2026-12-17 — Ventas → Compras → Bodega: Desvinculación Lógica por Venta y Stock Permanente Reasignable

- **Resumen funcional:**
  - **Desvinculación lógica al vender (`Vendido`):** En `InventarioVehiculoController::confirmarRecepcionDocumentacionVenta()`, cuando un vehículo pasa a estado `Vendido`, se invoca `SolicitudCompraAlistamiento::liberarRepuestosPorVenta()` para ubicar automáticamente todas las solicitudes `repuesto_herramienta` aún no despachadas (`estado` distinto de `despachado`, `asignado_bodega` o `cancelado`). No se eliminan filas ni se borran `id_vehiculo`/`placa_referencia`; se marcan `desvinculado_logico = true`, `motivo_desvinculacion = 'vehiculo_vendido'`, `desvinculado_at = now()`, `disponible_bodega_permanente = true` y `modelo_referencia` (`marca + modelo`), registrando cada liberación en `movimientos_vehiculos`.
  - **Stock permanente en Bodega:** `BodegaController::index()` expone `stockPermanente` y `resumen.stock_permanente_count`. En `resources/js/Pages/Bodega/Index.vue` se añadió la pestaña **`📦 Stock Permanente / Liberados por Venta`** con contador y tabla (Repuesto/Herramienta, Modelo compatible, Vehículo de origen, Fecha de liberación y Estado).
  - **Alerta inteligente y reasignación en 1 clic en Compras:** `ComprasController::index()` compara cada solicitud pendiente/en gestión (no desvinculada) contra el stock permanente (normalizando ASCII/mayúsculas para `marca + modelo` y nombre del ítem, evitando falsos positivos por marca compartida) y adjunta `coincidencias_bodega`. En `resources/js/Pages/Compras/Index.vue` se muestra el bloque **`📦 Stock disponible en Bodega — No es necesario comprar`** con el botón **`✓ Asignar desde Bodega (Sin comprar)`** y badges para estados `asignado_bodega` y `desvinculado_logico`.
  - **Endpoint de reasignación:** `POST /compras/{solicitud}/asignar-desde-bodega` (`compras.asignar-desde-bodega`) bloquea ambos registros dentro de `DB::transaction`, marca el ítem libre con `disponible_bodega_permanente = false` y `vehiculo_reasignado_id` (preservando la placa original), resuelve la nueva solicitud en estado `asignado_bodega` con `pendiente_recepcion_bodega = true` sin duplicar gasto, registra Kardex en `movimientos_vehiculos` y notifica a los roles `Bodega` y `Administrador`.
- **Base de datos:**
  - Migración `database/migrations/2026_12_17_115000_add_stock_permanente_bodega_columns_to_solicitudes_compra_table.php` (agrega `desvinculado_logico`, `motivo_desvinculacion`, `desvinculado_at`, `disponible_bodega_permanente`, `modelo_referencia` y `vehiculo_reasignado_id` en `solicitudes_compra_alistamiento` con índices de nombre corto `sca_desvinculado_idx`, `sca_disp_bodega_perm_idx`, `sca_modelo_ref_idx` y `sca_veh_reasignado_idx`).
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_17_115000_add_stock_permanente_bodega_columns_to_solicitudes_compra_table.php` (nuevo)
  - `app/Models/SolicitudCompraAlistamiento.php`
  - `app/Http/Controllers/InventarioVehiculoController.php`
  - `app/Http/Controllers/ComprasController.php`
  - `app/Http/Controllers/BodegaController.php`
  - `routes/web.php`
  - `resources/js/Pages/Bodega/Index.vue`
  - `resources/js/Pages/Compras/Index.vue`
  - `tests/Feature/StockPermanenteBodegaVentaTest.php` (nuevo)
- **Rutas, permisos y seguridad:**
  - `POST /compras/{solicitud}/asignar-desde-bodega` (`compras.asignar-desde-bodega`) protegida bajo `middleware(['auth', 'role:Compras|Administrador'])`.
  - No se manipulan nuevos archivos confidenciales; se conserva intacto el almacenamiento privado en disco `local`.
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ambos ya ejecutados).

## 2026-12-17 — Mis Ventas / Inventario: Transición Inmediata a `Vendido` y Alerta en Runtime para Documentos Pendientes

- **Resumen funcional:**
  - En `MisVentasController` (`registrarFormaPago()` cuando no requiere aprobación de crédito y `aprobarCredito()` cuando se aprueba el crédito), las ventas pasan el vehículo inmediatamente a estado **`Vendido`** en lugar de `Pendiente entrega documentación física`, conservando intactos el flujo de checklist de entrega física y los datos de `ventas`.
  - En `InventarioConsultaService::adjuntarEntregaDocumentacionVenta()` (consumido por `InventarioVehiculoController::index`), se calcula en **runtime** (sin nuevas columnas ni migraciones en BD) el booleano `pendiente_recibir_docs_venta` cuando el vehículo está en estado `Vendido`, el usuario tiene acceso administrativo (`Administración` / `Administrador`) y el checklist de entrega física aún no fue confirmado como recibido por Administración.
  - En `resources/js/Pages/Vehiculos/Inventario.vue`, se muestra el badge ámbar **`⚠ Pendiente recibir docs vendedor`** junto al estado `Vendido` únicamente para `Administración` / `Administrador`, y se mantiene el vehículo en la pestaña activa hasta que se complete la recepción.
- **Base de datos:** Sin migraciones ni nuevas columnas.
- **Archivos modificados:**
  - `app/Http/Controllers/MisVentasController.php`
  - `app/Services/Inventario/InventarioConsultaService.php`
  - `resources/js/Pages/Vehiculos/Inventario.vue`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).

## 2026-12-17 — Bodega / Mis Ventas: Disparo Automático y Barrido de Seguridad para Traspaso a Inventario Permanente

- **Resumen funcional:**
  - En `SolicitudCompraAlistamiento::liberarRepuestosPorVenta()` se recarga la relación `estado` y se exige como única condición de vehículo que su estado sea **`Vendido`** (sin esperar estados posteriores como `Entregado` ni bloqueos intermedios). Al liberar, se conserva `id_vehiculo`/`placa_referencia`, se guarda `modelo_referencia`, se registra en `movimientos_vehiculos` y se limpia `pendiente_recepcion_bodega = false`.
  - Se agregó `SolicitudCompraAlistamiento::fueDespachadoFisicamente()` para evitar liberar repuestos ya despachados físicamente, cubriendo tanto el estado explícito (`despachado`/`entregado`) como el despacho histórico mediante `BodegaElemento` (`en_custodia = false` vinculado por `BodegaKardex` / `observaciones`).
  - Se agregó `SolicitudCompraAlistamiento::sincronizarRepuestosVehiculosVendidos()` como barrido de seguridad ejecutado al inicio de `BodegaController::index()`, además de filtrar `desvinculado_logico = false` en `recepcionesPendientesCompra` y marcar `estado = 'despachado'` en `BodegaController::despacharElemento()` cuando el elemento proviene de una solicitud de compra.
  - En `MisVentasController` (`registrarFormaPago()` y `aprobarCredito()`), al pasar el vehículo a **`Vendido`**, se invoca inmediatamente `SolicitudCompraAlistamiento::liberarRepuestosPorVenta()`.
- **Base de datos:** Sin migraciones ni nuevas columnas.
- **Archivos modificados:**
  - `app/Models/SolicitudCompraAlistamiento.php`
  - `app/Http/Controllers/MisVentasController.php`
  - `app/Http/Controllers/BodegaController.php`
  - `tests/Feature/StockPermanenteBodegaVentaTest.php`

## 2026-12-17 — Alistamiento Etapa 4: Recomendación Inteligente de Patio Destino

- **Resumen funcional:**
  - Nuevo servicio extensible `App\Services\Vehiculos\RecomendadorPatioService`:
    - `extraerModeloBase()`: normaliza (mayúsculas, sin tildes), elimina cilindrajes (`2.8`, `1.6L`, `2800`) y sufijos de versión/motor/transmisión/combustible, y reconoce modelos compuestos (`D-MAX`/`D MAX`, `CR-V`, `CX-5`, `LAND CRUISER`, `GRAND VITARA`, etc.). Ej.: `COLORADO HIGH COUNTRY AC 2.8 CD 4X4 TA DIESEL` → `COLORADO`.
    - `recomendarParaVehiculo()` / `recomendarParaModelo()`: una sola consulta del inventario con estado `Disponible` asignado a patio (excluye el propio vehículo, vendidos y el patio técnico `Alistamiento`), y ranking por pipeline de criterios (`criterios()`): 1) menor `coincidencias_modelo`, 2) menor `total_disponibles`, 3) gancho reservado `indice_ventas_modelo` (`indiceVentasHistoricas()`, hoy `null`) para rotación histórica de Ventas, 4) nombre ASC.
    - Devuelve `modelo_base_detectado`, `patio_recomendado_id/nombre`, `motivo`, `criterio_aplicado` (`menor_coincidencia_modelo`, `desempate_inventario_total`, `desempate_nombre`) y `ranking_patios`.
  - `AlistamientoController::index()` adjunta `recomendacion_patio` a cada vehículo listo para Etapa 4 (inventario precargado una sola vez, sin N+1).
  - `Etapa4CierrePatio.vue`: banner `★ Patio Recomendado`, modelo base, motivo/criterio, botón `Aplicar recomendación`, desglose por patio y conteos en las opciones del `<select>`. Es solo una sugerencia: el usuario puede elegir otro patio.
- **Base de datos:** Sin migraciones.
- **Archivos creados o modificados:**
  - `app/Services/Vehiculos/RecomendadorPatioService.php` (nuevo)
  - `app/Http/Controllers/AlistamientoController.php`
  - `resources/js/Components/Alistamiento/Etapa4CierrePatio.vue`
  - `tests/Feature/RecomendadorPatioServiceTest.php` (nuevo)
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).

## 2026-12-17 — Alistamiento: Recomendación de Patio Visible desde el Principio (Etapa 1 en Adelante)

- **Resumen funcional:**
  - En `AlistamientoController::index()`, se eliminó la restricción `listo_para_etapa4` para calcular `recomendacion_patio` en **todos** los vehículos en Alistamiento (sin importar la etapa), manteniendo la precarga única del inventario disponible con `RecomendadorPatioService::cargarInventarioDisponible()`.
  - En `TarjetaVehiculoAlistamiento.vue` y en el modal de `Alistamiento/Index.vue` (cuando la subpestaña activa es Etapa 1, 2 o 3), se muestra una pastilla/franja compacta con el patio sugerido, el modelo base detectado y el motivo. `Etapa4CierrePatio.vue` conserva el banner completo con el botón `Aplicar recomendación`, el desglose por patio y los conteos en el `<select>`.
- **Base de datos:** Sin migraciones.
- **Archivos modificados:**
  - `app/Http/Controllers/AlistamientoController.php`
  - `resources/js/Components/Alistamiento/TarjetaVehiculoAlistamiento.vue`
  - `resources/js/Pages/Alistamiento/Index.vue`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).

## 2026-12-18 — Reestructuración a «Costos», Tarifas/Notaría por Proveedor y Backend de «Pago a Proveedores»

- **Resumen funcional:**
  - **Módulo `Costos`:** Se renombraron las etiquetas y referencias de «Pagos y Costos» a «Costos» (`AuthenticatedLayout.vue`, `CostosVehiculos/Index.vue`, `AlistamientoController.php`, `InventarioVehiculoController.php`, `routes/web.php`) conservando intactas las rutas `costos-vehiculos.*` y añadiendo el alias `/costos` (`costos.index`) que redirige a `/costos-vehiculos`.
  - **Notaría y tarifas por proveedor:** Se agregó el tipo `'Notaria' => 'Notaría'` en `Proveedor::TIPOS`, la columna `proveedores.notaria_id` y la tabla `proveedor_tarifas`. `ProveedorController` expone `notarias` y `tiposContrato` en `index()`, permite asignar `notaria_id` y sincronizar `tarifas` en `store()`/`update()`, y bloquea eliminar proveedores con órdenes de pago registradas.
  - **Orden automática a notaría al aprobar expediente:** En `ValidacionDocumentosController::decidir()`, al aprobar un expediente con `id_tipo_contrato` y proveedor vinculado (`datos_ingreso.id_proveedor` o `vehiculos.id_proveedor`), se busca la notaría asignada y su tarifa activa coincidente con el tipo de contrato y se crea automáticamente una orden en `ordenes_pago_proveedores` (`estado = 'pendiente'`, sin duplicados por `expediente_id` + `concepto`), registrando en `movimientos_vehiculos` cuando el vehículo ya existe. Si falta notaría o tarifa, **no bloquea** la aprobación y retorna `warning` en sesión.
  - **Módulo `Pago a Proveedores` (Backend):** Nuevo `PagoProveedorController` con `index()` (filtros por `estado`, `proveedor_id` y búsqueda por placa/orden/concepto; responde Inertia o JSON), `marcarPagado()` (comprobante en disco privado `local`), `anular()` (con motivo obligatorio) y `descargarComprobante()` (cabecera `X-Content-Type-Options: nosniff`).
- **Base de datos:**
  - Migración `database/migrations/2026_12_18_143000_create_pago_proveedores_y_tarifas_tables.php` (agrega `proveedores.notaria_id`, crea `proveedor_tarifas` y `ordenes_pago_proveedores` con índices/FKs de nombre corto e idempotencia con `Schema::hasTable`/`hasColumn`).
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_18_143000_create_pago_proveedores_y_tarifas_tables.php` (nuevo)
  - `app/Models/Proveedor.php`, `app/Models/ProveedorTarifa.php` (nuevo), `app/Models/OrdenPagoProveedor.php` (nuevo)
  - `app/Http/Controllers/ProveedorController.php`, `app/Http/Controllers/ValidacionDocumentosController.php`, `app/Http/Controllers/PagoProveedorController.php` (nuevo)
  - `app/Http/Controllers/AlistamientoController.php`, `app/Http/Controllers/InventarioVehiculoController.php`, `routes/web.php`
  - `resources/js/Layouts/AuthenticatedLayout.vue`, `resources/js/Pages/CostosVehiculos/Index.vue`
  - `tests/Feature/PagoProveedoresNotariaTest.php` (nuevo)
- **Rutas, permisos y seguridad:**
  - Grupo `/pagos-proveedores` (`pagos-proveedores.index`, `marcar-pagado`, `anular`, `comprobante.ver`) bajo `middleware(['auth', 'role:Administrador|Administracion|Administración|Administrativo|Contabilidad'])`.
  - Comprobantes de pago almacenados exclusivamente en disco privado `local` (`pagos-proveedores/{id}/comprobantes`) y servidos con `X-Content-Type-Options: nosniff`.
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ambos ya ejecutados).

## 2026-12-18 — Frontend: Menú «Pago a proveedores», Notaría/Tarifas en Proveedores y Vista `PagosProveedores/Index.vue`

- **Resumen funcional:**
  - En `AuthenticatedLayout.vue` se mantiene **`Costos`** y se agregó la entrada **`Pago a proveedores`** (barra principal, dropdown escritorio y menú móvil) apuntando a `route('pagos-proveedores.index')` para `Administrador`/`Administración`/`Contabilidad`.
  - En `resources/js/Pages/Proveedores/Index.vue` se agregaron el selector opcional de **Notaría asignada** (`notaria_id`, oculto cuando el tipo es `Notaria`) y la sección dinámica **Tarifas del proveedor** (`concepto` con `<datalist>` de `tiposContrato`, `monto` y `activo`).
  - Se creó `resources/js/Pages/PagosProveedores/Index.vue` con tabla (`N° Orden`, `Vehículo / Placa`, `Concepto / Tipo contrato`, `Beneficiario (Notaría / Proveedor)`, `Monto`, `Estado`, `Fecha emisión` y `Acciones`), filtros por estado/proveedor/búsqueda, modales de **Registrar pago** (comprobante privado opcional + observaciones) y **Anular** (motivo obligatorio), y enlaces para ver/descargar comprobante cuando existe.
- **Base de datos:** Sin migraciones adicionales.
- **Archivos creados o modificados:**
  - `resources/js/Layouts/AuthenticatedLayout.vue`
  - `resources/js/Pages/Proveedores/Index.vue`
  - `resources/js/Pages/PagosProveedores/Index.vue` (nuevo)
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).

## 2026-12-18 — Catálogo Maestro de Notarías y Conexión con Proveedores / Pago a Proveedores

- **Resumen funcional:**
  - Se creó la tabla y modelo `Notaria` (`notarias`) e integró en el módulo existente de **Catálogos** (`AdminCatalogosController` y `resources/js/Pages/Admin/Catalogos/Index.vue`) bajo el grupo **Comercial y Financiero**, reutilizando sus rutas genéricas (`store`, `update`, `toggle-activo`) y middleware de roles.
  - Se actualizó `proveedores.notaria_id` para referenciar `notarias.id` y se añadió `ordenes_pago_proveedores.notaria_id` (FK nullable a `notarias.id`).
  - `ProveedorController` y `Proveedores/Index.vue` ahora leen las notarías activas desde `notarias` (mostrando aviso si aún no hay ninguna registrada en Catálogos).
  - `ValidacionDocumentosController::generarOrdenPagoNotariaAlAprobar()` resuelve la notaría desde `notarias` y la tarifa activa desde `proveedorOrigen->tarifas`, guardando `notaria_id` en la orden generada.
  - `PagoProveedorController` carga la relación `notaria` y expone su nombre como beneficiario principal.
- **Base de datos:**
  - Migración `database/migrations/2026_12_18_144500_create_notarias_table.php` (crea `notarias`, actualiza FK `prov_notaria_cat_fk` en `proveedores.notaria_id` y agrega `ordenes_pago_proveedores.notaria_id`).
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_18_144500_create_notarias_table.php` (nuevo)
  - `app/Models/Notaria.php` (nuevo), `app/Models/Proveedor.php`, `app/Models/OrdenPagoProveedor.php`
  - `app/Http/Controllers/AdminCatalogosController.php`, `app/Http/Controllers/ProveedorController.php`, `app/Http/Controllers/ValidacionDocumentosController.php`, `app/Http/Controllers/PagoProveedorController.php`
  - `resources/js/Pages/Admin/Catalogos/Index.vue`, `resources/js/Pages/Proveedores/Index.vue`
  - `tests/Feature/PagoProveedoresNotariaTest.php`
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ambos ya ejecutados).

## 2026-12-18 — Tarifas de Notaría Movidas de Proveedores a Catálogos → Notarías

- **Resumen funcional:**
  - Se creó la tabla y modelo `NotariaTarifa` (`notaria_tarifas`) asociada a `Notaria` (`tarifas()`).
  - En `AdminCatalogosController` y `resources/js/Pages/Admin/Catalogos/Index.vue` se trasladó la gestión dinámica de tarifas (`concepto` / `tipo_contrato` + `monto` + `activo`) dentro del modal de crear/editar **Notarías**, mostrando también el contador de tarifas activas en la tabla.
  - En `ProveedorController` y `resources/js/Pages/Proveedores/Index.vue` se eliminó la sección/validación de `tarifas`, conservando únicamente el selector **Notaría asignada** (`notaria_id`) con la nota *"Las tarifas se administran en Catálogos → Notarías"*.
  - En `ValidacionDocumentosController::generarOrdenPagoNotariaAlAprobar()`, la tarifa activa se consulta ahora directamente en `notaria_tarifas` mediante `$notaria->tarifas` (manteniendo el comportamiento no bloqueante con `warning` si falta tarifa).
- **Base de datos:**
  - Migración `database/migrations/2026_12_18_150000_create_notaria_tarifas_table.php` (crea `notaria_tarifas` con FK `nt_notaria_fk` a `notarias.id` y único `['notaria_id', 'concepto']`).
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_18_150000_create_notaria_tarifas_table.php` (nuevo)
  - `app/Models/NotariaTarifa.php` (nuevo), `app/Models/Notaria.php`
  - `app/Http/Controllers/AdminCatalogosController.php`, `app/Http/Controllers/ProveedorController.php`, `app/Http/Controllers/ValidacionDocumentosController.php`
  - `resources/js/Pages/Admin/Catalogos/Index.vue`, `resources/js/Pages/Proveedores/Index.vue`
  - `tests/Feature/PagoProveedoresNotariaTest.php`
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ambos ya ejecutados).

## 2026-12-18 — Ingreso de Vehículos (`Empresa`): Selección de Método de Pago en Ingreso y Precarga Bloqueada en Documentos

- **Resumen funcional:**
  - En `resources/js/Pages/Vehiculos/Ingreso.vue` (flujo de auditoría y formulario manual) se habilitó el selector obligatorio **Método de pago** (`form.forma_pago`) junto a **Costo de adquisición** cuando la categoría es **`empresa`**, con las opciones `contado` (*De contado*), `cuotas` (*Por cuotas*) y `credito` (*A crédito*). Se mantiene intacto el comportamiento de **`particular`** y **`nuevos`**.
  - En `app/Services/VehiculoIngreso/VehiculoIngresoService.php`, se amplió la validación `required` de `forma_pago` para aplicar tanto a `particular` como a `empresa` (guardándose en la columna existente `validacion_documentos.forma_pago`, sin nuevas migraciones).
  - En `resources/js/Components/ValidacionDocumentos/GestionPagosCard.vue` (Paso 3 de `ValidacionDocumentos/Show.vue`), cuando `categoria_ingreso === 'empresa'` y ya existe `forma_pago` definido desde Ingreso, el selector se inicializa con ese valor y se muestra bloqueado en solo lectura con el badge **`Definido en Ingreso: [De contado / Por cuotas / A crédito]`**, conservando intactos los campos operativos de cada método.
- **Base de datos:** Sin migraciones (se reutilizó `validacion_documentos.forma_pago`).
- **Archivos modificados:**
  - `app/Services/VehiculoIngreso/VehiculoIngresoService.php`
  - `resources/js/Pages/Vehiculos/Ingreso.vue`
  - `resources/js/Components/ValidacionDocumentos/GestionPagosCard.vue`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).

## 2026-12-18 — Validación de Documentos: Crédito de adquisición (personalizado y > 6 meses)

- **Resumen funcional:** 
egistrarFormaPago acepta, para `credito`, las modalidades `abierto` (cuotas manuales cuya suma debe igualar costo de adquisición − entrada) y `mayor_6_meses` (meses ≥ 7, `fecha_siguiente_pago` y `cuota_mensual` opcional; sin cuota usa la tasa de `tasas_interes`). Ambas quedan en `creditos.estado = pendiente_aprobacion_credito` hasta que Administrativo/Administrador las apruebe o rechace (`decidirCredito`), con registro en Kardex (`movimientos_vehiculos`). Si no se envía `modalidad_credito` se mantiene el crédito simple anterior. `contado`, `cuotas` y MisVentas no cambian.
- **Base de datos:** Sin migraciones; se reutilizan `creditos` (`validacion_documento_id`, `id_vehiculo`) y `cuotas_credito` (`id_venta` nulo). Entrada opcional con comprobante en `pagos_vehiculos` (tipo `entrada`).
- **Archivos modificados:** `app/Http/Controllers/ValidacionDocumentosController.php` (props `credito` ampliado con cuotas y `puede_aprobar_credito` en `show`), `routes/web.php`.
- **Rutas y seguridad:** `PATCH /validacion-documentos/{validacion}/decidir-credito` (`validacion-documentos.credito.decidir`), middleware `role:Administrador|Administracion|Administración|Administrativo`. Comprobante de entrada en disco privado.
- **Comandos en local:** ninguno.

## 2026-12-18 — Validación de Documentos (Paso 3): interfaz de Crédito personalizado y > 6 meses

- **Resumen funcional:** en `resources/js/Components/ValidacionDocumentos/GestionPagosCard.vue` (Paso 3 de `ValidacionDocumentos/Show.vue`) la opción `credito` replica el módulo de Mis Ventas: selector Crédito personalizado (cuotas manuales hasta completar saldo a financiar) / Crédito > 6 meses (valor mensual fijo, meses mín. 7, siguiente pago y tabla proyectada), entrada con comprobante opcional, aviso de Pendiente de aprobación y botones Aprobar/Rechazar Crédito solo si `puede_aprobar_credito` (Administrativo/Administrador). `contado`, `cuotas` (con lector OCR) y la forma de pago precargada de `empresa` no cambian.
- **Base de datos:** sin cambios.
- **Archivos modificados:** `resources/js/Components/ValidacionDocumentos/GestionPagosCard.vue`.
- **Rutas:** usa `validacion-documentos.pago.store` y `validacion-documentos.credito.decidir`; comprobantes en disco privado.
- **Comandos en local:** `npm run build` (ejecutado).

## 2026-12-18 — Lotes de Proveedores (`Empresa`) y Solo Factura en Validación de Documentos

- **Resumen funcional:**
  - **Agrupación automática por Lote (`Empresa`):** Se crearon las tablas `lotes_proveedores` (modelo `LoteProveedor`) y `lote_pagos_proveedores` (modelo `LotePagoProveedor`), y se añadieron `id_lote_proveedor` y `estado_pago_proveedor` en `vehiculos`, más `id_lote_proveedor` y `ruta_factura` en `validacion_documentos`. Al ingresar un vehículo de categoría `empresa` en `VehiculoIngresoService`, `LoteProveedor::registrarVehiculoEnLote()` busca o crea el lote por `(id_proveedor, fecha_lote = created_at)` (`LOT-YYYYMMDD-P{id_proveedor}`), recalcula `monto_total`, `saldo_pendiente` y `estado` (volviendo a `parcialmente_pagado` si se añade una unidad a un lote ya pagado) sin duplicar totales entre `validacion_documentos` y `vehiculos`, y registra el movimiento en `movimientos_vehiculos`.
  - **Validación de Documentos (`Empresa` — solo Factura):** En `ValidacionDocumentos/Show.vue` se renderiza el nuevo componente `FacturaEmpresaCard.vue` en lugar de `GestionPagosCard.vue` cuando `categoria_ingreso === 'empresa'`, mostrando el aviso informativo de gestión por lote (con enlace a `Pago a Proveedores` y resumen del lote) y el formulario para subir únicamente la **Factura** (PDF/imagen en disco privado `local`). `ValidacionDocumentosController::subirFacturaEmpresa()` almacena la factura en disco `local`, ingresa el vehículo al inventario y aprueba el expediente; `descargarFacturaEmpresa()` sirve el archivo con `X-Content-Type-Options: nosniff`; y `registrarFormaPago()` rechaza envíos para `empresa`. Las categorías `particular` y `nuevos` y el módulo de Alistamiento no se modifican.
- **Base de datos:**
  - Migración `database/migrations/2026_12_18_154000_create_lotes_proveedores_tables.php` (con `Schema::hasTable`/`hasColumn` e índices/FKs de nombre corto).
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_18_154000_create_lotes_proveedores_tables.php` (nuevo)
  - `app/Models/LoteProveedor.php` (nuevo), `app/Models/LotePagoProveedor.php` (nuevo), `app/Models/Vehiculo.php`, `app/Models/ValidacionDocumento.php`, `app/Models/Proveedor.php`
  - `app/Services/VehiculoIngreso/VehiculoIngresoService.php`, `app/Http/Controllers/ValidacionDocumentosController.php`, `routes/web.php`
  - `resources/js/Components/ValidacionDocumentos/FacturaEmpresaCard.vue` (nuevo), `resources/js/Pages/ValidacionDocumentos/Show.vue`
  - `tests/Feature/LotesProveedoresEmpresaTest.php` (nuevo)
- **Rutas, permisos y seguridad:**
  - `POST /validacion-documentos/{validacion}/factura` (`validacion-documentos.factura.store`) y `GET /validacion-documentos/{validacion}/factura` (`validacion-documentos.factura.ver`) bajo el middleware `auth` existente del módulo. Facturas almacenadas exclusivamente en disco privado `local`.
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ambos ya ejecutados).

## 2026-12-18 — Pago a Proveedores: Pestaña «Lotes de Vehículos (Empresa)», 4 Modalidades de Pago y Alertas de Vencimiento

- **Resumen funcional:**
  - **Listado y alertas en `PagoProveedorController@index` / `PagosProveedores/Index.vue`:** Se agregó la pestaña **`Lotes de Vehículos (Empresa)`** con contador de lotes pendientes/parciales y banner superior rojo/ámbar que alerta sobre lotes con saldo pendiente, cuotas vencidas (`< hoy`) o próximas a vencer (`<= 5 días`).
  - **Detalle del Lote (`PagoProveedorController@showLote` / `PagosProveedores/LoteShow.vue`):** Muestra tarjetas KPI (`Total Lote`, `Pagado`, `Saldo Pendiente`), tabla de vehículos con su `costo_adquisicion` individual y estado de pago, historial de pagos/cuotas con badges (`Pagado`, `Parcialmente pagado`, `Pendiente`, `Próximo a vencer`, `Vencido`) y comprobantes privados.
  - **4 Modalidades de Pago (`registrarPagoLote` y `saldarCuotaLote`, atómicas con `DB::transaction` y `lockForUpdate`):**
    1. `contado_lote`: salda todo el saldo pendiente del lote con comprobante obligatorio y marca lote y vehículos como `pagado`.
    2. `contado_vehiculo`: salda un vehículo específico del lote; deja el lote en `parcialmente_pagado` si quedan otros pendientes o en `pagado` cuando el saldo llega a `$0.00`.
    3. `50_50`: registra el 50% inicial con comprobante y genera automáticamente la segunda cuota pendiente por el otro 50% con `fecha_vencimiento = now()->addDays(30)`.
    4. `credito_total`: programa cuotas y fechas de vencimiento editables (con generador mensual automático) sin exigir comprobante al inicio, para saldarlas individualmente con comprobante mediante `saldarCuotaLote`.
  - **OCR y almacenamiento privado:** Tanto el registro de pago inicial como el modal de saldar cuota reutilizan `<LectorComprobanteForm />` y almacenan todo comprobante exclusivamente en disco privado `local` (`pagos-proveedores/lotes/{id}/comprobantes`), servido bajo `auth` con `X-Content-Type-Options: nosniff` y dejando constancia en `movimientos_vehiculos`.
- **Base de datos:** Sin nuevas migraciones (usa `lotes_proveedores` y `lote_pagos_proveedores`).
- **Archivos creados o modificados:**
  - `routes/web.php`, `app/Http/Controllers/PagoProveedorController.php`
  - `resources/js/Pages/PagosProveedores/Index.vue`
  - `resources/js/Pages/PagosProveedores/LoteShow.vue` (nuevo)
  - `tests/Feature/LotesProveedoresEmpresaTest.php`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).

## 2026-12-18 — Escáner de Matrícula: Validación Flexible de PDFs con MIME Alternativo (`application/octet-stream` / `application/x-pdf`)

- **Resumen funcional:**
  - Se reemplazó la regla estricta `mimes:jpg,jpeg,png,webp,pdf` por `extensions:pdf,jpg,jpeg,png,webp` + `mimetypes:application/pdf,application/x-pdf,application/acrobat,applications/vnd.pdf,text/pdf,text/x-pdf,application/octet-stream,image/jpeg,image/png,image/webp` con límite `max:20480` y mensajes en español en `VehiculoIngresoController::escanearYCompararMatricula()`, `ValidacionDocumentosController::escanearMatricula()` y `VehiculoIngresoService` (`documento_matricula`).
  - En `GeminiMatriculaOcrService::extraerDatosMatricula()`, se normaliza `mime_type` a `'application/pdf'` cuando la extensión es `.pdf` o el MIME detectado es alternativo/genérico (`application/x-pdf`, `application/octet-stream`, etc.) antes de enviarlo en `inline_data` a Gemini Vision.
  - En `EscanerAuditoriaMatricula.vue` (usado por `Vehiculos/Ingreso.vue` y `ValidacionDocumentos/Show.vue`), se actualizó `accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/*"` y se añadió validación por extensión (`/\.pdf$/i`) además de `file.type`.
- **Base de datos:** Sin migraciones.
- **Archivos creados o modificados:**
  - `app/Http/Controllers/VehiculoIngresoController.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `app/Services/VehiculoIngreso/VehiculoIngresoService.php`
  - `app/Services/VehiculoIngreso/GeminiMatriculaOcrService.php`
  - `resources/js/Components/EscanerAuditoriaMatricula.vue`
  - `tests/Feature/MatriculaPdfMimeAlternativoTest.php` (nuevo)
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).

## 2026-12-18 — Lotes de Proveedores y Solo Factura Extendidos a Categoría `Nuevos`

- **Resumen funcional:**
  - En `VehiculoIngresoService.php` y `ValidacionDocumentosController.php`, se extendió la agrupación automática en `lotes_proveedores` (por `id_proveedor` y `fecha_lote`) y el bloqueo de `registrarFormaPago` / subida exclusiva de **Factura** en disco privado `local` de `'empresa'` a **`['empresa', 'nuevos']`**, registrando en `movimientos_vehiculos` también para `nuevos`.
  - En `ValidacionDocumentos/Show.vue` y `FacturaEmpresaCard.vue`, el Paso 3 muestra el aviso informativo *"El pago de vehículos categoría Empresa / Nuevos se gestiona por Lote en el módulo Pago a Proveedores."* y solicita únicamente la **Factura** para ambas categorías.
  - En `PagoProveedorController.php`, `PagosProveedores/Index.vue` y `PagosProveedores/LoteShow.vue`, la pestaña se renombró a **`Lotes de Vehículos (Empresa / Nuevos)`** y cada vehículo en el detalle del lote muestra un badge **`Nuevo`** o **`Empresa`**, manteniendo intactas las 4 modalidades de pago, OCR y alertas de pendientes/vencidos.
- **Base de datos:** Sin migraciones.
- **Archivos modificados:**
  - `app/Services/VehiculoIngreso/VehiculoIngresoService.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `app/Http/Controllers/PagoProveedorController.php`
  - `resources/js/Pages/ValidacionDocumentos/Show.vue`
  - `resources/js/Components/ValidacionDocumentos/FacturaEmpresaCard.vue`
  - `resources/js/Pages/PagosProveedores/Index.vue`
  - `resources/js/Pages/PagosProveedores/LoteShow.vue`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).

## 2026-12-18 — Inventario: Anulación de Vehículo con Doble Aprobación Secuencial (`Contabilidad` → `Administrador`)

- **Resumen funcional:**
  - Se creó la tabla `solicitudes_anulacion_vehiculo` (modelo `SolicitudAnulacionVehiculo`) y se garantizó el estado **`Inactivo`** en `estado_vehiculos`.
  - Flujo estricto en 2 aprobaciones secuenciales (en `InventarioVehiculoController`, atómico con `DB::transaction` y `lockForUpdate`):
    1. `POST /vehiculos/{vehiculo}/solicitar-anulacion`: crea solicitud en `pendiente_contabilidad` con motivo obligatorio, registra en Kardex y notifica a `Contabilidad` (bloquea si ya hay solicitud activa o si el vehículo está `Inactivo`/`Vendido`/`Entregado`).
    2. `POST /vehiculos/anulacion/{solicitud}/aprobar-contabilidad` (`Contabilidad`/`Administrador`): valida `estado === 'pendiente_contabilidad'`, pasa a `pendiente_admin`, registra en Kardex y notifica a `Administrador` (sin inactivar aún el vehículo).
    3. `POST /vehiculos/anulacion/{solicitud}/aprobar-admin` (`Administrador`): exige estrictamente `estado === 'pendiente_admin'`, marca la solicitud `aprobada`, pasa el vehículo a estado **`Inactivo`** y registra en Kardex (conservando el registro en BD).
    4. `POST /vehiculos/anulacion/{solicitud}/rechazar` (`Contabilidad`/`Administrador` según etapa): marca `rechazada` con observación opcional y mantiene el vehículo activo.
  - `InventarioConsultaService::obtenerDatosDashboard()` excluye los vehículos con estado `Inactivo` del listado (no aparecen ni en Inventario activo ni en Vendidos) y carga `solicitud_anulacion_activa` en una sola consulta sin N+1.
  - En `Inventario.vue` y `DetalleVehiculoModal.vue`, se agregó el botón **`Anular vehículo`** (modal con motivo obligatorio), los badges **`Anulación pendiente: Contabilidad`** / **`Anulación pendiente: Administrador`** y los botones **Aprobar / Rechazar** habilitados estrictamente según rol y etapa.
- **Base de datos:**
  - Migración `database/migrations/2026_12_18_173500_create_solicitudes_anulacion_vehiculo_table.php`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_18_173500_create_solicitudes_anulacion_vehiculo_table.php` (nuevo)
  - `app/Models/SolicitudAnulacionVehiculo.php` (nuevo)
  - `app/Services/Inventario/InventarioConsultaService.php`, `app/Http/Controllers/InventarioVehiculoController.php`, `routes/web.php`
  - `resources/js/Pages/Vehiculos/Inventario.vue`, `resources/js/Components/Vehiculos/DetalleVehiculoModal.vue`
  - `tests/Feature/AnulacionVehiculoDobleAprobacionTest.php` (nuevo)
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ambos ya ejecutados).

## 2026-12-18 — Validación de Documentos (`Empresa` y `Nuevos`): Retiro en Cabecera y Control de Llaves con Duplicado

- **Resumen funcional:**
  - Exclusivamente para las categorías **`Empresa`** y **`Nuevos`** en `ValidacionDocumentos/Show.vue`:
    - Se reubicó el botón **`✓ Confirmar Listo para Retirar`** (o el badge `✓ Listo para Retirar` una vez confirmado) a la **cabecera superior** junto al estado del expediente, manteniendo intacta la lógica backend de `ValidacionDocumentosController::marcarListoParaRetirar`.
    - Se reemplazó el bloque de **Control de Llaves** (antes exclusivo de `Empresa` y solo cantidad numérica) por el flujo de **2 preguntas de duplicado** de `ChecklistDocumentacionLlaves.vue` (solo llaves, sin Matrícula ni RTV), aplicable ahora tanto a **`Empresa`** como a **`Nuevos`**:
      1. *¿Recibió el duplicado de llave?* (`Sí` → cantidad `2` editable, `estado_duplicado_llave = 'recibido'`).
      2. Si `No`: *¿El vehículo tiene segunda llave para hacer seguimiento y pedirla en el futuro?* (`Sí` → `1` llave, `estado_duplicado_llave = 'pendiente_seguimiento'`; `No` → `1` llave, `estado_duplicado_llave = 'sin_duplicado'`).
  - `ValidacionDocumentosController::actualizarLlaves()` persiste `cantidad_llaves_confirmadas`, `recibio_duplicado`, `tiene_segunda_llave` y `estado_duplicado_llave` en `validacion_documentos` y sincroniza esos mismos campos en `vehiculos` (si ya existe en inventario), registrando el movimiento en el Kardex (`movimientos_vehiculos` con tipo `'Recepción de Llaves'`).
  - Verificado que `InventarioConsultaService.php` e `Inventario.vue` ya exponen y renderizan los 3 estados (`recibido`, `pendiente_seguimiento`, `sin_duplicado`) y la alerta interactiva **`⚠ Pedir duplicado`**.
- **Base de datos:** Sin nuevas migraciones (las columnas ya existen en `validacion_documentos` y `vehiculos`).
- **Archivos modificados:**
  - `app/Http/Controllers/ValidacionDocumentosController.php` (`show`, `actualizarLlaves`)
  - `resources/js/Pages/ValidacionDocumentos/Show.vue`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).

## 2026-12-18 — Validación de Documentos: Ocultar Expedientes `empresa` para el Rol `Vendedor`

- **Resumen funcional:**
  - En `ValidacionDocumentosController`, se agregó el helper `debeOcultarEmpresaParaUsuario(?User $user)` que aplica únicamente cuando el usuario tiene rol **`Vendedor`** y no tiene roles de gestión (`Administrador`, `Administración`, `Administrativo`, `Documentacion`, `Documentación`).
  - En `index()`, se excluyen los expedientes con `categoria_ingreso = 'empresa'` (comparación `LOWER(TRIM(...))` y conservando `NULL`) tanto del listado como de los contadores `pendientes`, `totalActivas` y `totalHistorial`.
  - En `show()`, si un usuario solo con rol `Vendedor` intenta abrir un expediente de categoría `empresa` por URL directa, responde con `abort(403, 'No autorizado')`.
- **Base de datos:** Sin cambios.
- **Archivos creados o modificados:**
  - `app/Http/Controllers/ValidacionDocumentosController.php` (`index`, `show`, `debeOcultarEmpresaParaUsuario`)
  - `tests/Feature/ValidacionDocumentosOcultarEmpresaVendedorTest.php` (nuevo)
- **Comandos requeridos en local:** Ninguno (solo backend PHP).

## 2026-12-20 — Módulo Contable Centralizado (Esqueleto Base: IVA Configurable, Retenciones y OCR de Facturas)

- **Resumen funcional:**
  - Se creó la infraestructura base del **Módulo Contable centralizado** (solo para registros nuevos desde hoy, sin backfill), preparado para IVA configurable desde BD (`15%` inicial), cálculo de retenciones (IR / IVA) con códigos SRI, lectura OCR de PDF/imagen de facturas electrónicas y futura generación de XML SRI.
- **Base de datos:**
  - Migración `database/migrations/2026_12_20_190000_create_modulo_contable_tables.php` (idempotente con `Schema::hasTable`):
    - `configuracion_fiscal`: `id`, `clave` (unique), `nombre`, `valor` (`decimal(8,4)`), `activo`. Seed inicial idempotente: `iva_general = 15.0000`.
    - `configuracion_retenciones`: `id`, `codigo_sri`, `tipo` (`IR`|`IVA`), `nombre`, `porcentaje`, `activo`. Seed inicial básico Ecuador (IR: 1%, 1.75%, 2.75%, 8%, 10%; IVA: 10%, 20%, 30%, 70%, 100%).
    - `asientos_contables`: tabla central con `tipo_movimiento` (`egreso`|`ingreso`|`cxp`), `origen_modulo`, índice único compuesto `[referencia_tabla, referencia_id]`, `id_vehiculo` (`string(20)`, placa normalizada coincidiendo con `vehiculos.id_vehiculo`), `id_proveedor`, `user_id`, datos de factura electrónica SRI (`numero_factura`, `clave_acceso_sri`, `fecha_emision_factura`, `ruc_emisor`, `razon_social_emisor`), desglose IVA, retenciones (`retencion_ir_id`, `retencion_iva_id`, FKs `nullOnDelete`), datos de comprobante, rutas privadas (`ruta_factura`, `ruta_comprobante` en disco `local`), `estado` y `datos_ocr_json`.
- **Archivos creados:**
  - `database/migrations/2026_12_20_190000_create_modulo_contable_tables.php`
  - `app/Models/ConfiguracionFiscal.php`, `app/Models/ConfiguracionRetencion.php`, `app/Models/AsientoContable.php`
  - `app/Services/FacturaOcrService.php` (reutiliza `escanear_gemini.cjs` para leer PDF/imagen de facturas electrónicas SRI)
  - `app/Services/ContabilidadService.php` (`obtenerIvaVigente`, `calcularTotalesYRetenciones`, `registrarDesdeModulo`)
- **Seguridad y almacenamiento:** Los campos `ruta_factura` y `ruta_comprobante` almacenan únicamente rutas relativas en el disco privado `'local'`.
- **Comandos requeridos en local:** `php artisan migrate --force` (ya ejecutado).

## 2026-12-20 — Módulo Contable Centralizado: Controlador, Rutas, Vistas Vue y Menú Agrupado

- **Resumen funcional:**
  - Se creó la interfaz y navegación completa del **Módulo Contable** agrupando **Libro Central (Facturas y Pagos)**, **Costos por Vehículo**, **Pago a Proveedores y Lotes** y **Config. IVA y Retenciones** bajo el menú **Contabilidad** en `AuthenticatedLayout.vue` (escritorio en modo plano/agrupado y menú móvil), sin romper ni alterar las rutas existentes de Costos ni Pago a Proveedores.
  - En `Contabilidad/Index.vue`, se incorporaron 5 tarjetas KPI (Total Facturado, Total IVA, Total Retenciones, Total Neto Pagado, Pendiente por Pagar), filtros por `origen_modulo`, `estado` y búsqueda (`numero_factura`, `placa`, `proveedor`, `ruc_emisor`, `numero_comprobante`), tabla unificada con enlaces privados a `Factura` / `Comprobante` y modal de registro con el nuevo componente reutilizable `<LectorFacturaIA />` (lectura OCR de PDF/imagen vía `POST /api/facturas/analizar-ocr` y cálculo en vivo de IVA, retenciones IR/IVA y `total_neto_a_pagar`).
  - En `Contabilidad/Configuracion.vue`, se habilitó la edición del porcentaje de IVA vigente (`iva_general`, `15%` inicial) y el CRUD inline + activación/desactivación de `configuracion_retenciones`.
- **Rutas, permisos y seguridad:**
  - `POST /api/facturas/analizar-ocr` (`facturas.analizar-ocr`, bajo `auth`).
  - Bajo `middleware(['role:Administrador|Administracion|Administración|Administrativo|Contabilidad'])` y prefijo `/contabilidad`:
    - `GET /contabilidad` (`contabilidad.index`), `POST /contabilidad/asientos` (`contabilidad.store`), `GET /contabilidad/asientos/{asiento}/archivo/{tipo}` (`contabilidad.archivo.ver`).
    - `GET /contabilidad/configuracion` (`contabilidad.configuracion`), `PATCH /contabilidad/configuracion/iva` (`contabilidad.configuracion.iva.update`), `POST /contabilidad/configuracion/retenciones`, `PATCH /contabilidad/configuracion/retenciones/{retencion}`, `PATCH /contabilidad/configuracion/retenciones/{retencion}/toggle`.
  - **Almacenamiento privado (`local`):** `archivo_factura` y `archivo_comprobante` se guardan exclusivamente en el disco `'local'` (`contabilidad/facturas` y `contabilidad/comprobantes`) y se sirven mediante `Storage::disk('local')->response(...)` con `'X-Content-Type-Options' => 'nosniff'`.
- **Archivos creados o modificados:**
  - `app/Http/Controllers/ContabilidadController.php` (nuevo)
  - `routes/web.php`
  - `resources/js/Components/Contabilidad/LectorFacturaIA.vue` (nuevo)
  - `resources/js/Pages/Contabilidad/Index.vue` (nuevo)
  - `resources/js/Pages/Contabilidad/Configuracion.vue` (nuevo)
  - `resources/js/Layouts/AuthenticatedLayout.vue`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).

## 2026-12-20 — Contabilidad y Proveedores: Retenciones Predeterminadas por Proveedor y Autocompletado OCR

- **Resumen funcional:**
  - Se vincularon retenciones predeterminadas (`IR` e `IVA`) al perfil de cada proveedor para automatizar su selección y el cálculo de `valor_retencion_ir`, `valor_retencion_iva` y `total_neto_a_pagar` al leer facturas electrónicas PDF con IA.
  - En **Proveedores** (`ProveedorController` + `Proveedores/Index.vue`), se agregó la sección **"Retenciones predeterminadas (Opcional)"** con selectores de Retención IR y Retención IVA por defecto.
  - En `ContabilidadController::analizarFacturaOcr()` (`POST /api/facturas/analizar-ocr`), tras extraer `ruc_emisor`, busca coincidencia en `proveedores` (normalizando guiones/espacios en `ruc_cedula`/`cedula`) y devuelve `proveedor_id`, `proveedor_nombre`, `retencion_ir_id` y `retencion_iva_id`.
  - En `<LectorFacturaIA />`, al detectar un proveedor con retenciones predeterminadas, las preselecciona automáticamente, muestra un aviso sutil y recalcula el neto a pagar en vivo (manteniendo los selectores editables). Si el proveedor no tenía retención por defecto y el usuario elige una manualmente, ofrece el checkbox opcional *"Actualizar como retención predeterminada de este proveedor"*, procesado en `ContabilidadController::store()`.
- **Base de datos:**
  - Migración `database/migrations/2026_12_20_193500_add_retenciones_predeterminadas_to_proveedores_table.php` (con `Schema::hasColumn`): agrega `retencion_ir_id` y `retencion_iva_id` (FKs nullable a `configuracion_retenciones.id`, `nullOnDelete`) en `proveedores`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_20_193500_add_retenciones_predeterminadas_to_proveedores_table.php` (nuevo)
  - `app/Models/Proveedor.php`
  - `app/Http/Controllers/ProveedorController.php`, `resources/js/Pages/Proveedores/Index.vue`
  - `app/Http/Controllers/ContabilidadController.php`, `resources/js/Components/Contabilidad/LectorFacturaIA.vue`, `resources/js/Pages/Contabilidad/Index.vue`
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build` (ambos ya ejecutados).

## 2026-12-20 — Integración Total de Módulos Financieros al Módulo Contable y Estandarización OCR

- **Resumen funcional:**
  - `ContabilidadService::registrarDesdeModulo()` ahora hereda y aplica automáticamente `retencion_ir_id` y `retencion_iva_id` del proveedor (`id_proveedor`) cuando no se especifican manualmente, utilizando el IVA vigente de `configuracion_fiscal`.
  - Se conectaron de forma **idempotente** (`referencia_tabla` + `referencia_id`, dentro de las mismas `DB::transaction` y con archivos privados en disco `'local'`) los 5 módulos financieros hacia `asientos_contables`:
    1. **Compras (`ComprasController`):** `saldar` y `subirDocsCredito` (`solicitudes_compra_alistamiento`).
    2. **Costos (`CostosVehiculoController`):** `store` y `update` solo para costos `Manual` (`costos_vehiculos`), evitando duplicar compras/documentos.
    3. **Alistamiento Etapa 2 / Servicios (`AlistamientoEtapa2Service` y `AlistamientoController`):** `saldarServicio` y `completarServicio` (`alistamiento_preparacion_servicios` / `solicitudes_compra_alistamiento`).
    4. **Pago a Proveedores y Lotes (`PagoProveedorController` y `ValidacionDocumentosController::generarOrdenPagoNotariaAlAprobar`):** ciclo completo `pendiente` (CxP) → `pagado` / `anulado` en `ordenes_pago_proveedores` y pagos/cuotas de lotes en `lote_pagos_proveedores`.
    5. **Validación de Documentos (`ValidacionDocumentosController`):** pagos contado/cuotas en `pagos_vehiculos` (`egreso` / `pagado`) y créditos de adquisición en `creditos` (`cxp` / `pendiente`).
  - Se estandarizó la integración de **`<LectorFacturaIA />`** (con `campo-total` y autocompletado por RUC) y **`<LectorComprobanteForm />`** en `Compras/Index.vue`, `CostosVehiculos/Show.vue`, `Alistamiento/ServiciosExternosTab.vue` y `PagosProveedores/Index.vue`.
- **Archivos modificados o creados:**
  - `app/Services/ContabilidadService.php`
  - `app/Http/Controllers/ComprasController.php`, `app/Http/Controllers/CostosVehiculoController.php`, `app/Services/Alistamiento/AlistamientoEtapa2Service.php`, `app/Http/Controllers/AlistamientoController.php`, `app/Http/Controllers/PagoProveedorController.php`, `app/Http/Controllers/ValidacionDocumentosController.php`
  - `resources/js/Components/Contabilidad/LectorFacturaIA.vue`, `resources/js/Pages/Compras/Index.vue`, `resources/js/Pages/CostosVehiculos/Show.vue`, `resources/js/Components/Alistamiento/ServiciosExternosTab.vue`, `resources/js/Pages/PagosProveedores/Index.vue`
  - `tests/Feature/ModuloContableIntegracionTest.php` (nuevo)
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).

## 2026-12-20 — Validación de Documentos: Habilitación de Listo para Retirar con Factura y Bloqueo sin Matrícula en `empresa`

- **Resumen funcional:**
  - **Listo para Retirar con Factura (`empresa` y `nuevos`):** tanto `ValidacionDocumentosController::marcarListoParaRetirar()` (`ruta_factura`) como `pagoRegistrado` en `ValidacionDocumentos/Show.vue` (`tiene_factura` / `factura_url`) ahora aceptan la carga de **factura** además de comprobante de pago, pagos o crédito para habilitar el botón **"✓ Confirmar Listo para Retirar"**.
  - **Matrícula obligatoria antes de decidir en `empresa`:**
    - Backend (`ValidacionDocumentosController::decidir()`): bloquea con `ValidationException` tanto la aprobación como el rechazo si `categoria_ingreso === 'empresa'` y `ruta_documento` está vacío.
    - Frontend (`DecisionHumanaCard.vue`): deshabilita los botones **Aprobar documento** y **Rechazar documento** cuando `esEmpresa && !validacion.documento_url` y muestra la alerta ámbar *"⚠ Sube la matrícula en el Paso 1 para habilitar la aprobación o rechazo del expediente."*
- **Archivos modificados:**
  - `app/Http/Controllers/ValidacionDocumentosController.php` (`decidir`, `marcarListoParaRetirar`)
  - `resources/js/Pages/ValidacionDocumentos/Show.vue`
  - `resources/js/Components/ValidacionDocumentos/DecisionHumanaCard.vue`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).

## 2026-12-20 — Validación de Documentos (`empresa` / `nuevos`): Factura con `<LectorFacturaIA />` sincronizada a Contabilidad (`asientos_contables`)

- **Resumen funcional:**
  - En `ValidacionDocumentosController::subirFacturaEmpresa()` (dentro de `DB::transaction`), al subir o reemplazar la factura en expedientes `empresa` o `nuevos`, se registra/actualiza de forma **idempotente** (`referencia_tabla: 'validacion_documentos'`, `referencia_id: $validacion->id`) el asiento contable en `asientos_contables` como `origen_modulo: 'Validacion Documentos'`, `tipo_movimiento: 'cxp'`, `estado: 'pendiente'`, con `ruta_factura` en disco privado `'local'`, todos los campos fiscales/OCR (usando `costo_adquisicion` si no viene desglose) y las retenciones del proveedor.
  - En `FacturaEmpresaCard.vue` (y `Show.vue` + `ValidacionDocumentosController::show()`), se reemplazó el input simple de factura por **`<LectorFacturaIA />`** con `ivaVigente`, `retencionesIr` y `retencionesIva` para extraer automáticamente N° factura, clave SRI, RUC, subtotales, IVA, total y retenciones predeterminadas del proveedor.
- **Archivos modificados:**
  - `app/Http/Controllers/ValidacionDocumentosController.php` (`show`, `subirFacturaEmpresa`)
  - `resources/js/Pages/ValidacionDocumentos/Show.vue`
  - `resources/js/Components/ValidacionDocumentos/FacturaEmpresaCard.vue`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).

## 2026-12-20 — Auditoría Vehicular: Optimización Fail-Fast y Presupuesto Global de 22 s

- **Resumen funcional:**
  - Se optimizó el escáner integral (`auditoria_completa.cjs` y `scripts/auditoria/*.cjs`) con estrategia **fail-fast**, bloqueo de recursos pesados en Puppeteer y presupuesto global de **22 segundos**, conservando intacta la estructura del JSON consolidado consumido por `VehiculoIngresoController.php` e `Ingreso.vue`.
  - **Presupuesto global y `Promise.allSettled` (`auditoria_completa.cjs`):**
    - Se mantienen en serie únicamente las colas por límite de sesiones/WAF: **CTE → AxisCloud**, **Fiscalía Placa → Cédula** y **SATJE → SUPA**.
    - Cada fuente/cola corre envuelta en `conTimeout(promesa, ms, fallback)`.
    - Presupuesto global `PRESUPUESTO_GLOBAL_MS = 22000`: al cumplirse, devuelve inmediatamente todas las fuentes completadas y marca únicamente las pendientes con `{ ok: false, timeout: true, error: 'Tiempo de espera agotado' }`, cerrando Chromium con tope de `1500 ms` y saliendo sin quedar colgado.
  - **Carga ligera y cortes inmediatos (`scripts/auditoria/*.cjs`):**
    - `proxy_helper.cjs`: nuevo helper `bloquearRecursosPesados(page, { bloquearCss })` usando `setRequestInterception(true)` para abortar `image`, `font`, `media` (y `stylesheet` cuando no afecta visibilidad), manteniendo `script`, `xhr` y `fetch`.
    - Se reemplazó `networkidle2` por `domcontentloaded` (CTE) y se eliminaron reintentos/esperas fijas largas (`propietario.cjs`, `supa.cjs`, `multas.cjs`), aplicando corte inmediato ante HTTP `403`, `429` o `"Ha excedido la cantidad de sesiones permitidas"`.
    - Timeouts escalonados: APIs directas `5500–6000 ms`, renovación de token Autority `12000 ms`, CTE/AxisCloud `goto 10000 ms` / JSP `12000 ms`, Fiscalía `goto 10000 ms` / AJAX `8000 ms`.
- **Archivos modificados:**
  - `auditoria_completa.cjs`
  - `scripts/auditoria/proxy_helper.cjs`, `axis.cjs`, `cte.cjs`, `multas.cjs`, `sri.cjs`, `sri_deudas.cjs`, `propietario.cjs`, `fiscalia.cjs`, `supa.cjs`, `satje.cjs`
- **Comandos requeridos en local:** Ninguno.

## 2026-12-20 — Auditoría Vehicular: Carga Progresiva de Autority en Segundo Plano (`--sin-autority`)

- **Resumen funcional:**
  - `auditoria_completa.cjs` acepta el flag opcional `--sin-autority`: cuando se pasa, omite `consultarMultas(...)` y retorna `multas: { status: 'pending', data: [] }` para entregar de inmediato AxisCloud, Propietario, SRI, Fiscalía, AMT, ATM, CTE, SUPA, SATJE y SRI Deudas (sin el flag conserva el comportamiento completo para terminal).
  - `consultar_multas.cjs` se optimizó con bloqueo de recursos pesados (`bloquearRecursosPesados`), timeouts cortos (`6–10 s`) y JSON limpio `{ status, data, error }`.
  - Nuevo endpoint `POST /vehiculos/auditoria-autority` (`vehiculos.auditoria-autority`, `VehiculoIngresoController::auditoriaAutority`) que ejecuta únicamente `consultar_multas.cjs` y procesa la respuesta con `AuditoriaVehicularService::procesarMultas()` (compatible con `AUTORITY` y `SERVIPAGOS`).
  - En `Ingreso.vue`, al recibirse la auditoría con `multas.cargando = true`, se renderizan de inmediato todas las demás tarjetas y se dispara en segundo plano `POST /vehiculos/auditoria-autority` mostrando un spinner en la tarjeta de Autority (*"Consultando multas en Autority..."*); al responder, actualiza `resultadoAuditoria.multas` y recalcula `resultadoAuditoria.total_deudas` sin recargar la página.
- **Archivos modificados:**
  - `auditoria_completa.cjs`, `consultar_multas.cjs`
  - `app/Http/Controllers/VehiculoIngresoController.php`, `app/Services/VehiculoIngreso/AuditoriaVehicularService.php`, `routes/web.php`
  - `resources/js/Pages/Vehiculos/Ingreso.vue`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).

## 2026-12-20 — Ventas → Contabilidad (Ingresos) + Alerta y Carga de Factura de Venta en Inventario

- **Resumen funcional:**
  - **Mis Ventas → Contabilidad (`MisVentasController.php`):** dentro de las mismas `DB::transaction`, se conectaron a `ContabilidadService::registrarDesdeModulo(...)` de forma idempotente:
    - Pagos de contado / cuotas (`PagoVenta` → `referencia_tabla: 'pagos_ventas'`, `origen_modulo: 'Ventas'`, `tipo_movimiento: 'ingreso'`, `estado: 'pagado'`).
    - Abonos a crédito (`PagoCredito` → `referencia_tabla: 'pagos_credito'`, `origen_modulo: 'Ventas'`, `tipo_movimiento: 'ingreso'`, `estado: 'pagado'`).
    - Créditos de venta (`Credito` → `referencia_tabla: 'creditos'`, `origen_modulo: 'Ventas'`, `tipo_movimiento: 'ingreso'`, `estado: 'pendiente'`, saldo financiado).
  - **Alerta y carga de Factura de Venta en Inventario (solo `Administrativo` / `Administrador`):**
    - `InventarioConsultaService.php`: calcula en runtime `pendiente_factura_venta` con una sola consulta en lote sobre `asientos_contables` (`origen_modulo = 'Ventas'` con `ruta_factura` poblada) para vehículos en estado `Vendido` sin nuevas tablas ni N+1.
    - Nuevo endpoint `POST /vehiculos/{vehiculo}/subir-factura-venta` (`vehiculos.subir-factura-venta`, `InventarioVehiculoController::subirFacturaVenta`, middleware `role:Administrador|Administracion|Administración|Administrativo`): almacena la factura únicamente en disco privado `'local'` (`facturas_venta/{placa}`), actualiza/crea el asiento de `Ventas` vía `ContabilidadService::registrarDesdeModulo(...)` con los datos fiscales/OCR de `<LectorFacturaIA />` y registra el evento en el Kardex (`movimientos_vehiculos`).
    - `Inventario.vue`: muestra el badge **`⚠ Falta Factura de Venta`** + botón **`Subir Factura`** para roles administrativos y abre un modal compacto con `<LectorFacturaIA />`.
- **Archivos modificados:**
  - `app/Http/Controllers/MisVentasController.php`
  - `app/Services/Inventario/InventarioConsultaService.php`, `app/Http/Controllers/InventarioVehiculoController.php`, `routes/web.php`
  - `resources/js/Pages/Vehiculos/Inventario.vue`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).


## 2026-12-21 — Módulos Internos Independientes: Alistamiento Interno y Alistamiento Externo

- **Resumen funcional:**
  - Se implementaron dos módulos operativos **100% internos** (**Alistamiento Interno** y **Alistamiento Externo**) que conviven sin alterar los servicios externos de Alistamiento (`alistamiento_preparacion_servicios`).
  - **Etapa 1 de Alistamiento:** incorpora el checkbox **`Requiere lijado (Alistamiento Externo)`** y el **Checklist de Orden de Trabajo (Alistamiento Interno)** con selección de nivel por área (**Techo** N1 30m / N2 60m, **Asientos** N1 30m / N2 60m / N3 90m, **Piso** N1 30m / N2 60m / N3 90m, **Entradas** N1 30m / N2 60m y **Chasis** N1 30m / N2 90m), calculando automáticamente el tiempo total estimado en minutos/horas.
  - **Exclusión mutua estricta:** un vehículo no puede estar `en_proceso` simultáneamente en ambos módulos (validado con `DB::transaction` + `lockForUpdate()`, mostrando badge **`En Alistamiento Externo`** o **`En Alistamiento Interno`** hasta que el otro módulo lo libere o complete).
  - **Colas de prioridad estrictas en cascada:**
    - **Alistamiento Interno:** `P1: Etapa 4` (patio definitivo asignado en Etapa 4) → `P2: Bodega 1/2` (ubicados en patios `Bodega 1` o `Bodega 2` cuando no hay P1 disponibles) → `P3: En Pintura` (en proceso activo de pintura desde Alistamiento cuando no hay P1 ni P2 disponibles). Muestra **únicamente** las actividades/niveles asignados en Etapa 1 en solo lectura, con checkbox de ejecución (`areas_ejecutar`) validado estrictamente en backend para recalcular el tiempo en la carga diaria de `480 min` (sin permitir cambiar niveles ni agregar actividades ajenas a Etapa 1).
    - **Alistamiento Externo:** `P1: 4 etapas listas` (4 etapas de Alistamiento completadas) → `P2: Retirado por conductor` (retirados por Conductor / ya en instalaciones cuando no hay P1 disponibles), con checklist de actividades (*Lijado* opcional según Etapa 1, *Pulido*, *Lavado*, *Encerado*) y bloque de hallazgo **`¿Necesita pintura?` (`Sí`/`No`) + `Piezas a pintar`** que notifica a Alistamiento vía `NotificacionService`.
  - **Planificación de carga diaria (`480 min = 8h`):** barra visual superior `X / 480 min (Xh / 8h)` con selector de fecha planificada y edición de `minutos_estandar` por nivel/actividad.
- **Base de datos y seeders:**
  - Migración `database/migrations/2026_12_21_183500_create_alistamiento_interno_externo_tables.php`:
    - Siembra idempotente (`firstOrCreate`) de patios **`Bodega 1`** y **`Bodega 2`** en `patios`.
    - Nueva tabla `alistamiento_interno_actividades` (`id`, `modulo`, `area`, `nivel`, `nombre`, `descripcion`, `minutos_estandar`, `es_opcional`, `activo`, `timestamps`) precargada con los 12 niveles exactos de Orden de Trabajo Interna y las 4 actividades Externas (*Lijado*, *Pulido*, *Lavado*, *Encerado*).
    - Nueva tabla `alistamiento_interno_ordenes` (`id`, `id_vehiculo` FK `varchar(20)` → `vehiculos.id_vehiculo`, `modulo`, `estado`, `fecha_planificada`, `minutos_estimados`, `detalle_orden_trabajo` JSON, `requiere_lijado`, `requiere_pintura`, `piezas_pintura` JSON, `observaciones`, `user_id`, `completado_at`, `timestamps`).
    - Nuevas columnas en `alistamientos_vehiculos`: `requiere_lijado_externo` (`boolean`, default `false`) y `orden_trabajo_interno` (`json`, nullable).
  - `database/seeders/RolesAndPermissionsSeeder.php`: roles Spatie **`Alistamiento Interno`** y **`Alistamiento Externo`** (con permisos dedicados y acceso completo para `Administrador`), más `firstOrCreate` de patios `Bodega 1` y `Bodega 2`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_21_183500_create_alistamiento_interno_externo_tables.php`
  - `database/seeders/RolesAndPermissionsSeeder.php`
  - `app/Models/AlistamientoInternoActividad.php`
  - `app/Models/AlistamientoInternoOrden.php`
  - `app/Models/AlistamientoVehiculo.php`
  - `app/Services/Alistamiento/AlistamientoEtapa1Service.php`
  - `app/Http/Controllers/AlistamientoController.php`
  - `app/Http/Controllers/AlistamientoInternoController.php`
  - `app/Http/Controllers/AlistamientoExternoController.php`
  - `routes/web.php`
  - `resources/js/Layouts/AuthenticatedLayout.vue`
  - `resources/js/Pages/Alistamiento/Index.vue`
  - `resources/js/Components/Alistamiento/Etapa1InspeccionCompras.vue`
  - `resources/js/Pages/AlistamientoInterno/Index.vue`
  - `resources/js/Pages/AlistamientoExterno/Index.vue`
  - `tests/Feature/AlistamientoInternoExternoTest.php`
- **Rutas, permisos y seguridad:**
  - Grupo `/alistamiento-interno/*` (`alistamiento-interno.index`, `.planificar`, `.iniciar`, `.liberar`, `.completar`, `.actividades.update`) bajo `auth` + `role:Alistamiento Interno|Administrador`.
  - Grupo `/alistamiento-externo/*` (`alistamiento-externo.index`, `.planificar`, `.iniciar`, `.liberar`, `.completar`, `.pintura`, `.actividades.update`) bajo `auth` + `role:Alistamiento Externo|Administrador`.
  - Redirección automática en `/dashboard` hacia `alistamiento-interno.index` y `alistamiento-externo.index` para sus respectivos roles, y pestañas independientes en `AuthenticatedLayout.vue`.
- **Comandos requeridos en local:** `php artisan migrate`, `php artisan db:seed --class=RolesAndPermissionsSeeder` y `npm run build` (ya ejecutados).


## 2026-12-22 — Alistamiento Externo: Tiempos Exactos, "Pasar máquina" y Selector en Etapa 4

- **Resumen funcional:**
  - Se actualizaron los tiempos estándar oficiales del catálogo de **Alistamiento Externo** (`alistamiento_interno_actividades`, `modulo = 'externo'`) y se incorporó la nueva actividad **`Pasar máquina` (`30 min`)**:
    - `Lijado` (opcional, definido en Etapa 1): **`45 min`**
    - `Lavado`: **`30 min`**
    - `Encerado`: **`30 min`**
    - `Pasar máquina` (pulido sencillo): **`30 min`**
    - `Pulido` (variable por clase/tipo de vehículo): **`180 min` (3h)** para vehículo estándar y **`240 min` (4h)** para **Camioneta**.
  - En la **Etapa 4 de Alistamiento** (`Etapa4CierrePatio.vue`, `Alistamiento/Index.vue`, `AlistamientoController@guardar` y `finalizar`) se agregó el selector compacto **`Pulir`** (`3h` vehículo / `4h` camioneta) vs **`Solo pasar máquina`** (`30 min`), persistido en `tipo_pulido_externo`.
  - **Alistamiento Externo** (`AlistamientoExternoController.php` y `AlistamientoExterno/Index.vue`) lee automáticamente `tipo_pulido_externo` (Etapa 4) y la clase del vehículo (`Camioneta` vs. otros) para preseleccionar `Pulido` o `Pasar máquina`, mostrar el badge exacto (`Pulido (180 min)`, `Pulido — Camioneta (240 min)` o `Pasar máquina (30 min)`) y sumar su duración exacta dentro de la capacidad diaria de **`480 min (8h)`**.
- **Base de datos:**
  - Migración `database/migrations/2026_12_22_194000_update_alistamiento_externo_tiempos_y_tipo_pulido.php`:
    - Nueva columna `tipo_pulido_externo` (`string(30)`, default `'pulir'`) en `alistamientos_vehiculos` y `alistamiento_interno_ordenes`.
    - Actualización/inserción idempotente (`updateOrCreate`) de los tiempos externos en `alistamiento_interno_actividades` (incluyendo `Pasar máquina`).
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_22_194000_update_alistamiento_externo_tiempos_y_tipo_pulido.php`
  - `app/Models/AlistamientoInternoActividad.php`, `app/Models/AlistamientoVehiculo.php`, `app/Models/AlistamientoInternoOrden.php`
  - `app/Http/Controllers/AlistamientoController.php`, `app/Http/Controllers/AlistamientoExternoController.php`
  - `resources/js/Components/Alistamiento/Etapa4CierrePatio.vue`, `resources/js/Pages/Alistamiento/Index.vue`, `resources/js/Pages/AlistamientoExterno/Index.vue`
  - `tests/Feature/AlistamientoInternoExternoTest.php`
- **Comandos requeridos en local:** `php artisan migrate` y `npm run build` (ya ejecutados).


## 2026-12-22 — Backend: Gestión de Ubicación Física y Movimientos de Vehículos

- **Resumen funcional:**
  - Se implementó el backend completo de trazabilidad física `origen → destino` de vehículos entre **Patios**, **Bodegas** y **ubicaciones dinámicas de proveedores de servicio** (ej. `"Taller ColorPro - Pintura"`), con flujo de estados (`pendiente_aprobacion` → `autorizado_en_traslado` → `completado` / `rechazado`), aprobaciones estrictas por rol y registro automático en el Kardex (`movimientos_vehiculos`).
  - **Catálogos (`Patios y Bodegas`):** `AdminCatalogosController` soporta crear, editar y activar/desactivar registros en `patios` seleccionando `tipo` (`patio`, `bodega`, `alistamiento`).
  - **Usuarios (`es_jefe_patio` y `user_patios`):** `UsuarioController` permite al Administrador activar el flag `es_jefe_patio` para usuarios con rol `Vendedor` y asignarles uno o más patios a cargo en la tabla pivote `user_patios`.
  - **Flujo de aprobaciones (`UbicacionVehiculoController`):**
    - Vehículos aún no `Disponible` requieren aprobación de **`Jefe de Alistamiento`** (`jefe_alistamiento`).
    - Vehículos ya en estado `Disponible` requieren aprobación de un **`Vendedor` con `es_jefe_patio = true`** asignado al **patio origen** en `user_patios` (`jefe_patio`) o del `Administrador`.
    - Solo el `responsable_traslado_id` (`Vendedor` o `Conductor`), el autorizador o el `Administrador` puede confirmar la entrega en destino (`completar`), actualizando `vehiculos.ubicacion_actual_tipo`, `ubicacion_actual_nombre` (e `id_patio` si el destino es patio/bodega) y asentando el movimiento en `movimientos_vehiculos`.
  - **Integración con Alistamiento:** `AlistamientoEtapa2Service::guardarConfiguracionServicio` dispara automáticamente una solicitud de movimiento hacia `"{$proveedorNombre} - {$tipoServicio}"` (`ubicacion_destino_tipo = 'proveedor_servicio'`) al asignar un proveedor externo.
- **Base de datos:**
  - Migración `database/migrations/2026_12_22_201000_create_ubicacion_vehiculos_module_tables.php`:
    - `patios`: nuevas columnas `tipo` (`string(30)`, default `'patio'`) y `activo` (`boolean`, default `true`).
    - `users`: nueva columna `es_jefe_patio` (`boolean`, default `false`).
    - Nueva tabla pivote `user_patios` (`id`, `user_id` FK → `users.id`, `patio_id` FK → `patios.id_patio`, `timestamps`, unique `[user_id, patio_id]`).
    - Nueva tabla `ubicacion_movimientos` (`id`, `vehiculo_id` FK `varchar(20)` → `vehiculos.id_vehiculo`, origen/destino tipo/id/nombre, `solicitado_por`, `autorizado_por`, `rol_autorizador_requerido`, `responsable_traslado_id`, `estado`, `motivo`, `observaciones`, `fecha_solicitud`, `fecha_autorizacion`, `fecha_entrega`, `timestamps`).
    - `vehiculos`: nuevas columnas `ubicacion_actual_tipo` y `ubicacion_actual_nombre`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_22_201000_create_ubicacion_vehiculos_module_tables.php`
  - `app/Models/UbicacionMovimiento.php`, `app/Models/Patio.php`, `app/Models/User.php`, `app/Models/Vehiculo.php`
  - `app/Http/Controllers/UbicacionVehiculoController.php`, `app/Http/Controllers/AdminCatalogosController.php`, `app/Http/Controllers/UsuarioController.php`, `app/Http/Controllers/AlistamientoController.php`
  - `app/Services/Alistamiento/AlistamientoEtapa2Service.php`, `routes/web.php`
  - `resources/js/Pages/Admin/Catalogos/Index.vue` (selector `Tipo` y badge en **Patios y Bodegas**), `resources/js/Pages/Usuarios/Index.vue` (checkbox **Es Jefe de Patio** y selector múltiple de patios asignados), `resources/js/Pages/Ubicaciones/Index.vue` (tabla de trayectos, pestañas de estado y modal **Solicitar Movimiento**) y `resources/js/Layouts/AuthenticatedLayout.vue` (enlace en navbar)
  - `tests/Feature/UbicacionVehiculosBackendTest.php`
- **Rutas y seguridad:**
  - Grupo `/ubicaciones/*` (`ubicaciones.index`, `ubicaciones.movimientos.store`, `.autorizar`, `.rechazar`, `.completar`) bajo middleware `auth` con validación granular en controlador (`Administrador`, `Jefe de Alistamiento`, `es_jefe_patio = true` por patio origen, y `Conductor`/`Vendedor` únicamente para sus traslados asignados).
- **Comandos requeridos en local:** `php artisan migrate` y `npm run build` (ya ejecutados).


## 2026-12-22 — Respaldo Manual en Lector de Facturas IA (`<LectorFacturaIA />`)

- **Resumen funcional:**
  - Se incorporó un modo de respaldo manual en `<LectorFacturaIA />` y en el flujo de OCR de facturas (`POST /api/facturas/analizar-ocr`) para que ningún fallo de la IA (timeout de `25 s`, `503`, `429`, error de red o lectura vacía) bloquee la subida de la factura en **Validación de Documentos** ni en ningún otro módulo.
  - **Frontend (`LectorFacturaIA.vue`):** conserva siempre `form.archivo_factura` y `nombreArchivo` en caso de error, muestra el aviso ámbar *"⚠ La IA no respondió o falló la lectura. Puedes continuar subiendo la factura manualmente."*, agrega opción directa **`Subir sin escanear`** y botón **`Subir sin escanear / Continuar`** (con `AbortController`) para omitir una lectura lenta, además de **`↻ Reintentar lectura IA`**.
  - **Backend (`FacturaOcrService.php`, `ContabilidadController.php`, `ValidacionDocumentosController.php`):** `respuestaFallbackManual` retorna `success: false` y `ocr_fallido: true`, `analizarFacturaOcr` captura cualquier excepción con respuesta controlada, y `subirFacturaEmpresa` mantiene todos los campos OCR como `nullable` guardando la factura en disco privado `'local'` y registrando en `asientos_contables` con observación de revisión manual y respaldo del `costo_adquisicion`.
- **Archivos modificados:**
  - `resources/js/Components/Contabilidad/LectorFacturaIA.vue`
  - `app/Services/FacturaOcrService.php`, `app/Http/Controllers/ContabilidadController.php`, `app/Http/Controllers/ValidacionDocumentosController.php`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).


## 2026-12-22 — Módulo Conductor: Confirmación Obligatoria de Ubicación Física al Entregar

- **Resumen funcional:**
  - Manteniendo intacto el flujo y checklist actual del módulo **Conductor**, se añadió en `ModalRecepcionConductor.vue` un `<select>` obligatorio **`"Ubicación donde dejó el vehículo"`** justo antes del botón **`Confirmar entrega a Alistamiento`**.
  - Carga todas las ubicaciones activas de `patios` (Patios, Bodegas y Alistamiento) e incluye la ubicación dinámica de proveedor de servicio (ej. `"ProveedorX - Pintura"`) cuando el traslado tiene un movimiento activo hacia proveedor, preseleccionando automáticamente el destino asignado y permitiendo al conductor ajustarlo antes de confirmar.
  - En backend (`ConductorController::recibirYEntregar`, `ConductorService` y `UbicacionVehiculoController::completar`), valida la ubicación confirmada, completa el movimiento activo en `ubicacion_movimientos` con el destino real confirmado, actualiza `vehiculos.ubicacion_actual_tipo`, `ubicacion_actual_nombre` (e `id_patio` cuando corresponde a patio/bodega) y asienta el evento en el Kardex (`movimientos_vehiculos`).
- **Archivos modificados:**
  - `resources/js/Pages/Conductor/Index.vue`, `resources/js/Components/Conductor/ModalRecepcionConductor.vue`
  - `app/Http/Controllers/ConductorController.php`, `app/Services/Conductor/ConductorService.php`, `app/Http/Controllers/UbicacionVehiculoController.php`
  - `tests/Feature/UbicacionVehiculosBackendTest.php`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).


## 2026-12-22 — Backend: Etapa 3 de Alistamiento y Subpestaña Servicios (Proveedor, Exclusividad y Movimiento Físico)

- **Resumen funcional:**
  - **Múltiples solicitudes con proveedor en Etapa 3:** `AlistamientoController::solicitarServicioEtapa3` (y `configurarEtapa3Servicio` / `AlistamientoEtapa3Service`) permite solicitar múltiples servicios para un mismo vehículo asignando su `proveedor_id` desde `proveedores`, dejándolos en `estado_servicio = 'solicitado'`.
  - **Exclusividad simultánea en subpestaña Servicios (`iniciarProcesoServicio`):** antes de pasar un servicio a `'en_proceso'`, verifica con `lockForUpdate()` que el vehículo no tenga otro servicio activo en `'en_proceso'` (bloqueando con el mensaje exacto *"Este vehículo ya tiene un servicio en proceso ([Servicio] en [Proveedor]). Finalízalo antes de iniciar otro."*).
  - **Integración con `ubicacion_movimientos`:** al iniciar el proceso exige `responsable_traslado_id` (`Vendedor` o `Conductor`), genera automáticamente la solicitud de movimiento físico `origen → "{$proveedor->nombre} - {$nombreServicio}"` (`ubicacion_destino_tipo = 'proveedor_servicio'`, autorizador `jefe_alistamiento` mientras no esté `Disponible`), vincula `ubicacion_movimiento_id` y asienta el evento en el Kardex (`movimientos_vehiculos`).
  - **Cierre y retorno opcional (`finalizarProcesoServicio`):** marca el servicio como `'completado'` (`fecha_finalizacion`) y permite disparar el movimiento físico de regreso al patio/bodega/Alistamiento con su `Conductor` o `Vendedor` (`ubicacion_movimiento_retorno_id`).
- **Base de datos:**
  - Migración `database/migrations/2026_12_22_204000_add_tracking_proceso_to_alistamiento_servicios.php`: agrega `estado_servicio`, `ubicacion_movimiento_id`, `ubicacion_movimiento_retorno_id`, `fecha_inicio_proceso` y `fecha_finalizacion` en `solicitudes_compra_alistamiento` (más `proveedor_id`, `ubicacion_movimiento_id`, `fecha_inicio_proceso` y `fecha_finalizacion` en `alistamiento_preparacion_servicios`).
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_22_204000_add_tracking_proceso_to_alistamiento_servicios.php`
  - `app/Models/SolicitudCompraAlistamiento.php`, `app/Models/AlistamientoPreparacionServicio.php`
  - `app/Http/Controllers/AlistamientoController.php`, `app/Http/Controllers/UbicacionVehiculoController.php`, `app/Services/Alistamiento/AlistamientoEtapa3Service.php`, `routes/web.php`
  - `tests/Feature/UbicacionVehiculosBackendTest.php`
- **Rutas nuevas:**
  - `POST /alistamiento/{vehiculo}/etapa3/solicitar-servicio` (`alistamiento.etapa3.solicitar-servicio`)
  - `POST /alistamiento/servicios/{solicitud}/iniciar-proceso` (`alistamiento.servicios.iniciar-proceso`)
  - `POST /alistamiento/servicios/{solicitud}/finalizar-proceso` (`alistamiento.servicios.finalizar-proceso`)
- **Comandos requeridos en local:** `php artisan migrate` (ya ejecutado).


## 2026-12-22 — Frontend: Etapa 3 de Alistamiento y Subpestaña Servicios (Proveedor, Exclusión Visual y Traslados)

- **Resumen funcional:**
  - **Etapa 3 (`Etapa3AcabadoCombustible.vue`):** se incorporó el formulario compacto **Solicitar Servicio Externo con Proveedor** junto al selector de servicio, con `<select>` de **Proveedor** (`proveedoresGenerales`) y detalle opcional, enviando múltiples solicitudes en estado `Solicitado` hacia la subpestaña **Servicios** (`POST alistamiento.etapa3.solicitar-servicio`).
  - **Subpestaña Servicios (`ServiciosExternosTab.vue`):**
    - Muestra por cada servicio el **Proveedor asignado**, badges de estado (`Solicitado`, `En proceso`, `Completado`) y la barra de **Estado del traslado** (`ubicacion_movimiento_id`) con acceso directo a `/ubicaciones` (`ubicaciones.index`).
    - Para servicios en `Solicitado`: agrega el botón **`▶ Iniciar / Marcar en proceso`** con modal compacto para confirmar **Proveedor** (editable), ubicación destino dinámica en solo lectura (`"Proveedor - Servicio"`) y selector obligatorio de **`Responsable del traslado`** (`Conductor` o `Vendedor`).
    - **Bloqueo visual de exclusión mutua:** cuando una placa ya tiene otro servicio en `En proceso`, se deshabilita **`▶ Iniciar / Marcar en proceso`** en los demás servicios `Solicitado` del mismo vehículo y se muestra el aviso/tooltip *"Vehículo actualmente en servicio: [Nombre] — [Proveedor]"*.
    - Para servicios en `En proceso`: agrega el botón **`✅ Finalizar servicio`** con modal para cerrar como `Completado` y generar opcionalmente el traslado físico de retorno a Patio/Bodega/Alistamiento con su `Conductor` o `Vendedor`.
- **Archivos modificados:**
  - `app/Http/Controllers/AlistamientoController.php` (`obtenerDatosServiciosExternos`: `responsablesTraslado` y `ubicacion_movimiento_destino`)
  - `resources/js/Pages/Alistamiento/Index.vue`
  - `resources/js/Components/Alistamiento/Etapa3AcabadoCombustible.vue`
  - `resources/js/Components/Alistamiento/ServiciosExternosTab.vue`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).


## 2026-12-23 — Alertas de Saldos Particulares (Crédito / Cuotas) en Pago a Proveedores y Badge de Documentos en Navbar

- **Resumen funcional:**
  - **Badge en navbar para Documentos (`HandleInertiaRequests.php` + `AuthenticatedLayout.vue`):** se expone `documentos_pendientes_count` mediante una consulta `count()` sobre `validacion_documentos` (`estado_revision` en `['pendiente', 'pendiente_comprobante']`, excluyendo `empresa` para el rol exclusivo `Vendedor`) y se muestra el contador circular en escritorio y móvil solo cuando es `> 0`.
  - **Saldos Particulares en Pago a Proveedores (`PagoProveedorController.php` + `PagosProveedores/Index.vue`):** sin alterar las órdenes de pago a notarías ni los lotes, `index()` calcula y retorna `deudas_particulares_pendientes`, `total_deudas_particulares` y `monto_total_deudas_particulares` para expedientes de ingreso `particular` con `forma_pago` en `['cuotas', 'credito']` y saldo pendiente `> 0`. En la vista se añadió el banner de alerta superior y la pestaña **Saldos Particulares (Crédito / Cuotas)** con filtros, próximo vencimiento y acceso directo **`Ir a saldar →`** hacia `ValidacionDocumentos/Show`.
- **Archivos modificados:**
  - `app/Http/Middleware/HandleInertiaRequests.php`
  - `resources/js/Layouts/AuthenticatedLayout.vue`
  - `app/Http/Controllers/PagoProveedorController.php`
  - `resources/js/Pages/PagosProveedores/Index.vue`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).


## 2026-12-23 — Paso 4 Particular en Documentos: Reemplazo de «Contrato firmado» por Control de Firmas y Posesión Física del Contrato

- **Resumen funcional:**
  - Se eliminó el checkbox `"Contrato firmado"` (`contrato_firmado`) de `CustodiaDocumentoVehiculo::ITEMS_DOCS_FISICOS_ADMIN`, del endpoint `ValidacionDocumentosController::enviarDocsFisicosAdmin` y del formulario del **Paso 4** en `ValidacionDocumentos/Show.vue`, manteniendo los 3 documentos físicos (*Acta de entrega*, *UAFE* y *Constancia firmada*) sincronizados con **Inventario** (`CustodiaDocumentosService` e `InventarioConsultaService`).
  - Se integró directamente dentro del **Paso 4** (exclusivo de categoría `particular`) el bloque existente de **Control de Firmas y Posesión Física del Contrato** (`ControlFirmasContratoCard`), ocultándolo del Grupo B y del menú lateral únicamente para `particular` para evitar duplicaciones (mientras permanece en Grupo B para `empresa` y `nuevos`).
  - En **Inventario**, `InventarioConsultaService` continúa leyendo los 3 ítems de custodia desde `ITEMS_DOCS_FISICOS_ADMIN` (sin falsos pendientes por el antiguo ítem) y los estados de firmas/posesión (`generacion_actas`, `firma_proveedor`, `firma_nosotros`, `contrato_en_oficina`) desde `validacion_documentos`.
- **Archivos modificados:**
  - `app/Models/CustodiaDocumentoVehiculo.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `resources/js/Pages/ValidacionDocumentos/Show.vue`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).


## 2026-12-27 — Desglose Fiscal en Órdenes de Pago a Proveedores y Acumulado Mensual SRI

- **Resumen funcional:**
  - Al subir una factura en **Validación de Documentos** (`ValidacionDocumentosController::subirFacturaEmpresa`), además de persistir el registro en `asientos_contables`, se genera o actualiza de forma idempotente dentro de `DB::transaction`:
    1. La orden de pago en `ordenes_pago_proveedores` (`categoria_pago = 'proveedor'`) vinculada a `asiento_contable_id` con el desglose real (`subtotal`, `iva`, `retencion`, `monto` neto a pagar).
    2. Cuando `iva > 0` o `retencion > 0`, una línea independiente (`categoria_pago = 'impuestos_sri'`, beneficiario **`SRI / Impuestos Mensuales`**) para agrupar y liquidar IVA y retenciones a fin de mes como un proveedor aparte.
  - Si la factura se cargó en modo respaldo manual (cuando falla la IA), utiliza `costo_adquisicion` / totales del asiento sin bloquear la operación.
  - En **Pago a Proveedores** (`PagoProveedorController::index` y `PagosProveedores/Index.vue`), se muestran 4 tarjetas de resumen (**Subtotal**, **IVA acumulado**, **Retenciones** y **Total a pagar**), columnas desglosadas en la tabla y la pestaña dedicada **`🏛️ Impuestos / SRI (Fin de mes)`**.
- **Base de datos:**
  - Migración `database/migrations/2026_12_27_210000_add_desglose_fiscal_to_ordenes_pago_proveedores_table.php`: agrega `asiento_contable_id` (FK nullable → `asientos_contables.id`), `subtotal`, `iva`, `retencion` y `categoria_pago` (`proveedor`, `notaria`, `impuestos_sri`) en `ordenes_pago_proveedores`.
  - Migración `database/migrations/2026_12_27_212000_make_proveedor_id_nullable_on_ordenes_pago_proveedores_table.php`: cambia `ordenes_pago_proveedores.proveedor_id` a `nullable()` (con FK `nullOnDelete`) para permitir órdenes de `impuestos_sri` sin proveedor comercial.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_27_210000_add_desglose_fiscal_to_ordenes_pago_proveedores_table.php` (nuevo)
  - `database/migrations/2026_12_27_212000_make_proveedor_id_nullable_on_ordenes_pago_proveedores_table.php` (nuevo)
  - `app/Models/OrdenPagoProveedor.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php` (sin duplicar orden de vehículo en `ordenes_pago_proveedores`; conserva `asientos_contables`, `impuestos_sri` y orden de notaría al aprobar)
  - `app/Http/Controllers/PagoProveedorController.php` (`showLote()` conectado a `asientos_contables` para desglose fiscal por vehículo y total del lote)
  - `resources/js/Pages/PagosProveedores/Index.vue`, `resources/js/Pages/PagosProveedores/LoteShow.vue`
- **Comandos requeridos en local:** `php artisan migrate` y `npm run build` (ya ejecutados).


## 2026-12-28 — Eliminación de Forma / Método de Pago en Ingreso de Vehículos para Categoría Empresa

- **Resumen funcional:**
  - En el módulo de **Ingreso de Vehículos**, exclusivamente bajo la categoría **`empresa`**, se eliminó el selector de **Método / Forma de pago** (`forma_pago`) de la **Sección 3: Datos de Compra y Recepción**, ya que dicha definición corresponde ahora directamente al módulo de **Lotes**.
  - En la grilla `md:grid-cols-2` de la Sección 3 para `empresa`, quedaron alineados los dos campos activos (**Costo Adquisición ($)** y **Comentario para revisión (opcional)**), evitando espacios vacíos asimétricos.
  - En el backend (`VehiculoIngresoService::registrarIngreso`), la validación de `forma_pago` exige `required` únicamente para `particular` y pasa a `nullable` para `empresa`, garantizando que al crear o actualizar el expediente en `validacion_documentos` bajo categoría `empresa` el campo `forma_pago` se guarde como `null` (sin alterar columnas de base de datos ni registros históricos).
  - Las categorías **`particular`** y **`nuevos`** mantienen intactos sus campos y reglas de validación.
- **Archivos modificados:**
  - `resources/js/Pages/Vehiculos/Ingreso.vue`
  - `app/Services/VehiculoIngreso/VehiculoIngresoService.php`
  - `tests/Feature/FormaPagoIngresoParticularTest.php`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).


## 2026-12-28 — Registro Directo en Tabla Maestra `vehiculos` con Control `facturado` y Listo para Retirar Inmediato (Categoría Empresa)

- **Resumen funcional:**
  - Se simplificó el ciclo de ingreso de vehículos bajo categoría **`empresa`**: al registrar el ingreso (`VehiculoIngresoService::enviarEmpresaARevision`), el vehículo se crea inmediatamente dentro de `DB::transaction` en la tabla maestra `vehiculos` con **`facturado = false`** y **`fecha_facturacion = null`** (estado operativo inicial `'En Alistamiento'`), vinculando directamente la orden de `alistamientos_vehiculos` y el lote (`LoteProveedor`) al `id_vehiculo` real y registrando el evento inicial en el Kardex (`movimientos_vehiculos`).
  - Mientras `facturado === false`, el vehículo queda oculto del inventario comercial (`InventarioConsultaService::obtenerDatosDashboard` aplica el scope `Vehiculo::facturados()`), de la exportación Excel y del inicio de ventas (`MisVentasController::iniciar`), permitiendo que **Documentos**, **Conductor**, **Alistamiento**, **Compras** y **Bodega** operen desde el primer momento sobre el registro maestro real.
  - En **Validación de Documentos** (`ValidacionDocumentos/Show.vue` y `ValidacionDocumentosController::marcarListoParaRetirar`), el botón **«Confirmar Listo para Retirar»** queda habilitado desde el inicio para expedientes `empresa` (sin exigir documentación ni factura previa), ocultándose/reemplazándose solo cuando la orden ya fue confirmada como `listo_para_retirar`.
  - Al subir la factura en **Validación de Documentos** (`ValidacionDocumentosController::subirFacturaEmpresa`), se actualiza `vehiculos.facturado = true` y `vehiculos.fecha_facturacion = now()` sin duplicar el vehículo ni sobreescribir el progreso de Alistamiento/Patio, y se registra en el Kardex: *«Factura registrada. Vehículo marcado como facturado y habilitado en Inventario.»*
  - Las categorías **`particular`** y **`nuevos`** conservan su flujo habitual y el valor por defecto `facturado = true` (igual que todos los registros históricos existentes).
- **Base de datos:**
  - Migración `database/migrations/2026_12_28_110000_add_facturado_columns_to_vehiculos_table.php`: agrega `facturado` (`boolean`, `default(true)`, indexado) y `fecha_facturacion` (`timestamp`, nullable) en `vehiculos` con verificación previa `Schema::hasColumn`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_28_110000_add_facturado_columns_to_vehiculos_table.php` (nuevo)
  - `app/Models/Vehiculo.php` (`$fillable`, `casts()`, `scopeFacturados`)
  - `app/Services/VehiculoIngreso/VehiculoIngresoService.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `resources/js/Pages/ValidacionDocumentos/Show.vue`
  - `app/Services/Inventario/InventarioConsultaService.php`
  - `app/Http/Controllers/InventarioVehiculoController.php`
  - `app/Http/Controllers/MisVentasController.php`
  - `tests/Feature/EmpresaVehiculoFacturadoFlujoTest.php` (nuevo)
- **Comandos requeridos en local:** `php artisan migrate` y `npm run build` (ya ejecutados).


## 2026-12-28 — Remediación de Auditoría Técnica Integral — Fase 1 (Hallazgos Críticos)

- **Resumen funcional:**
  - **Seguridad urgente (`SEG-01`, `SEG-02`, `SEG-03`):**
    - `SEG-01` (Inyección OS / Path Traversal / fuga de errores): se endureció la validación de placas (`^[A-Z0-9]{5,10}$`), se reemplazó el archivo temporal predecible `axis_{$placa}.json` por un token criptográfico aleatorio (`bin2hex(random_bytes(12))`) con limpieza garantizada en `try/finally`, se aplicó `escapeshellarg()` a todos los argumentos en invocaciones `exec()` de Puppeteer/Node (`VehiculoIngresoController`, `ValidacionDocumentosController`) y se reemplazó la exposición directa de errores crudos por registro en `Log::warning` con mensaje seguro al cliente.
    - `SEG-02` (Registro público abierto y autorización en Inventario/Custodia): se deshabilitaron las rutas públicas `GET/POST /register` en `routes/auth.php` (el alta de cuentas corresponde exclusivamente a Usuarios de Administración), y se incorporaron guardas por roles Spatie en `InventarioVehiculoController` (listado, exportación Excel restringida a Administración/Contabilidad, descargas de documentos confidenciales y vehiculares, custodia, autosolicitud, carga de documentos/matrícula y anulación) y en `CustodiaDocumentosService` (confirmación de recepciones sin destinatario asignado).
    - `SEG-03` (BFLA e IDOR en Validación de Documentos): se unificó `ROLES_ADMINISTRATIVOS` (incluyendo `Administracion` sin tilde) y se aplicó la guarda central `asegurarAccesoExpediente()` en todos los endpoints de descarga y mutación de `ValidacionDocumentosController`, bloqueando al rol `Vendedor` el acceso o descarga de expedientes de categoría `empresa`, ocultando borradores (`404`) y restringiendo a Administración/Administrador las acciones administrativas críticas (`escanearMatricula`, `subirFacturaEmpresa`, `configurarTramitesOpcionales`, `saldarTramiteOpcional`, `corregirPlaca`, `corregirLecturaMatricula`).
  - **Crashes fatales y esquema de BD (`CON-01`, `CON-05`, `BD-03`):**
    - `CON-01`: en `MisVentasController::registrarPagoCredito()` se bloqueó y cargó `$ventaBloqueada` con `lockForUpdate()` y se revalidó el estado del crédito dentro de `DB::transaction`, eliminando el `ErrorException: Undefined variable $ventaBloqueada`.
    - `CON-05`: en `InventarioVehiculoController::subirFacturaVenta()` se corrigió la carga ansiosa de `cliente` (`id_cliente,nombre,apellido` en lugar de la columna inexistente `nombre_completo`) y se estandarizó `referencia_tabla = 'ventas_facturas'` con `referencia_id = $venta?->id_venta` para idempotencia contable.
    - `BD-03`: nueva migración que convierte `movimientos_vehiculos.id_usuario` en `nullable` con FK `nullOnDelete()` para evitar fallos SQL en movimientos generados por procesos automáticos/cron (`VerificarMatriculasCaducadas`). También se aseguró compatibilidad SQLite en `2026_12_27_212000_make_proveedor_id_nullable_on_ordenes_pago_proveedores_table.php` para la suite PHPUnit `:memory:`.
  - **Integridad contable e impuestos SRI (`CON-02`, `CON-03`, `CON-04`):**
    - `CON-02`: en `ValidacionDocumentosController::subirFacturaEmpresa()` la orden mensual `impuestos_sri` ahora calcula únicamente las retenciones practicadas (`IR + IVA retenido`), sin sumar el IVA en compras (crédito tributario); y en `PagoProveedorController::marcarPagado()` el pago de una orden `impuestos_sri` ya no duplica un nuevo asiento `egreso` en `asientos_contables`.
    - `CON-03`: se evitó la doble/triple contabilización de servicios de Alistamiento en `costos_vehiculos` excluyendo `categoria_solicitud = 'servicio'` y solicitudes con `desvinculado_logico = true` del bloque `Compras` en `CostoVehiculoService`, y diferenciando referencias entre `Alistamiento - Etapa 2` y `Alistamiento - Servicios` en `AlistamientoController::completarServicio()`.
    - `CON-04`: se segregaron los KPIs de `ContabilidadController::index()` (egresos/CxP vs. ingresos cobrados/pendientes por cobrar), se evitó la duplicación de egresos y reaplicación de retenciones por defecto al pagar lotes en `PagoProveedorController::sincronizarPagoLoteContable()` (añadiendo soporte `aplicar_retencion_proveedor_default` en `ContabilidadService`, aplicado también en órdenes de notaría), y en `ValidacionDocumentosController::persistirCreditoAdquisicion()` el asiento `cxp` registra `monto_financiado` en lugar del `costo_adquisicion` completo (evitando duplicar el abono inicial).
- **Base de datos:**
  - Migración `database/migrations/2026_12_28_123000_make_movimientos_vehiculos_id_usuario_nullable.php`: modifica `movimientos_vehiculos.id_usuario` a `nullable` con `nullOnDelete()`.
  - Migración `database/migrations/2026_12_27_212000_make_proveedor_id_nullable_on_ordenes_pago_proveedores_table.php`: ajuste de compatibilidad con el driver SQLite en pruebas.
- **Archivos creados o modificados:**
  - `app/Services/VehiculoIngreso/AxisCloudService.php`
  - `app/Http/Controllers/VehiculoIngresoController.php`
  - `routes/auth.php`
  - `app/Http/Controllers/InventarioVehiculoController.php`
  - `app/Services/Inventario/CustodiaDocumentosService.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `app/Http/Controllers/MisVentasController.php`
  - `app/Services/Costos/CostoVehiculoService.php`
  - `app/Http/Controllers/AlistamientoController.php`
  - `app/Http/Controllers/ContabilidadController.php`
  - `app/Http/Controllers/PagoProveedorController.php`
  - `app/Services/ContabilidadService.php`
  - `database/migrations/2026_12_28_123000_make_movimientos_vehiculos_id_usuario_nullable.php` (nuevo)
  - `database/migrations/2026_12_27_212000_make_proveedor_id_nullable_on_ordenes_pago_proveedores_table.php`
  - `tests/Feature/Auth/RegistrationTest.php`
  - `tests/Feature/CustodiaDocumentosAutosolicitudTest.php`
  - `tests/Feature/AuditoriaFase1CriticaTest.php` (nuevo)
- **Rutas, permisos y seguridad:**
  - Deshabilitadas `GET /register` y `POST /register`.
  - Reforzadas validaciones por roles Spatie en Inventario, Custodia y Validación de Documentos.
  - Todos los documentos confidenciales y facturas continúan almacenándose exclusivamente en disco privado `local` y entregándose mediante controladores autenticados con `X-Content-Type-Options: nosniff`.
- **Comandos requeridos en local:** `php artisan migrate --force` (ya ejecutado), `php artisan test` (18/18 pruebas de Fase 1 y regresiones aprobadas), `php vendor/bin/pint --dirty`.


## 2026-12-28 — Saldo Dinámico (`Total - Pagado`) y Validación de Monto Real Pagado en Lotes de Proveedores

- **Resumen funcional:**
  - En el módulo de **Pago a Proveedores y Lotes**, el cálculo de **Total** y **Saldo** dejó de basarse en `costo_adquisicion` y ahora se calcula dinámicamente desde el desglose fiscal de `asientos_contables` (`round(subtotal + iva - retencion, 2)`), usando `costo_adquisicion` únicamente como respaldo cuando aún no existe factura/asiento contable.
  - Tanto por vehículo como a nivel de lote (`total_saldo_lote`), el **Saldo** se calcula como `max(0, round(total - pagado, 2))` y el **Estado pago** se determina dinámicamente (`Pagado` cuando `saldo <= 0.01`, `Parcialmente pagado` cuando `pagado > 0 && saldo > 0.01`, `Pendiente` cuando `pagado <= 0`).
  - Se añadió validación estricta en backend (dentro de `DB::transaction` + `lockForUpdate()`) y en tiempo real en frontend para comparar el **monto real pagado** contra el **saldo pendiente real**:
    - Bloquea con error `422` si `monto > saldo_pendiente + 0.01` (*"El monto pagado ($X.XX) supera el saldo pendiente real a pagar ($Y.YY)."*) y deshabilita el botón de guardado en Vue.
    - Soporta abonos parciales (`0 < monto < saldo_pendiente`) con aviso informativo ámbar del saldo restante y actualización del estado a `Parcialmente pagado` (tanto en pagos por lote/vehículo como al saldar cuotas).
- **Archivos modificados:**
  - `app/Models/LoteProveedor.php` (`cargarAsientosFacturasPorPlacasYExpedientes`, `calcularDesgloseFiscalVehiculo`, `recalcularTotales`)
  - `app/Http/Controllers/PagoProveedorController.php` (`showLote`, `registrarPagoLote`, `saldarCuotaLote`, `cargarLotesParaListado`, `saldoPendienteVehiculoEnLote`)
  - `resources/js/Pages/PagosProveedores/LoteShow.vue`
  - `resources/js/Pages/PagosProveedores/Index.vue`
  - `tests/Feature/LotesProveedoresEmpresaTest.php`
- **Comandos requeridos en local:** `npm run build` y `php artisan test tests/Feature/LotesProveedoresEmpresaTest.php tests/Feature/PagoProveedoresNotariaTest.php` (ya ejecutados y aprobados).


## 2026-12-28 — Edición de Monto en Órdenes de Pago (Notarías) con Conservación de Tarifa de Referencia

- **Resumen funcional:**
  - En el módulo de **Pago a Proveedores y Lotes** (pestaña **Órdenes de Pago**), se mantuvo la generación automática de la orden con la tarifa configurada en `notaria_tarifas`, permitiendo ahora **editar el monto final a pagar** mientras la orden esté en estado `pendiente` (ya que el valor real depende de la factura de la notaría y la cantidad de hojas).
  - Se conserva el monto inicial en `monto_referencia` (mostrado en tabla como `Ref.: $X.XX` cuando difiere del monto final), se sincroniza el asiento `cxp` en `asientos_contables` y se registra el ajuste en observaciones y en el Kardex del vehículo.
  - Una vez pagada (`pagado`) o anulada (`anulado`), el monto queda en solo lectura en el frontend y bloqueado con error `422` en backend.
- **Base de datos:**
  - Migración `database/migrations/2026_12_28_134000_add_monto_referencia_to_ordenes_pago_proveedores_table.php`: agrega columna `monto_referencia` (`decimal(10,2)`, nullable) a `ordenes_pago_proveedores` verificando `Schema::hasColumn`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_28_134000_add_monto_referencia_to_ordenes_pago_proveedores_table.php` (nuevo)
  - `app/Models/OrdenPagoProveedor.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `app/Http/Controllers/PagoProveedorController.php` (`updateMonto`)
  - `routes/web.php` (`PATCH /pagos-proveedores/{orden}/monto`)
  - `resources/js/Pages/PagosProveedores/Index.vue`
  - `tests/Feature/PagoProveedoresNotariaTest.php`
- **Rutas, permisos y seguridad:**
  - `PATCH /pagos-proveedores/{orden}/monto` (`pagos-proveedores.monto.update`) protegido bajo `role:Administrador|Administracion|Administración|Administrativo|Contabilidad` y verificación de estado `pendiente` con `lockForUpdate()`.
- **Comandos requeridos en local:** `php artisan migrate --force`, `npm run build` y `php artisan test tests/Feature/PagoProveedoresNotariaTest.php` (ya ejecutados).


## 2026-12-28 — Opción "Ingreso por lote" en Categoría Empresa (Ingreso y Validación de Documentos)

- **Resumen funcional:**
  - En **Ingreso de Vehículos** (`Vehiculos/Ingreso.vue`), dentro de la categoría **`empresa`** junto al selector de **Proveedor**, se agregó el checkbox **`Ingreso por lote`** (`es_ingreso_lote`, marcado por defecto en `true` para preservar compatibilidad histórica).
  - En `VehiculoIngresoService`, la agrupación automática en `lotes_proveedores` (mismo proveedor + mismo día) exige ahora `es_ingreso_lote === true` para categoría `empresa`; los vehículos marcados como **No lote** (`false`) se registran de forma individual sin vincularse a un lote.
  - En **Validación de Documentos** (`ValidacionDocumentosController` + `FacturaEmpresaCard.vue` + `Show.vue`):
    - Si `es_ingreso_lote === true`: se mantiene la regla estricta de subir la **Factura** para avanzar e ir a **Pago a Proveedores (Lotes)**.
    - Si `es_ingreso_lote === false`: se muestra el badge **`Ingreso individual (No lote)`** y se habilita la subida de un **Comprobante de Pago** (almacenado en disco privado `local`) como alternativa a la factura para habilitar el vehículo en Inventario (`facturado = true`), marcando **`factura_pendiente = true`** y permitiendo cargar la **Factura** posteriormente (al cargarla se limpia `factura_pendiente = false` y se registra el asiento contable `egreso`/`pagado` en `asientos_contables`).
- **Base de datos:**
  - Migración `database/migrations/2026_12_28_135000_add_es_ingreso_lote_and_factura_pendiente_columns.php`: agrega `es_ingreso_lote` (`boolean`, default `true`) y `factura_pendiente` (`boolean`, default `false`) en `validacion_documentos` y `vehiculos` verificando `Schema::hasColumn`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_28_135000_add_es_ingreso_lote_and_factura_pendiente_columns.php` (nuevo)
  - `app/Models/ValidacionDocumento.php`
  - `app/Models/Vehiculo.php`
  - `app/Services/VehiculoIngreso/VehiculoIngresoService.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `resources/js/Pages/Vehiculos/Ingreso.vue`
  - `resources/js/Components/ValidacionDocumentos/FacturaEmpresaCard.vue`
  - `resources/js/Pages/ValidacionDocumentos/Show.vue`
  - `tests/Feature/LotesProveedoresEmpresaTest.php`
- **Almacenamiento y seguridad:** todos los comprobantes de pago y facturas se almacenan exclusivamente en disco privado `local` y se sirven por rutas autenticadas con cabecera `X-Content-Type-Options: nosniff`.
- **Comandos requeridos en local:** `php artisan migrate --force`, `npm run build` y `php artisan test tests/Feature/LotesProveedoresEmpresaTest.php` (ya ejecutados).


## 2026-12-28 — Componente Estándar de Comprobantes (`LectorComprobanteForm`) y Conexión Contable en Empresa No-Lote

- **Resumen funcional:**
  - En la subpestaña **`Comprobante de pago`** de **Validación de Documentos** (`FacturaEmpresaCard.vue` dentro de `ValidacionDocumentos/Show.vue`) para categoría **`empresa`** con **`es_ingreso_lote === false`**, se reemplazó el input de archivo simple por el componente reutilizable **`<LectorComprobanteForm />`** (con OCR Gemini Vision, monto real pagado, número de comprobante, fecha, ordenante, beneficiario, banco/método de pago y observaciones) y se muestra el resumen de datos guardados cuando ya existe un comprobante registrado.
  - En `ValidacionDocumentosController::subirComprobante()` (dentro de `DB::transaction`):
    - Valida y persiste todos los metadatos del comprobante en `pagos_vehiculos` mediante `PagoVehiculo::updateOrCreate(['validacion_documento_id', 'tipo_pago' => 'empresa_individual'])` con archivo en disco privado `local`.
    - Registra/actualiza de forma idempotente el asiento `egreso`/`pagado` en `asientos_contables` (`referencia_tabla = 'validacion_documentos'`, `referencia_id = $validacion->id`).
    - Al cargar posteriormente la **Factura** en `subirFacturaEmpresa()`, se complementa el **mismo asiento contable** con el desglose fiscal (`numero_factura`, `subtotal_0`, `subtotal_iva`, `valor_iva`, `retenciones`) preservando los datos del comprobante de pago sin duplicar el egreso, y se actualiza `factura_pendiente = false`.
- **Archivos modificados:**
  - `resources/js/Components/ValidacionDocumentos/FacturaEmpresaCard.vue`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `tests/Feature/LotesProveedoresEmpresaTest.php`
- **Comandos requeridos en local:** `npm run build` y `php artisan test tests/Feature/LotesProveedoresEmpresaTest.php` (ya ejecutados).


## 2026-12-28 — Generación Directa de Orden de Pago de Matrícula para Vehículos Nuevos en Inventario

- **Resumen funcional:**
  - En el módulo de **Inventario** (`SeccionTramitesAdministrativos.vue` dentro de `DetalleVehiculoModal.vue`), se mantuvo intacto el flujo de **Solicitar Generación de Matrícula** y **Solicitar Transferencia de Dominio** para las categorías **`particular`** y **`empresa`**.
  - Exclusivamente para vehículos de categoría **`nuevos`** (`metodo_ingreso === 'nuevos'`), se reemplazaron dichos controles por el botón **`Generar orden de pago de matrícula`**, que abre un modal para ingresar el **valor/monto** y observaciones opcionales, generando una orden en `ordenes_pago_proveedores` (`categoria_pago = 'matricula'`, `proveedor_id = null`, `concepto = 'Pago de Matrícula — {placa}'`) y su CxP correspondiente en `asientos_contables`.
  - Si ya existe una orden activa (`pendiente` o `pagado`) para la placa, el backend bloquea duplicados (`422`) y la interfaz muestra el estado en vivo (`Pendiente de pago` / `Pagada`), monto, enlace a **Pago a Proveedores** y botón deshabilitado (`Orden ya generada`).
  - En **Pago a Proveedores** (`PagoProveedorController` + `PagosProveedores/Index.vue`), la orden se muestra bajo **Órdenes de Pago** con beneficiario `'Matrícula Vehicular'` y badge **`🪪 Matrícula`**; al marcarla pagada, el estado se refleja automáticamente en **Inventario**.
- **Archivos modificados:**
  - `app/Models/OrdenPagoProveedor.php` (`CATEGORIA_MATRICULA`)
  - `routes/web.php` (`POST /vehiculos/{vehiculo}/orden-pago-matricula`)
  - `app/Http/Controllers/InventarioVehiculoController.php` (`generarOrdenPagoMatricula`)
  - `app/Services/Inventario/InventarioConsultaService.php` (precarga sin N+1 de `orden_pago_matricula` en `tramites_administrativos`)
  - `app/Http/Controllers/PagoProveedorController.php`
  - `resources/js/Components/Vehiculos/SeccionTramitesAdministrativos.vue`
  - `resources/js/Pages/PagosProveedores/Index.vue`
  - `tests/Feature/PagoProveedoresNotariaTest.php`
- **Rutas, permisos y seguridad:**
  - `POST /vehiculos/{vehiculo}/orden-pago-matricula` (`vehiculos.orden-pago-matricula.store`) restringido a Administración / Administrador (`puedeSubirContrato()`), validando categoría `nuevos` y concurrencia con `DB::transaction` + `lockForUpdate()`.
- **Comandos requeridos en local:** `npm run build` y `php artisan test tests/Feature/PagoProveedoresNotariaTest.php` (ya ejecutados).


## 2026-12-28 — Bandera "Tipo Banco" en Proveedores y Matrícula Opcional en Validación de Documentos

- **Resumen funcional:**
  - Se agregó el indicador booleano **`es_tipo_banco`** (`¿Es proveedor Tipo Banco?`) en la gestión de **Proveedores** (crear/editar y badge **`🏦 Tipo Banco`** en el listado).
  - En **Validación de Documentos**, para vehículos de categoría **`empresa`** cuyo proveedor tiene `es_tipo_banco = true`, la subida y comparación de matrícula pasa a ser **opcional** (badge **`Opcional — Proveedor Tipo Banco`** en el Paso 1) y los botones **Aprobar** / **Rechazar** quedan habilitados tanto en frontend (`DecisionHumanaCard.vue`, `Show.vue`) como en backend (`ValidacionDocumentosController::decidir()`).
  - Para proveedores normales (`es_tipo_banco = false`) de categoría `empresa`, se mantiene intacta la obligatoriedad de subir la matrícula antes de aprobar o rechazar.
- **Base de datos:**
  - Migración `database/migrations/2026_12_28_154500_add_es_tipo_banco_to_proveedores_table.php`: agrega `es_tipo_banco` (`boolean`, `default(false)`) a `proveedores` verificando `Schema::hasColumn`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_28_154500_add_es_tipo_banco_to_proveedores_table.php` (nuevo)
  - `app/Models/Proveedor.php`
  - `app/Http/Controllers/ProveedorController.php`
  - `resources/js/Pages/Proveedores/Index.vue`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `resources/js/Components/ValidacionDocumentos/DecisionHumanaCard.vue`
  - `resources/js/Pages/ValidacionDocumentos/Show.vue`
  - `tests/Feature/LotesProveedoresEmpresaTest.php`
- **Comandos requeridos en local:** `php artisan migrate --force`, `npm run build` y `php artisan test tests/Feature/LotesProveedoresEmpresaTest.php` (ya ejecutados).


## 2026-12-28 — Creación de Nuevos Usuarios desde el Módulo de Usuarios y Roles

- **Resumen funcional:**
  - Se habilitó la creación directa de cuentas internas desde **Usuarios y Roles** (`Usuarios/Index.vue`) mediante el botón **`+ Nuevo Usuario`** y modal con `useForm`.
  - Permite definir nombre, correo, contraseña con confirmación, rol Spatie (`rolesDisponibles`) y, cuando el rol seleccionado es **`Vendedor`**, activar **`¿Es Jefe de Patio?`** (`es_jefe_patio`) y seleccionar los patios asignados (`patio_ids` → tabla pivote `user_patios`).
- **Archivos modificados:**
  - `routes/web.php` (`POST /usuarios` → `usuarios.store`)
  - `app/Http/Controllers/UsuarioController.php` (`store`)
  - `resources/js/Pages/Usuarios/Index.vue`
  - `tests/Feature/RolesPermisosMatrizTest.php`
- **Rutas, permisos y seguridad:**
  - `POST /usuarios` (`usuarios.store`) protegido con middleware `role:Administrador` y validación `abort_unless($request->user()?->hasRole('Administrador'), 403)` en controlador; creación atómica dentro de `DB::transaction()` con contraseña hasheada (`Hash::make`).
- **Comandos requeridos en local:** `npm run build` y `php artisan test tests/Feature/RolesPermisosMatrizTest.php` (ya ejecutados).


## 2026-12-29 — Lugares de Retiro por Proveedor, Notarías como Proveedor Independiente y Orden a Notaría en $0.00 sin Tarifa Fija

- **Resumen funcional:**
  1. **Lugares de retiro configurables por proveedor (`Proveedores` → `Ingreso de Vehículos`):**
     - En `Proveedores/Index.vue` y `ProveedorController` se añadió una lista dinámica para agregar y quitar múltiples **lugares de retiro** (`lugares_retiro`) por proveedor.
     - En `Vehiculos/Ingreso.vue` (categorías **`empresa`** y **`nuevos`**) y `VehiculoIngresoController::create()`, se reemplazó el campo de texto libre de **Lugar a retirar el vehículo** por un `<select>` poblado con los lugares de retiro del proveedor seleccionado (con autoselección cuando solo existe uno).
  2. **Teléfono opcional y acceso rápido a Notarías (`Proveedores`):**
     - El campo **Teléfono** en `proveedores` pasa a ser opcional (`nullable`) en base de datos, validación backend y formulario Vue.
     - Junto al selector de **Notaría asignada** en `Proveedores/Index.vue`, se agregó el botón **`+ Crear notaría`** que abre directamente el catálogo de **Notarías** (`?catalogo=notarias`).
  3. **Notarías como proveedor independiente con retenciones y tabla de anticipos (`AdminCatalogosController`):**
     - Se creó la tabla `proveedor_anticipos_favor` (`id`, `proveedor_id`, `monto`, `saldo_disponible`, `descripcion`, `ruta_comprobante`, `user_id`, `timestamps`) y la columna `notarias.proveedor_id`.
     - Al crear o actualizar una notaría en `AdminCatalogosController`, se crea o sincroniza automáticamente su registro independiente en `proveedores` (`tipo = 'Notaria'`), permitiendo configurar sus propias retenciones predeterminadas (`retencion_ir_id`, `retencion_iva_id`) igual que cualquier proveedor.
  4. **Orden de pago a notaría en `$0.00` cuando no existe tarifa fija (`ValidacionDocumentosController`):**
     - En `generarOrdenPagoNotariaAlAprobar()` (invocado también de forma idempotente al subir la factura del vehículo en `subirFacturaEmpresa()`), cuando el proveedor tiene notaría asignada pero no existe tarifa fija configurada para el tipo de contrato, se genera igualmente la orden en `ordenes_pago_proveedores` con `monto = 0.00`, `monto_referencia = 0.00` y `estado = 'pendiente'` (vinculada al `proveedor_id` independiente de la notaría cuando existe) para poder editar su valor final al recibir la factura de la notaría.
- **Base de datos:**
  - Migración `database/migrations/2026_12_29_133000_add_lugares_retiro_anticipos_and_notaria_proveedor.php` (agrega `proveedores.lugares_retiro` JSON nullable, vuelve `proveedores.telefono` nullable, agrega `notarias.proveedor_id` y crea `proveedor_anticipos_favor`).
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_29_133000_add_lugares_retiro_anticipos_and_notaria_proveedor.php` (nuevo)
  - `app/Models/Proveedor.php`
  - `app/Models/Notaria.php`
  - `app/Http/Controllers/ProveedorController.php`
  - `resources/js/Pages/Proveedores/Index.vue`
  - `app/Http/Controllers/AdminCatalogosController.php`
  - `app/Http/Controllers/VehiculoIngresoController.php`
  - `resources/js/Pages/Vehiculos/Ingreso.vue`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
- **Rutas, permisos y seguridad:**
  - No se alteraron permisos ni middlewares existentes; cualquier `ruta_comprobante` futura en `proveedor_anticipos_favor` mantiene la regla estricta de almacenamiento privado en disco `local`.
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build`.


## 2026-12-29 — Reordenación de «Subir Factura» / «Ir a Pago a Proveedores» y Sincronización de Órdenes de Pago en Costos por Vehículo

- **Resumen funcional:**
  1. **Reordenación visual en Validación de Documentos (`FacturaEmpresaCard.vue`):** En la sección de pagos/factura de categorías `empresa` y `nuevos` ingresadas por lote (renderizada en `ValidacionDocumentos/Show.vue`), ahora aparece **primero** el bloque de **Subir Factura** y **justo después** el recuadro informativo con el resumen del lote y el botón **`Ir a Pago a Proveedores →`**.
  2. **Sincronización de órdenes de pago en Costos por Vehículo (`CostoVehiculoService.php`):** En `sincronizarDesdeModulosExternos()` (invocado desde `CostosVehiculoController::index()` y `show()`), se añadió la sincronización idempotente de `ordenes_pago_proveedores` (excluyendo `impuestos_sri` y órdenes anuladas o en `$0.00`) hacia `costos_vehiculos` con `origen_modulo = 'Pago a Proveedores'` y `referencia_origen_id = orden.id`:
     - Órdenes de **notaría** y **matrícula** se registran en `Trámites / Matrícula / Multas` y se suman a `gastos_acumulados` / `costo_total_real`.
     - Órdenes de categoría **`proveedor`** se marcan como `Adquisición de Vehículo` (excluidas de `gastos_acumulados`) para evitar duplicar `vehiculos.costo_adquisicion` ni los lotes de adquisición.
     - Se limpian automáticamente registros de `costos_vehiculos` si la orden correspondiente es anulada o vuelve a `$0.00`.
- **Archivos modificados:**
  - `resources/js/Components/ValidacionDocumentos/FacturaEmpresaCard.vue`
  - `app/Services/Costos/CostoVehiculoService.php`
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).


## 2026-12-29 — Pago por Lotes y Saldo a Favor para Notarías, Crédito Personalizado en Lotes y Etiqueta «Factura no subida» en IVA

- **Resumen funcional:**
  1. **Pago por lotes y saldo a favor para Notarías (`PagoProveedorController`, `PagosProveedores/Index.vue`):**
     - En la pestaña **Órdenes de pago (Notarías / Proveedores)** se añadieron checkboxes para seleccionar múltiples órdenes **pendientes de la misma notaría** (bloqueando mezclar notarías distintas) y saldarlas en un solo pago por lote con **un único comprobante** en almacenamiento privado `local` (`pagos-proveedores/lotes-notaria/{notariaId}/comprobantes`).
     - Se agregó el botón y modal **`+ Registrar saldo a favor (Notaría)`** que registra anticipos en `proveedor_anticipos_favor` asociados al `proveedor_id` independiente de cada notaría (comprobante opcional en `local`: `pagos-proveedores/anticipos/{proveedorId}`), mostrando chips con los saldos disponibles y permitiendo descontarlos automáticamente (FIFO) al pagar un lote de la notaría.
  2. **Crédito personalizado calcado en Lotes (`PagosProveedores/LoteShow.vue`, `PagoProveedorController`):**
     - En la modalidad **`4. Crédito total`**, se replicó la lógica y UX exacta de **Crédito personalizado** de `GestionPagosCard.vue` (`ValidacionDocumentos/Show.vue`): resumen en vivo de `Total cuotas` y `Saldo restante`, botón **`+ Añadir cuota`**, filas dinámicas (`Cuota #N`, `Valor de la cuota ($) *`, `Fecha de vencimiento *`, botón `✕`), alertas de faltante o exceso, y validación estricta de coincidencia (`< $0.01`) en frontend y backend (manteniendo el generador rápido de cuotas mensuales como sección desplegable opcional).
  3. **Etiqueta «Factura no subida» en columna IVA (`PagoProveedorController`, `LoteProveedor`, `PagosProveedores/Index.vue`, `PagosProveedores/LoteShow.vue`):**
     - Se calcula `tiene_factura_subida` en órdenes y vehículos de lote (`ruta_factura` o `numero_factura` del asiento contable, o `ruta_factura` del expediente).
     - Si aún no se ha subido factura, la columna **IVA** muestra el badge **`Factura no subida`** en lugar de `$0.00`.
     - Si la factura sí está subida y su IVA real es `0`, se muestra `$0.00` normalmente sin alerta.
- **Archivos modificados:**
  - `routes/web.php`
  - `app/Models/LoteProveedor.php`
  - `app/Http/Controllers/PagoProveedorController.php`
  - `resources/js/Pages/PagosProveedores/Index.vue`
  - `resources/js/Pages/PagosProveedores/LoteShow.vue`
- **Rutas, permisos y seguridad:**
  - `POST /pagos-proveedores/notarias/pagar-lote` (`pagos-proveedores.notarias.pagar-lote`)
  - `POST /pagos-proveedores/notarias/anticipos` (`pagos-proveedores.notarias.anticipos.store`)
  - `GET /pagos-proveedores/notarias/anticipos/{anticipo}/comprobante` (`pagos-proveedores.notarias.anticipos.comprobante`)
  - Todas protegidas bajo el grupo `role:Administrador|Administracion|Administración|Administrativo|Contabilidad`, usando transacciones con `lockForUpdate()`, almacenamiento privado en disco `local` y cabecera `X-Content-Type-Options: nosniff`.
- **Comandos requeridos en local:** `npm run build` (ejecutado).


## 2026-12-29 — Separación Contable de Notarías como Proveedores Independientes y Desglose de IVA al Saldar Órdenes de Notaría

- **Resumen funcional:**
  1. **Separación contable de Notarías en `ordenes_pago_proveedores` y `asientos_contables`:**
     - Se añadió `Notaria::asegurarProveedorIndependiente()` para garantizar que toda notaría cuente con su registro propio en `proveedores` (`tipo = 'Notaria'`), sin heredar jamás el `id_proveedor` del proveedor del vehículo (conservando la trazabilidad hacia el vehículo únicamente por `id_vehiculo` / `vehiculo_id` y el proveedor de origen en `proveedor_origen_id`).
     - En `ValidacionDocumentosController`, `PagoProveedorController` y `ContabilidadController` se usa siempre el `proveedor_id` independiente de la notaría y se normalizan idempotentemente órdenes/asientos previos de notaría.
     - En `Contabilidad/Index.vue` (Libro Central) se identifica el proveedor con el badge **`Notaría`** y se muestra el desglose de bases (`0%` / `Grav.`), IVA, retenciones y total factura / neto a pagar.
  2. **Subida de factura con desglose de IVA (`<LectorFacturaIA />`) al saldar orden individual o lote de notaría:**
     - En `PagoProveedorController::index()` se envían `ivaVigente`, `retencionesIr` y `retencionesIva` a `PagosProveedores/Index.vue`, precargando las retenciones predeterminadas del proveedor independiente de la notaría.
     - Tanto el modal de **Registrar pago (individual)** como el modal de **Pagar lote de notaría** integran `<LectorFacturaIA />` para escanear o capturar manualmente `subtotal_0`, `subtotal_iva`, `valor_iva`, `retenciones` y `total_factura` (guardando la factura en disco privado `local`).
     - Al pagar individualmente o en lote, `PagoProveedorController` (`marcarPagado` y `pagarLoteNotaria`, distribuyendo proporcionalmente al centavo exacto en lotes) actualiza `asiento_contable_id`, `subtotal`, `iva`, `retencion` y `monto` en `ordenes_pago_proveedores` y sincroniza `asientos_contables`, habilitando el botón **`Ver factura`** en el historial de órdenes y en el Libro Central.
- **Archivos modificados:**
  - `app/Models/Notaria.php`
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `app/Http/Controllers/PagoProveedorController.php`
  - `resources/js/Pages/PagosProveedores/Index.vue`
  - `app/Http/Controllers/ContabilidadController.php`
  - `resources/js/Pages/Contabilidad/Index.vue`
- **Rutas, permisos y seguridad:**
  - Facturas y comprobantes de órdenes individuales y lotes de notaría almacenados exclusivamente en disco privado `local` y servidos mediante `contabilidad.archivo.ver` / `pagos-proveedores.comprobante.ver` con cabecera `X-Content-Type-Options: nosniff`.
- **Comandos requeridos en local:** `npm run build` (ejecutado).


## 2026-12-29 — Asignación Manual por Vehículo y Cuotas/Saldos Abiertos sin Fecha Fija en Lotes de Proveedores

- **Resumen funcional:**
  1. **Integridad relacional en BD (`lote_pago_asignaciones`, `lote_pagos_proveedores` y `vehiculos`):**
     - Nueva tabla `lote_pago_asignaciones` (`id`, `lote_pago_id` FK con cascade a `lote_pagos_proveedores`, `vehiculo_id` FK a `vehiculos.id_vehiculo`, `monto`, `timestamps`) para trazar exactamente qué vehículos y por qué monto cubre cada pago del lote.
     - En `lote_pagos_proveedores` se aseguró `fecha_vencimiento` nullable, `es_cuota_abierta` (`boolean`, default `false`) y soporte de estados `pendiente_solicitud`, `parcial`, `pagado` (además de `pendiente`/`vencido`).
     - En `vehiculos` se agregaron `monto_pagado_proveedor`, `saldo_pendiente_proveedor` y `estado_pago_proveedor` (`pendiente`, `parcialmente_pagado`, `pagado`, `credito`).
  2. **UI de asignación manual sin cascada ni auto-asignación (`PagosProveedores/LoteShow.vue`):**
     - Conserva las 4 modalidades (`contado_lote`, `contado_vehiculo`, `50_50`, `credito_total`).
     - Cada vehículo inicia desmarcado; al marcarlo se habilita su input de monto con botón auxiliar **`Saldo total`**, barra en vivo (**`Monto pago`**, **`Asignado`**, **`Restante / Sin asignar`**) y validaciones en tiempo real.
     - Permite registrar el remanente (en `contado_lote` o `50_50`) o cuotas de `credito_total` como **cuota / saldo abierto sin fecha fija** (`fecha_vencimiento` opcional) para subir comprobante después en disco privado `local`.
     - Añade botón y modal de **Historial de Pagos por vehículo** en la tabla del lote y asignación manual también al saldar cuotas de lote.
  3. **Backend atómico (`PagoProveedorController`, `LoteProveedor`):**
     - Dentro de `DB::transaction()` con `lockForUpdate()`, valida `asignaciones[].monto > 0`, `monto <= saldo_pendiente_vehiculo` y `sum(asignaciones) <= monto_pago` (tolerancia `0.01`).
     - Inserta cabecera en `lote_pagos_proveedores` + filas en `lote_pago_asignaciones` (y cuotas abiertas si aplica), recalcula `LoteProveedor` y únicamente los vehículos explícitamente asignados (dejando intactos los no marcados), registra Kardex en `movimientos_vehiculos` solo para las unidades asignadas y sincroniza `asientos_contables` sin duplicar en `ordenes_pago_proveedores`.
- **Base de datos:**
  - Migración `database/migrations/2026_12_29_161500_add_lote_pago_asignaciones_and_cuotas_abiertas.php`.
- **Archivos creados o modificados:**
  - `database/migrations/2026_12_29_161500_add_lote_pago_asignaciones_and_cuotas_abiertas.php` (nuevo)
  - `app/Models/LotePagoProveedor.php`
  - `app/Models/LoteProveedor.php`
  - `app/Models/vehiculo.php`
  - `app/Http/Controllers/PagoProveedorController.php`
  - `resources/js/Pages/PagosProveedores/LoteShow.vue`
- **Rutas, permisos y seguridad:**
  - Sin nuevas rutas públicas; todos los comprobantes de pagos y cuotas abiertas se guardan exclusivamente en disco privado `local`.
- **Comandos requeridos en local:** `php artisan migrate --force` y `npm run build`.


## 2026-12-29 — Unificación del Módulo de Pago por Lote en un Solo Flujo Único (`modalidad = 'unificado'`)

- **Resumen funcional:**
  - Se eliminaron por completo los selectores y bifurcaciones de las 4 modalidades antiguas (`contado_lote`, `contado_vehiculo`, `50_50`, `credito_total`) en `PagosProveedores/LoteShow.vue`.
  - Se dejó una vista directa de **3 bloques**:
    1. **KPIs del lote** (`Total lote`, `Pagado`, `Saldo pendiente`), desglose fiscal y tabla de vehículos con barra de avance individual e historial por unidad.
    2. **Aplicar pago / Asignación manual por vehículo:** `<LectorComprobanteForm />` (disco privado `local`), monto pagado, barra en vivo (`Monto pago` | `Asignado` | `Por asignar`), checkboxes por vehículo iniciando desmarcados con barra de progreso por unidad y botón auxiliar **`Saldo total`** (sin reparto automático ni cascada).
    3. **Cuotas / Créditos pendientes e Historial:** registro directo de cuotas abiertas (`fecha_vencimiento` opcional, `estado = 'pendiente_solicitud'`) o con fecha + historial unificado de comprobantes aplicados y cuotas pendientes con modal de liquidación y asignación manual.
  - En `PagoProveedorController::registrarPagoLote()` se consolidó el registro bajo `modalidad = 'unificado'` (`LotePagoProveedor::MODALIDAD_UNIFICADO`) preservando total compatibilidad con registros históricos en BD sin migraciones destructivas, manteniendo actualizados `monto_pagado_proveedor`, `saldo_pendiente_proveedor` y `estado_pago_proveedor` en `vehiculos` y el Kardex (`movimientos_vehiculos`).
- **Archivos modificados:**
  - `app/Models/LotePagoProveedor.php`
  - `app/Models/LoteProveedor.php`
  - `app/Http/Controllers/PagoProveedorController.php`
  - `resources/js/Pages/PagosProveedores/LoteShow.vue`
- **Comandos requeridos en local:** `npm run build` (ejecutado).

## 2026-12-29 — Validación de Documentos `empresa`: Matrícula Persistida y Decisión Manual ante Fallos de Auditoría

- **Resumen funcional:**
  - `ValidacionDocumentosController::escanearMatricula()` guarda primero la matrícula en disco privado `local` y persiste `ruta_documento` / `mime_type` en el expediente antes de llamar a Gemini o AxisCloud.
  - Los errores o respuestas fallidas de auditoría devuelven HTTP 200 con `archivo_guardado: true`, `auditoria_completada: false` y la URL protegida de la matrícula; la UI conserva el archivo, muestra aviso ámbar y notifica a `Show.vue`.
  - `Show.vue` pasa el estado de matrícula cargada a `DecisionHumanaCard.vue`; Aprobar y Rechazar se habilitan para `empresa` sin exigir auditoría exitosa, siempre que el archivo exista físicamente. El backend mantiene la regla para proveedores Tipo Banco.
  - La descarga protegida busca primero la matrícula en `local` y mantiene lectura de rutas heredadas desde el disco configurado.
- **Base de datos:** Sin nuevas migraciones ni cambios de esquema.
- **Archivos modificados:**
  - `app/Http/Controllers/ValidacionDocumentosController.php`
  - `app/Services/VehiculoIngreso/AuditoriaVehicularService.php`
  - `resources/js/Components/EscanerAuditoriaMatricula.vue`
  - `resources/js/Components/ValidacionDocumentos/DecisionHumanaCard.vue`
  - `resources/js/Pages/ValidacionDocumentos/Show.vue`
  - `tests/Feature/ValidacionEmpresaFlujoTest.php`
- **Rutas, permisos y seguridad:** Se conserva `POST validacion-documentos.escanear.matricula` bajo autenticación/permisos existentes. Matrículas privadas en disco `local`; descargas mediante ruta protegida.
- **Comandos requeridos en local:** `php artisan test --filter=ValidacionEmpresaFlujoTest`, `php -l` en controladores modificados y `npm run build`.


---

## 2026-12-29 — Inventario: Sincronización de Saldo Pendiente por Placa desde Pago a Proveedores (Lotes)

- **Resumen funcional:**
  - En `InventarioConsultaService` (consumido por `InventarioVehiculoController::index`), para vehículos de categoría **`empresa`** y **`nuevos`** (exclusivamente para roles financieros/admin con `puedeVerDatosFinancieros`; oculto a `Vendedor` sin ocultar otros campos comerciales), se calcula en lote (sin N+1) el saldo pendiente real por placa desde `lote_pago_asignaciones`, `lote_pagos_proveedores` y `asientos_contables` (`LoteProveedor::calcularDesgloseFiscalVehiculo`), exponiendo `saldo_pendiente_lote`, `saldo_pendiente_credito`, `total_neto_lote` y `lote_pago_resumen` (sincronizando también `saldo_pendiente_pago` y `total_pagado` cuando el vehículo pertenece a un lote). La categoría **`particular`** permanece intacta.
  - En `Vehiculos/Inventario.vue` (columna **Crédito**), `DetalleInformacionGeneral.vue`, `DetalleVehiculoModal.vue` y `DetallePagosVehiculo.vue` se muestra el saldo pendiente por placa desde el lote (o badge verde **`✓ Pagado`** cuando es `0`), junto con acceso directo al lote en Pago a Proveedores.
- **Base de datos:** Sin migraciones.
- **Archivos modificados:**
  - `app/Services/Inventario/InventarioConsultaService.php`
  - `resources/js/Pages/Vehiculos/Inventario.vue`
  - `resources/js/Components/Vehiculos/DetalleVehiculoModal.vue`
  - `resources/js/Components/Vehiculos/DetalleInformacionGeneral.vue`
  - `resources/js/Components/Vehiculos/DetallePagosVehiculo.vue`
- **Rutas, permisos y seguridad:** Sin nuevas rutas ni cambios en almacenamiento privado (`local`). Campos de saldo de lote omitidos del payload para roles sin permiso financiero (`Vendedor`).
- **Comandos requeridos en local:** `npm run build` (ya ejecutado).
