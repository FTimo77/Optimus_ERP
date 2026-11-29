'use strict';

/**
 * Puente HTTP local de auditoría vehicular para Optimus ERP.
 *
 * Permite ejecutar auditoria_completa.cjs y consultar_axis.cjs desde una PC en Ecuador
 * (con IP residencial ecuatoriana) y exponerlo de forma segura a Render mediante
 * Cloudflare Tunnel (cloudflared) autenticado con Bearer token.
 */

const http = require('http');
const { spawn } = require('child_process');
const crypto = require('crypto');
const fs = require('fs');
const os = require('os');
const path = require('path');

function cargarDotEnv(rutaEnv) {
    if (!fs.existsSync(rutaEnv)) {
        return;
    }

    const lineas = fs.readFileSync(rutaEnv, 'utf8').split(/\r?\n/);
    for (const linea of lineas) {
        const trimmed = linea.trim();
        if (!trimmed || trimmed.startsWith('#')) {
            continue;
        }
        const eqIdx = trimmed.indexOf('=');
        if (eqIdx <= 0) {
            continue;
        }
        const clave = trimmed.slice(0, eqIdx).trim();
        let valor = trimmed.slice(eqIdx + 1).trim();
        if (
            (valor.startsWith('"') && valor.endsWith('"')) ||
            (valor.startsWith("'") && valor.endsWith("'"))
        ) {
            valor = valor.slice(1, -1);
        }
        if (process.env[clave] === undefined || process.env[clave] === '') {
            process.env[clave] = valor;
        }
    }
}

cargarDotEnv(path.join(__dirname, '.env'));

const HOST = process.env.AUDITORIA_BRIDGE_HOST || '127.0.0.1';
const PORT = Number.parseInt(process.env.AUDITORIA_BRIDGE_PORT || '3838', 10) || 3838;
const TOKEN = (process.env.AUDITORIA_REMOTE_TOKEN || '').trim();
const MAX_CONCURRENT = Math.max(1, Number.parseInt(process.env.AUDITORIA_BRIDGE_MAX_CONCURRENT || '2', 10) || 2);

if (!TOKEN) {
    console.error('[puente-auditoria] ERROR: Debes definir AUDITORIA_REMOTE_TOKEN en .env o en las variables de entorno.');
    process.exit(1);
}

const TOKEN_BUF = Buffer.from(TOKEN, 'utf8');

function verificarToken(authHeader) {
    if (typeof authHeader !== 'string' || !authHeader.startsWith('Bearer ')) {
        return false;
    }
    const recibido = Buffer.from(authHeader.slice(7).trim(), 'utf8');
    if (recibido.length !== TOKEN_BUF.length) {
        return false;
    }
    return crypto.timingSafeEqual(recibido, TOKEN_BUF);
}

function responderJson(res, statusCode, payload) {
    const body = JSON.stringify(payload);
    res.writeHead(statusCode, {
        'Content-Type': 'application/json; charset=utf-8',
        'Content-Length': Buffer.byteLength(body),
        'X-Content-Type-Options': 'nosniff',
    });
    res.end(body);
}

function leerBodyJson(req, maxBytes = 16 * 1024) {
    return new Promise((resolve, reject) => {
        const chunks = [];
        let total = 0;

        req.on('data', (chunk) => {
            total += chunk.length;
            if (total > maxBytes) {
                reject(new Error('PAYLOAD_TOO_LARGE'));
                req.destroy();
                return;
            }
            chunks.push(chunk);
        });

        req.on('end', () => {
            const raw = Buffer.concat(chunks).toString('utf8').trim();
            if (!raw) {
                resolve({});
                return;
            }
            try {
                const parsed = JSON.parse(raw);
                resolve(parsed && typeof parsed === 'object' ? parsed : {});
            } catch {
                reject(new Error('INVALID_JSON'));
            }
        });

        req.on('error', reject);
    });
}

function normalizarPlaca(raw) {
    if (typeof raw !== 'string') {
        return '';
    }
    const limpia = raw.toUpperCase().replace(/[^A-Z0-9]/g, '');
    if (!/^[A-Z0-9]{5,10}$/.test(limpia)) {
        return '';
    }
    return limpia;
}

function normalizarCedula(raw) {
    if (typeof raw !== 'string' && typeof raw !== 'number') {
        return '';
    }
    const limpia = String(raw).replace(/[^0-9]/g, '').slice(0, 13);
    return limpia;
}

// Cola simple FIFO para limitar instancias simultáneas de Chromium en la PC de la oficina
let activos = 0;
const cola = [];

function encolarTarea(fn) {
    return new Promise((resolve, reject) => {
        const ejecutar = () => {
            activos++;
            Promise.resolve()
                .then(fn)
                .then(resolve, reject)
                .finally(() => {
                    activos--;
                    if (cola.length > 0) {
                        const siguiente = cola.shift();
                        siguiente();
                    }
                });
        };

        if (activos < MAX_CONCURRENT) {
            ejecutar();
        } else {
            cola.push(ejecutar);
        }
    });
}

