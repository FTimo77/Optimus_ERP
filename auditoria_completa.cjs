const puppeteer = require('puppeteer');
const fs = require('fs');
const path = require('path');

const { consultarPropietario } = require('./scripts/auditoria/propietario.cjs');
const { consultarMultas } = require('./scripts/auditoria/multas.cjs');
const { consultarSRI } = require('./scripts/auditoria/sri.cjs');
const { consultarAxis } = require('./scripts/auditoria/axis.cjs');
const { consultarFiscalia, consultarFiscaliaCedula } = require('./scripts/auditoria/fiscalia.cjs');
const { consultarMultasAMT } = require('./scripts/auditoria/amt.cjs');
const { consultarMultasCTE } = require('./scripts/auditoria/cte.cjs');
const { consultarMultasATM } = require('./scripts/auditoria/atm.cjs');
const { consultarPensionesSUPA } = require('./scripts/auditoria/supa.cjs');
const { consultarCausasJudiciales } = require('./scripts/auditoria/satje.cjs');
const { consultarSriDeudas } = require('./scripts/auditoria/sri_deudas.cjs');

if (process.platform === 'win32') {
    process.env.PUPPETEER_CACHE_DIR = process.env.PUPPETEER_CACHE_DIR || 'C:\\Users\\LENOVO\\.cache\\puppeteer';
}

const rawArgs = process.argv.slice(2);
const sinAutority = rawArgs.includes('--sin-autority');
const positionalArgs = rawArgs.filter((arg) => arg !== '--sin-autority');

