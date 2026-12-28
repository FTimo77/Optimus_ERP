const http = require('http');
const https = require('https');
const tls = require('tls');

const DEFAULT_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

/**
 * Lee y valida AUDITORIA_PROXY_URL (ej. http://usuario:password@host:puerto).
 * Devuelve null si no está configurada o es inválida.
 */
function obtenerConfigProxy() {
    const raw = String(process.env.AUDITORIA_PROXY_URL || '').trim();
    if (!raw) return null;

    try {
        const parsed = new URL(raw);
        if (!parsed.hostname) return null;
        const protocol = parsed.protocol === 'https:' ? 'https:' : 'http:';
        const port = Number(parsed.port) || (protocol === 'https:' ? 443 : 80);

        return {
            raw,
            protocol,
            hostname: parsed.hostname,
            port,
            server: `${protocol}//${parsed.hostname}:${port}`,
            username: parsed.username ? decodeURIComponent(parsed.username) : '',
            password: parsed.password ? decodeURIComponent(parsed.password) : ''
        };
    } catch (_) {
        return null;
    }
}

/**
 * Describe errores de red/HTTP/Chromium en un mensaje claro para diagnóstico en Laravel/Vue.
 */
function describirErrorRed(err, contexto = 'Servicio') {
    if (!err) return `${contexto}: error desconocido`;
    const cause = typeof err === 'object' ? err.cause : null;
    const code = (cause && cause.code) || err.code || '';
    const msg = (cause && cause.message) || err.message || String(err);

    if (/ERR_CONNECTION_TIMED_OUT|UND_ERR_CONNECT_TIMEOUT|ETIMEDOUT|TimeoutError|timed?\s*out/i.test(`${code} ${msg}`)) {
        return `${contexto}: tiempo de conexión agotado (posible geobloqueo o portal lento). [${code || 'TIMEOUT'}]`;
    }
    if (/ERR_TUNNEL_CONNECTION_FAILED|ECONNREFUSED|ECONNRESET/i.test(`${code} ${msg}`)) {
        return `${contexto}: conexión rechazada o cerrada por el servidor remoto/proxy. [${code || 'CONN_ERROR'}]`;
    }
    if (/403|Forbidden/i.test(msg)) {
        return `${contexto}: acceso bloqueado por WAF/geobloqueo (HTTP 403).`;
    }

    return code ? `${contexto}: ${msg} [${code}]` : `${contexto}: ${msg}`;
}

/**
 * Ejecuta una petición HTTP/HTTPS usando fetch() nativo o túnel CONNECT si AUDITORIA_PROXY_URL está definida.
 * Retorna una interfaz compatible con Response ({ ok, status, statusText, text(), json() }).
 */
