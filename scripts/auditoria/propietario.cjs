const {
    DEFAULT_UA,
    describirErrorRed,
    fetchConProxyOpcional,
    abrirPaginaAislada
} = require('./proxy_helper.cjs');

const URL_PRIVYNOTE = 'https://app3902.privynote.net/api/v1/transit/vehicle-owner';

// Consulta de propietario actual vía Privynote (HTTP directo / proxy opcional + fallback Puppeteer aislado)
async function consultarPropietario(placaBuscada, browser = null) {
    let errorDirecto = null;

    // 1. Intento HTTP directo (usando AUDITORIA_PROXY_URL si está configurada)
    try {
        const res = await fetchConProxyOpcional(URL_PRIVYNOTE, {
            method: 'POST',
            headers: {
                'Accept': 'application/json, text/plain, */*',
                'Content-Type': 'application/json',
                'Origin': 'https://consultasecuador.com',
                'Referer': 'https://consultasecuador.com/',
                'User-Agent': DEFAULT_UA
            },
            body: JSON.stringify({ placa: placaBuscada }),
            timeoutMs: 15000
        });

        if (!res.ok) {
            errorDirecto = `Privynote rechazó la consulta (HTTP ${res.status})`;
        } else {
            const json = await res.json();
            const nombre = String(json?.data?.name || json?.name || '').trim();
            if (nombre) {
                return { ok: true, nombre, error: null };
            }
            return { ok: true, nombre: '', error: null };
        }
    } catch (e) {
        errorDirecto = describirErrorRed(e, 'Propietario (Privynote)');
    }

    // 2. Fallback en pestaña aislada de Puppeteer (evita bloqueos WAF/Cloudflare a fetch de Node)
    if (browser) {
        let sesion = null;
        try {
            sesion = await abrirPaginaAislada(browser, { usarProxy: true });
            const { page } = sesion;

            await page.goto('https://consultasecuador.com/', {
                waitUntil: 'domcontentloaded',
                timeout: 20000
            }).catch(() => {});

            const resultadoNav = await page.evaluate(async (url, placa) => {
                try {
                    const r = await fetch(url, {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json, text/plain, */*',
                            'Content-Type': 'application/json'
                        },
                        body: JSON.stringify({ placa })
                    });
                    if (!r.ok) {
                        return { ok: false, status: r.status, nombre: '' };
                    }
                    const data = await r.json();
                    return {
                        ok: true,
                        status: r.status,
                        nombre: String(data?.data?.name || data?.name || '').trim()
                    };
                } catch (err) {
                    return { ok: false, status: 0, error: err?.message || 'Error fetch navegador', nombre: '' };
                }
            }, URL_PRIVYNOTE, placaBuscada);

            if (resultadoNav.ok) {
                return { ok: true, nombre: resultadoNav.nombre, error: null };
            }

            const detalleFallback = resultadoNav.status
                ? `Privynote bloqueado en navegador (HTTP ${resultadoNav.status})`
                : (resultadoNav.error || 'Fallo en fallback de navegador');

            return {
                ok: false,
                nombre: '',
                error: errorDirecto || detalleFallback
            };
        } catch (e) {
            return {
                ok: false,
                nombre: '',
                error: errorDirecto || describirErrorRed(e, 'Propietario (Puppeteer)')
            };
        } finally {
            if (sesion) await sesion.cerrar();
        }
    }

    return {
        ok: false,
        nombre: '',
        error: errorDirecto || 'No se pudo consultar el propietario del vehículo.'
    };
}

module.exports = {
    consultarPropietario
};