const placaRaw = (positionalArgs[0] || '').toUpperCase().replace(/[^A-Z0-9]/g, '');
const arg3Raw = (positionalArgs[1] || '').trim().replace(/^["']+|["']+$/g, '');
const arg4Raw = (positionalArgs[2] || '').trim().replace(/^["']+|["']+$/g, '');

// En PowerShell, pasar "" puede eliminarse como argumento y desplazar la cédula a argv[3]
const arg3EsCedula = arg4Raw === '' && /^\d{10}(\d{3})?$/.test(arg3Raw);
const archivoSalida = arg3EsCedula ? '' : arg3Raw;
const cedula = (arg3EsCedula ? arg3Raw : arg4Raw)
    .replace(/[^0-9]/g, '')
    .replace(/^(\d{10})001$/, '$1');

if (!placaRaw) {
    console.log(JSON.stringify({ status: 'error', message: 'Placa vacía' }));
    process.exit(1);
}

const placa = /^([A-Z]{3})(\d{3})$/.test(placaRaw)
    ? placaRaw.replace(/^([A-Z]{3})(\d{3})$/, '$10$2')
    : placaRaw;

const rutaTokenCache = path.join(__dirname, 'storage', 'app', 'autority_token.txt');

function obtenerRutaNavegador() {
    if (process.platform === 'win32') {
        const rutasWin = [
            'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
            'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
            'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
            'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe'
        ];
        for (const r of rutasWin) {
            if (fs.existsSync(r)) return r;
        }
        return undefined;
    }

    const candidatosLinux = [
        process.env.PUPPETEER_EXECUTABLE_PATH,
        process.env.CHROME_PATH,
        '/usr/bin/chromium',
        '/usr/bin/chromium-browser',
        '/usr/bin/google-chrome'
    ].filter(Boolean);

    for (const r of candidatosLinux) {
        if (fs.existsSync(r)) return r;
    }

    return undefined;
}

function extraerNombrePropietarioDeRespaldo(sri, amt) {
    const vehSri = sri && typeof sri.vehiculo === 'object' && sri.vehiculo ? sri.vehiculo : null;
    const candidatosSri = [
        vehSri?.nombrePropietario,
        vehSri?.razonSocial,
        vehSri?.propietario,
        vehSri?.vehiculo?.nombrePropietario,
        vehSri?.vehiculo?.razonSocial
    ];
    for (const c of candidatosSri) {
        if (typeof c === 'string' && c.trim().length > 2) {
            return { nombre: c.trim(), fuente: 'SRI' };
        }
    }

    if (amt && typeof amt.propietario_detectado === 'string' && amt.propietario_detectado.trim().length > 2) {
        return { nombre: amt.propietario_detectado.trim(), fuente: 'AMT' };
    }

    return null;
}

(async () => {
    let browser;
    try {
        const opcionesBrowser = {
            headless: 'new',
            args: [
                '--no-sandbox',
                '--disable-setuid-sandbox',
                '--disable-dev-shm-usage',
                '--disable-gpu',
                '--disable-blink-features=AutomationControlled'
            ]
        };

        const exe = obtenerRutaNavegador();
        if (exe) opcionesBrowser.executablePath = exe;

        browser = await puppeteer.launch(opcionesBrowser);

        const PRESUPUESTO_GLOBAL_MS = 22000;

        const capturarFallo = (fuente, defecto = {}) => (err) => ({
            ok: false,
            fuente,
            ...defecto,
            error: err?.message || `Error inesperado al consultar ${fuente}`
        });

        const conTimeout = (promesa, ms, fallback) => {
            let timer;
            const timeoutPromise = new Promise((resolve) => {
                timer = setTimeout(() => resolve({
                    ok: false,
                    timeout: true,
                    error: 'Tiempo de espera agotado',
                    ...fallback
                }), ms);
            });
            return Promise.race([
                Promise.resolve(promesa).finally(() => clearTimeout(timer)),
                timeoutPromise
            ]);
        };

        // Resultados inicializados con fallback de timeout para devolución inmediata al cumplirse el presupuesto global
        const resultados = {
            propietario: { ok: false, timeout: true, nombre: '', error: 'Tiempo de espera agotado' },
            multas: sinAutority
                ? { status: 'pending', data: [] }
                : { status: 'error', ok: false, timeout: true, data: [], error: 'Tiempo de espera agotado' },
            sri: { ok: false, timeout: true, vehiculo: null, rubros: [], total_transferencias: 0, fechas_transferencias: [], error: 'Tiempo de espera agotado' },
            axis: { ok: false, timeout: true, error_script: 'Tiempo de espera agotado' },
            cte: { ok: false, timeout: true, fuente: 'CTE', placa, tiene_multas: false, cantidad: 0, total: 0, listado: [], error: 'Tiempo de espera agotado' },
            fiscalia: { ok: false, timeout: true, fuente: 'Fiscalía', tiene_denuncias: false, cantidad: 0, listado: [], error: 'Tiempo de espera agotado' },
            fiscalia_cedula: { ok: false, timeout: true, fuente: 'Fiscalía Cédula', consultado: false, cedula, tiene_denuncias: false, cantidad: 0, total_procesos_vista: 0, procesos_otros_roles: 0, listado: [], error: 'Tiempo de espera agotado' },
            amt: { ok: false, timeout: true, fuente: 'AMT', placa, tiene_multas: false, cantidad: 0, total: 0, listado: [], error: 'Tiempo de espera agotado' },
            atm: { ok: false, timeout: true, fuente: 'ATM', placa, tiene_multas: false, cantidad: 0, total: 0, listado: [], error: 'Tiempo de espera agotado' },
            supa: { ok: false, timeout: true, fuente: 'SUPA', consultado: false, cedula, tiene_pensiones: false, tiene_alerta: false, pagos_pendientes: 0, saldo_pendiente: 0, cantidad: 0, listado: [], error: 'Tiempo de espera agotado' },
            satje: { ok: false, timeout: true, fuente: 'SATJE', consultado: false, cedula, tiene_causas: false, cantidad_demandado: 0, cantidad_actor: 0, cantidad: 0, listado: [], error: 'Tiempo de espera agotado' },
            sri_deudas: { ok: false, timeout: true, fuente: 'SRI_DEUDAS', consultado: false, identificacion: cedula, tiene_deudas: false, deuda_firme: 0, suspendidas: 0, cantidad: 0, listado: [], error: 'Tiempo de espera agotado' }
        };

        // Cola serie 1: CTE -> AxisCloud (mismo host servicios.axiscloud.ec con límite de sesiones)
        const colaCteYAxis = async () => {
            resultados.cte = await conTimeout(
                consultarMultasCTE(browser, placa)
                    .catch(capturarFallo('CTE', { placa, tiene_multas: false, cantidad: 0, total: 0, listado: [] })),
                11000,
                { fuente: 'CTE', placa, tiene_multas: false, cantidad: 0, total: 0, listado: [] }
            );
            resultados.axis = await conTimeout(
                consultarAxis(browser, placa)
                    .catch(err => ({ error_script: err?.message || 'Error en AxisCloud' })),
                10000,
                { error_script: 'Tiempo de espera agotado en AxisCloud' }
            );
        };

        // Cola serie 2: Fiscalía Placa -> Fiscalía Cédula (evitar rate-limit/WAF del SIAF)
        const colaFiscalia = async () => {
            resultados.fiscalia = await conTimeout(
                consultarFiscalia(browser, placa)
                    .catch(capturarFallo('Fiscalía', { tiene_denuncias: false, cantidad: 0, listado: [] })),
                9500,
                { fuente: 'Fiscalía', tiene_denuncias: false, cantidad: 0, listado: [] }
            );
            resultados.fiscalia_cedula = await conTimeout(
                consultarFiscaliaCedula(browser, cedula)
                    .catch(capturarFallo('Fiscalía Cédula', { consultado: false, cedula, tiene_denuncias: false, cantidad: 0, total_procesos_vista: 0, procesos_otros_roles: 0, listado: [] })),
                9500,
                { fuente: 'Fiscalía Cédula', consultado: false, cedula, tiene_denuncias: false, cantidad: 0, total_procesos_vista: 0, procesos_otros_roles: 0, listado: [] }
            );
        };

        // Cola serie 3: SATJE -> SUPA (mismo dominio funcionjudicial.gob.ec)
        const colaFuncionJudicial = async () => {
            resultados.satje = await conTimeout(
                consultarCausasJudiciales(cedula)
                    .catch(capturarFallo('SATJE', { consultado: false, cedula, tiene_causas: false, cantidad_demandado: 0, cantidad_actor: 0, cantidad: 0, listado: [] })),
                7500,
                { fuente: 'SATJE', consultado: false, cedula, tiene_causas: false, cantidad_demandado: 0, cantidad_actor: 0, cantidad: 0, listado: [] }
            );
            resultados.supa = await conTimeout(
                consultarPensionesSUPA(cedula)
                    .catch(capturarFallo('SUPA', { consultado: false, cedula, tiene_pensiones: false, tiene_alerta: false, pagos_pendientes: 0, saldo_pendiente: 0, cantidad: 0, listado: [] })),
                7500,
                { fuente: 'SUPA', consultado: false, cedula, tiene_pensiones: false, tiene_alerta: false, pagos_pendientes: 0, saldo_pendiente: 0, cantidad: 0, listado: [] }
            );
        };

        const tareas = [
            conTimeout(
                consultarPropietario(placa, browser).catch(capturarFallo('Propietario', { nombre: '' })),
                9000,
                { nombre: '' }
            ).then((r) => { resultados.propietario = r; }),
            ...(sinAutority
                ? []
                : [
                    conTimeout(
                        consultarMultas(browser, placa, rutaTokenCache).catch(err => ({ status: 'error', data: [], error: err?.message || 'Error en Autority' })),
                        12000,
                        { status: 'error', data: [] }
                    ).then((r) => { resultados.multas = r; })
                ]),
            conTimeout(
                consultarSRI(browser, placa).catch(capturarFallo('SRI', { vehiculo: null, rubros: [], total_transferencias: 0, fechas_transferencias: [] })),
                13000,
                { vehiculo: null, rubros: [], total_transferencias: 0, fechas_transferencias: [] }
            ).then((r) => { resultados.sri = r; }),
            colaCteYAxis(),
            colaFiscalia(),
            colaFuncionJudicial(),
            conTimeout(
                consultarMultasAMT(placa).catch(capturarFallo('AMT', { placa, tiene_multas: false, cantidad: 0, total: 0, listado: [] })),
                7000,
                { fuente: 'AMT', placa, tiene_multas: false, cantidad: 0, total: 0, listado: [] }
            ).then((r) => { resultados.amt = r; }),
            conTimeout(
                consultarMultasATM(placa).catch(capturarFallo('ATM', { placa, tiene_multas: false, cantidad: 0, total: 0, listado: [] })),
                7000,
                { fuente: 'ATM', placa, tiene_multas: false, cantidad: 0, total: 0, listado: [] }
            ).then((r) => { resultados.atm = r; }),
            conTimeout(
                consultarSriDeudas(browser, cedula).catch(capturarFallo('SRI_DEUDAS', { consultado: false, identificacion: cedula, tiene_deudas: false, deuda_firme: 0, suspendidas: 0, cantidad: 0, listado: [] })),
                14000,
                { fuente: 'SRI_DEUDAS', consultado: false, identificacion: cedula, tiene_deudas: false, deuda_firme: 0, suspendidas: 0, cantidad: 0, listado: [] }
            ).then((r) => { resultados.sri_deudas = r; })
        ];

        let timerGlobal;
        await Promise.race([
            Promise.allSettled(tareas).finally(() => clearTimeout(timerGlobal)),
            new Promise((resolve) => {
                timerGlobal = setTimeout(resolve, PRESUPUESTO_GLOBAL_MS);
            })
        ]);

        const {
            propietario: propietarioRaw,
            multas,
            sri,
            axis,
            cte,
            fiscalia,
            fiscalia_cedula,
            amt,
            atm,
            supa,
            satje,
            sri_deudas
        } = resultados;

        // Respaldo secundario de propietario usando SRI o AMT si Privynote falló o devolvió vacío
        let propietario = {
            ok: Boolean(propietarioRaw?.ok),
            nombre: String(propietarioRaw?.nombre || '').trim(),
            error: propietarioRaw?.ok ? null : (propietarioRaw?.error || null)
        };

        if (!propietario.ok || !propietario.nombre) {
            const respaldo = extraerNombrePropietarioDeRespaldo(sri, amt);
            if (respaldo) {
                propietario = {
                    ok: true,
                    nombre: respaldo.nombre,
                    fuente_respaldo: respaldo.fuente,
                    error: null
                };
            }
        }

        const paquete = JSON.stringify({
            status: 'success',
            placa,
            cedula,
            propietario,
            multas,
            sri,
            axis,
            fiscalia,
            fiscalia_cedula,
            amt,
            cte,
            atm,
            supa,
            satje,
            sri_deudas
        }, null, 2);

        if (archivoSalida) fs.writeFileSync(archivoSalida, paquete, 'utf8');
        else console.log(paquete);
    } catch (error) {
        const err = JSON.stringify({ status: 'error', message: error.message });
        if (archivoSalida) fs.writeFileSync(archivoSalida, err, 'utf8');
        else console.log(err);
    } finally {
        if (browser) {
            await Promise.race([
                browser.close().catch(() => {}),
                new Promise((resolve) => setTimeout(resolve, 1500))
            ]);
        }
        process.exit(0);
    }
})();