async function fetchConProxyOpcional(urlStr, options = {}) {
    const timeoutMs = Number(options.timeoutMs || 15000);
    const usarProxy = options.usarProxy !== false;
    const proxy = usarProxy ? obtenerConfigProxy() : null;

    if (!proxy) {
        const { timeoutMs: _t, usarProxy: _p, ...fetchOpts } = options;
        return fetch(urlStr, {
            ...fetchOpts,
            signal: fetchOpts.signal || AbortSignal.timeout(timeoutMs)
        });
    }

    const target = new URL(urlStr);
    const method = (options.method || 'GET').toUpperCase();
    const headers = { ...(options.headers || {}) };
    const bodyStr = options.body !== undefined && options.body !== null
        ? (typeof options.body === 'string' ? options.body : String(options.body))
        : null;

    if (bodyStr !== null && !Object.keys(headers).some(k => k.toLowerCase() === 'content-length')) {
        headers['Content-Length'] = Buffer.byteLength(bodyStr);
    }

    const proxyAuth = proxy.username
        ? 'Basic ' + Buffer.from(`${proxy.username}:${proxy.password}`).toString('base64')
        : null;

    return new Promise((resolve, reject) => {
        let finalizado = false;
        const done = (fn, val) => {
            if (finalizado) return;
            finalizado = true;
            clearTimeout(timer);
            fn(val);
        };

        const timer = setTimeout(() => {
            const err = new Error(`Tiempo de espera agotado (${timeoutMs}ms) vía proxy`);
            err.code = 'ETIMEDOUT';
            done(reject, err);
        }, timeoutMs);

        if (target.protocol === 'https:') {
            const targetPort = Number(target.port) || 443;
            const connectHeaders = { Host: `${target.hostname}:${targetPort}` };
            if (proxyAuth) connectHeaders['Proxy-Authorization'] = proxyAuth;

            const connectReq = http.request({
                host: proxy.hostname,
                port: proxy.port,
                method: 'CONNECT',
                path: `${target.hostname}:${targetPort}`,
                headers: connectHeaders
            });

            connectReq.on('connect', (proxyRes, socket) => {
                if (proxyRes.statusCode !== 200) {
                    socket.destroy();
                    return done(reject, new Error(`Proxy CONNECT falló con HTTP ${proxyRes.statusCode}`));
                }

                const tlsSocket = tls.connect({
                    socket,
                    servername: target.hostname
                });

                const req = https.request({
                    hostname: target.hostname,
                    port: targetPort,
                    path: target.pathname + target.search,
                    method,
                    headers,
                    createConnection: () => tlsSocket
                }, (res) => {
                    const chunks = [];
                    res.on('data', chunk => chunks.push(chunk));
                    res.on('end', () => {
                        const rawText = Buffer.concat(chunks).toString('utf8');
                        const status = res.statusCode || 0;
                        done(resolve, {
                            ok: status >= 200 && status < 300,
                            status,
                            statusText: res.statusMessage || '',
                            text: async () => rawText,
                            json: async () => JSON.parse(rawText)
                        });
                    });
                });

                req.on('error', err => done(reject, err));
                if (bodyStr !== null) req.write(bodyStr);
                req.end();
            });

            connectReq.on('error', err => done(reject, err));
            connectReq.end();
        } else {
            const reqHeaders = { ...headers, Host: target.host };
            if (proxyAuth) reqHeaders['Proxy-Authorization'] = proxyAuth;

            const req = http.request({
                host: proxy.hostname,
                port: proxy.port,
                method,
                path: target.href,
                headers: reqHeaders
            }, (res) => {
                const chunks = [];
                res.on('data', chunk => chunks.push(chunk));
                res.on('end', () => {
                    const rawText = Buffer.concat(chunks).toString('utf8');
                    const status = res.statusCode || 0;
                    done(resolve, {
                        ok: status >= 200 && status < 300,
                        status,
                        statusText: res.statusMessage || '',
                        text: async () => rawText,
                        json: async () => JSON.parse(rawText)
                    });
                });
            });

            req.on('error', err => done(reject, err));
            if (bodyStr !== null) req.write(bodyStr);
            req.end();
        }
    });
}

/**
 * Intercepta y aborta recursos pesados (imágenes, fuentes, media y opcionalmente CSS)
 * para acelerar drásticamente las cargas en Puppeteer sin afectar script/xhr/fetch.
 */
async function bloquearRecursosPesados(page, { bloquearCss = false } = {}) {
    if (!page || page.isClosed()) return;
    try {
        await page.setRequestInterception(true);
        const bloqueados = new Set(['image', 'font', 'media']);
        if (bloquearCss) {
            bloqueados.add('stylesheet');
        }
        page.on('request', (req) => {
            try {
                if (req.isInterceptResolutionHandled && req.isInterceptResolutionHandled()) return;
                if (bloqueados.has(req.resourceType())) {
                    req.abort().catch(() => {});
                } else {
                    req.continue().catch(() => {});
                }
            } catch (_) {}
        });
    } catch (_) {}
}

/**
 * Abre una pestaña dentro de un BrowserContext aislado para evitar fugas de RAM en Docker
 * y aplicar AUDITORIA_PROXY_URL selectivamente cuando esté configurada.
 */
async function abrirPaginaAislada(browser, { usarProxy = true, bloquearCss = false } = {}) {
    const proxy = usarProxy ? obtenerConfigProxy() : null;

    let context = null;
    let page = null;

    // Solo crear un BrowserContext extra cuando hay proxy configurado para no consumir RAM/CPU adicional en Docker
    if (proxy && typeof browser.createBrowserContext === 'function') {
        context = await browser.createBrowserContext({ proxyServer: proxy.server });
        page = await context.newPage();
    } else {
        page = await browser.newPage();
    }

    if (proxy && proxy.username) {
        await page.authenticate({
            username: proxy.username,
            password: proxy.password
        });
    }

    await page.setUserAgent(DEFAULT_UA);
    await bloquearRecursosPesados(page, { bloquearCss });

    const cerrar = async () => {
        if (page) await page.close().catch(() => {});
        if (context) await context.close().catch(() => {});
    };

    return { context, page, cerrar, proxyActivo: Boolean(proxy) };
}

module.exports = {
    DEFAULT_UA,
    obtenerConfigProxy,
    describirErrorRed,
    fetchConProxyOpcional,
    bloquearRecursosPesados,
    abrirPaginaAislada
};