function ejecutarScript(scriptName, args, timeoutMs) {
    return new Promise((resolve, reject) => {
        const scriptPath = path.join(__dirname, scriptName);
        if (!fs.existsSync(scriptPath)) {
            reject(new Error(`Script no encontrado: ${scriptName}`));
            return;
        }

        const tempFile = path.join(
            os.tmpdir(),
            `optimus_bridge_${crypto.randomBytes(12).toString('hex')}.json`
        );

        const spawnArgs = [scriptPath, args[0], tempFile];
        if (args[1] !== undefined) {
            spawnArgs.push(args[1]);
        }

        const child = spawn(process.execPath, spawnArgs, {
            cwd: __dirname,
            env: process.env,
            stdio: ['ignore', 'pipe', 'pipe'],
            windowsHide: true,
        });

        let stderr = '';
        let stdout = '';
        let timedOut = false;

        const timer = setTimeout(() => {
            timedOut = true;
            try {
                child.kill('SIGTERM');
            } catch {
                // ignore
            }
        }, timeoutMs);

        child.stdout.on('data', (d) => {
            if (stdout.length < 4000) {
                stdout += d.toString('utf8');
            }
        });

        child.stderr.on('data', (d) => {
            if (stderr.length < 4000) {
                stderr += d.toString('utf8');
            }
        });

        child.on('error', (err) => {
            clearTimeout(timer);
            try {
                if (fs.existsSync(tempFile)) fs.unlinkSync(tempFile);
            } catch {
                // ignore
            }
            reject(err);
        });

        child.on('close', (code) => {
            clearTimeout(timer);
            let contenido = null;
            try {
                if (fs.existsSync(tempFile)) {
                    contenido = fs.readFileSync(tempFile, 'utf8');
                    fs.unlinkSync(tempFile);
                }
            } catch {
                // ignore
            }

            if (timedOut) {
                reject(new Error(`Tiempo agotado (${Math.round(timeoutMs / 1000)}s) ejecutando ${scriptName}`));
                return;
            }

            if (!contenido) {
                reject(new Error(`${scriptName} terminó (código ${code}) sin generar archivo de salida.`));
                return;
            }

            try {
                const parsed = JSON.parse(contenido);
                resolve({ code, data: parsed });
            } catch {
                reject(new Error(`${scriptName} generó un JSON inválido.`));
            }
        });
    });
}

const server = http.createServer(async (req, res) => {
    const url = new URL(req.url || '/', `http://${req.headers.host || 'localhost'}`);

    if (req.method === 'GET' && url.pathname === '/health') {
        responderJson(res, 200, {
            ok: true,
            service: 'optimus-auditoria-bridge',
            activos,
            en_cola: cola.length,
            timestamp: new Date().toISOString(),
        });
        return;
    }

    if (req.method !== 'POST' || (url.pathname !== '/auditoria' && url.pathname !== '/axis')) {
        responderJson(res, 404, { ok: false, error: 'Ruta no encontrada.' });
        return;
    }

    if (!verificarToken(req.headers.authorization)) {
        responderJson(res, 401, { ok: false, error: 'No autorizado.' });
        return;
    }

    let body;
    try {
        body = await leerBodyJson(req);
    } catch (err) {
        const status = err.message === 'PAYLOAD_TOO_LARGE' ? 413 : 400;
        responderJson(res, status, { ok: false, error: 'Cuerpo JSON inválido.' });
        return;
    }

    const placa = normalizarPlaca(body.placa);
    if (!placa) {
        responderJson(res, 422, { ok: false, error: 'Placa inválida.' });
        return;
    }

    const inicio = Date.now();
    if (url.pathname === '/auditoria') {
        const cedula = normalizarCedula(body.cedula || '');
        const script = fs.existsSync(path.join(__dirname, 'auditoria_completa.cjs'))
            ? 'auditoria_completa.cjs'
            : 'consultar_axis.cjs';

        console.log(`[puente-auditoria] Iniciando auditoría completa para placa ${placa}...`);
        try {
            const { data } = await encolarTarea(() => ejecutarScript(script, [placa, cedula], 160000));
            console.log(`[puente-auditoria] Auditoría ${placa} completada en ${((Date.now() - inicio) / 1000).toFixed(1)}s`);
            responderJson(res, 200, data);
        } catch (err) {
            console.error(`[puente-auditoria] Error auditoría ${placa}: ${err.message}`);
            responderJson(res, 502, { ok: false, error: err.message });
        }
        return;
    }

    if (url.pathname === '/axis') {
        console.log(`[puente-auditoria] Iniciando consulta AxisCloud para placa ${placa}...`);
        try {
            const { data } = await encolarTarea(() => ejecutarScript('consultar_axis.cjs', [placa], 80000));
            console.log(`[puente-auditoria] AxisCloud ${placa} completado en ${((Date.now() - inicio) / 1000).toFixed(1)}s`);
            responderJson(res, 200, data);
        } catch (err) {
            console.error(`[puente-auditoria] Error AxisCloud ${placa}: ${err.message}`);
            responderJson(res, 502, { ok: false, error: err.message });
        }
    }
});

server.listen(PORT, HOST, () => {
    console.log(`[puente-auditoria] Activo en http://${HOST}:${PORT} (máx. concurrentes: ${MAX_CONCURRENT})`);
    console.log('[puente-auditoria] Endpoints: GET /health, POST /auditoria, POST /axis');
});
