const puppeteer = require('puppeteer');
const fs = require('fs');
const { bloquearRecursosPesados } = require('./proxy_helper.cjs');

if (!process.env.PUPPETEER_CACHE_DIR && process.platform === 'win32') {
    process.env.PUPPETEER_CACHE_DIR = 'C:\\Users\\LENOVO\\.cache\\puppeteer';
}

function obtenerRutaNavegadorWindows() {
    if (process.platform !== 'win32') return undefined;
    const rutas = [
        'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
        'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
        'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
        'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe'
    ];
    return rutas.find((r) => fs.existsSync(r));
}

function procesarDetalleDeudas(listaRaw) {
    const lista = Array.isArray(listaRaw) ? listaRaw : [];

    let totalMontoOriginal = 0;
    let totalSaldoDeuda = 0;
    let totalSaldoImpuesto = 0;
    let totalSaldoInteres = 0;
    let totalSaldoMulta = 0;
    let totalSaldoRecargo = 0;

    let ruc = null;
    let razonSocial = null;
    let provincia = null;

    const listado = lista.map((item) => {
        if (!ruc && item.numeroRuc) ruc = item.numeroRuc;
        if (!razonSocial && item.razonSocial) razonSocial = item.razonSocial;
        if (!provincia && item.nombreProvincia) provincia = item.nombreProvincia;

        const montoDeuda = Number(item.montoDeuda || 0);
        const saldoDeuda = Number(item.saldoDeuda || 0);
        const saldoImpuesto = Number(item.saldoImpuesto || 0);
        const saldoInteres = Number(item.saldoInteres || 0);
        const saldoMulta = Number(item.saldoMulta || 0);
        const saldoRecargo = Number(item.saldoRecargo || 0);

        totalMontoOriginal += montoDeuda;
        totalSaldoDeuda += saldoDeuda;
        totalSaldoImpuesto += saldoImpuesto;
        totalSaldoInteres += saldoInteres;
        totalSaldoMulta += saldoMulta;
        totalSaldoRecargo += saldoRecargo;

        return {
            codigo_resumen: item.codigoResumenDeudor,
            codigo_obligacion: item.codigoObligacion,
            impuesto: item.nombreImpuesto || 'OTRO',
            anio_fiscal: item.anioFiscal,
            mes_fiscal: item.mesFiscal,
            estado: item.estadoRegistro,
            tipo_deuda: item.tipoDeuda,
            fecha_emision: item.fechaEmision,
            fecha_firmeza: item.fechaFirmeza,
            oficina: item.nombreOficina || item.nombreProvincia,
            monto_original: Number(montoDeuda.toFixed(2)),
            saldo_deuda: Number(saldoDeuda.toFixed(2)),
            saldo_impuesto: Number(saldoImpuesto.toFixed(2)),
            saldo_interes: Number(saldoInteres.toFixed(2)),
            saldo_multa: Number(saldoMulta.toFixed(2)),
            saldo_recargo: Number(saldoRecargo.toFixed(2)),
            pagos_previos: Number(item.pagosPrevios || 0),
            aplica_descuento: item.aplicaDescuento === 'SI'
        };
    });

    return {
        ruc,
        razon_social: razonSocial,
        provincia,
        total_monto_original: Number(totalMontoOriginal.toFixed(2)),
        total_saldo_deuda: Number(totalSaldoDeuda.toFixed(2)),
        total_saldo_impuesto: Number(totalSaldoImpuesto.toFixed(2)),
        total_saldo_interes: Number(totalSaldoInteres.toFixed(2)),
        total_saldo_multa: Number(totalSaldoMulta.toFixed(2)),
        total_saldo_recargo: Number(totalSaldoRecargo.toFixed(2)),
        listado
    };
}

