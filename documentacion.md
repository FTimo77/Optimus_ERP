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