async function consultarSriDeudas(browser, identificacion) {
    const idLimpia = String(identificacion || '').replace(/\D/g, '');
    if (idLimpia.length !== 10 && idLimpia.length !== 13) {
        return {
            ok: false,
            fuente: 'SRI_DEUDAS',
            consultado: false,
            identificacion: idLimpia,
            motivo: 'identificacion_invalida',
            tiene_deudas: false,
            deuda_firme: 0,
            suspendidas: 0,
            cantidad: 0,
            listado: [],
            error: 'La cédula o RUC debe tener 10 o 13 dígitos.'
        };
    }

    const page = await browser.newPage();
    try {
        await bloquearRecursosPesados(page, { bloquearCss: true });
        await page.setUserAgent(
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36'
        );

        // 1. Abrir el portal del SRI una sola vez para pasar el firewall F5
        const navResp = await page.goto(
            'https://srienlinea.sri.gob.ec/sri-en-linea/inicio/NAT',
            { waitUntil: 'domcontentloaded', timeout: 10000 }
        );
        if (navResp && (navResp.status() === 403 || navResp.status() === 429)) {
            return {
                ok: false,
                fuente: 'SRI_DEUDAS',
                consultado: true,
                identificacion: idLimpia,
                tiene_deudas: false,
                deuda_firme: 0,
                suspendidas: 0,
                cantidad: 0,
                listado: [],
                error: `SRI Deudas bloqueado (HTTP ${navResp.status()})`
            };
        }

        // 2. Ejecutar ambas llamadas encadenadas dentro del contexto del navegador con timeout corto
        const resultado = await page.evaluate(async (idBuscada) => {
            const base = 'https://srienlinea.sri.gob.ec/sri-deudas-servicio-internet/rest';
            const fetchCorto = async (url, ms = 6000) => {
                const c = new AbortController();
                const t = setTimeout(() => c.abort(), ms);
                try {
                    return await fetch(url, {
                        method: 'GET',
                        headers: { 'Accept': 'application/json, text/plain, */*' },
                        signal: c.signal
                    });
                } finally {
                    clearTimeout(t);
                }
            };

            // PASO A: Resumen por cédula/RUC -> devuelve deudaFirme, suspendidas y codigoPersonaDeudor
            const urlResumen = `${base}/ConsultaDeuda/obtenerDeudaPorIdentificacion?identificacion=${encodeURIComponent(idBuscada)}`;
            const resResumen = await fetchCorto(urlResumen, 6000);

            const txtResumen = await resResumen.text();
            let resumen = null;
            try {
                resumen = txtResumen ? JSON.parse(txtResumen) : null;
            } catch (e) {
                return { ok: false, paso: 'resumen', status: resResumen.status, raw: txtResumen.slice(0, 300) };
            }

            if (!resResumen.ok || !resumen) {
                return { ok: false, paso: 'resumen', status: resResumen.status, raw: txtResumen.slice(0, 300) };
            }

            const codigoPersona = resumen.codigoPersonaDeudor || null;
            const deudaFirme = Number(resumen.deudaFirme || 0);
            const suspendidas = Number(resumen.suspendidas || 0);

            // PASO B: Solo si tiene codigoPersonaDeudor y deuda firme > 0, consultamos el detalle
            let detalle = [];
            if (codigoPersona && deudaFirme > 0) {
                const urlDetalle = `${base}/ResumenDeudor/obtenerDetalleDeudas?codigoPersona=${encodeURIComponent(codigoPersona)}&tipoDeuda=FIR&tipoConsulta=C`;
                const resDetalle = await fetch(urlDetalle, {
                    method: 'GET',
                    headers: { 'Accept': 'application/json, text/plain, */*' }
                });
                const txtDetalle = await resDetalle.text();
                try {
                    const parsed = txtDetalle ? JSON.parse(txtDetalle) : [];
                    detalle = Array.isArray(parsed) ? parsed : [];
                } catch (e) {
                    detalle = [];
                }
            }

            return {
                ok: true,
                resumen,
                detalle
            };
        }, idLimpia);

        if (!resultado.ok) {
            return {
                ok: false,
                fuente: 'SRI_DEUDAS',
                consultado: true,
                identificacion: idLimpia,
                tiene_deudas: false,
                deuda_firme: 0,
                suspendidas: 0,
                cantidad: 0,
                listado: [],
                error: `Fallo en paso ${resultado.paso} (HTTP ${resultado.status})`,
                debug: resultado.raw
            };
        }

        const r = resultado.resumen;
        const deudaFirme = Number(r.deudaFirme || 0);
        const suspendidas = Number(r.suspendidas || 0);
        const detalleProcesado = procesarDetalleDeudas(resultado.detalle);

        return {
            ok: true,
            fuente: 'SRI_DEUDAS',
            consultado: true,
            identificacion: idLimpia,
            codigo_persona: r.codigoPersonaDeudor ? String(r.codigoPersonaDeudor) : null,
            ruc: detalleProcesado.ruc || r.numeroRuc || null,
            razon_social: detalleProcesado.razon_social || r.razonSocial || null,
            provincia: detalleProcesado.provincia || null,
            fecha_corte: r.fechaCorte || null,
            tiene_deudas: deudaFirme > 0 || suspendidas > 0,
            deuda_firme: Number(deudaFirme.toFixed(2)),
            suspendidas: Number(suspendidas.toFixed(2)),
            cantidad: detalleProcesado.listado.length,
            total_monto_original: detalleProcesado.total_monto_original,
            total_saldo_deuda: detalleProcesado.total_saldo_deuda,
            total_saldo_impuesto: detalleProcesado.total_saldo_impuesto,
            total_saldo_interes: detalleProcesado.total_saldo_interes,
            total_saldo_multa: detalleProcesado.total_saldo_multa,
            total_saldo_recargo: detalleProcesado.total_saldo_recargo,
            listado: detalleProcesado.listado
        };
    } catch (e) {
        return {
            ok: false,
            fuente: 'SRI_DEUDAS',
            consultado: true,
            identificacion: idLimpia,
            tiene_deudas: false,
            deuda_firme: 0,
            suspendidas: 0,
            cantidad: 0,
            listado: [],
            error: e.message
        };
    } finally {
        await page.close().catch(() => {});
    }
}

// Ejecución directa: node ./scripts/auditoria/sri_deudas.cjs 1802943751
if (require.main === module) {
    const idRaw = (process.argv[2] || '').replace(/\D/g, '');
    const archivoSalida = process.argv[3] || '';

    if (!idRaw) {
        console.log(JSON.stringify({ ok: false, error: 'Uso: node ./scripts/auditoria/sri_deudas.cjs <CEDULA_O_RUC>' }));
        process.exit(1);
    }

    (async () => {
        let browser;
        try {
            browser = await puppeteer.launch({
                headless: 'new',
                executablePath: obtenerRutaNavegadorWindows(),
                args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-gpu', '--disable-blink-features=AutomationControlled']
            });
            const res = await consultarSriDeudas(browser, idRaw);
            const salida = JSON.stringify(res, null, 2);
            if (archivoSalida) fs.writeFileSync(archivoSalida, salida, 'utf8');
            else process.stdout.write(salida + '\n');
        } catch (err) {
            const salida = JSON.stringify({ ok: false, error: err.message });
            if (archivoSalida) fs.writeFileSync(archivoSalida, salida, 'utf8');
            else process.stdout.write(salida + '\n');
        } finally {
            if (browser) await browser.close().catch(() => {});
        }
    })();
}

module.exports = { consultarSriDeudas };