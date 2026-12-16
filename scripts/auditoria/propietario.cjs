const {
    DEFAULT_UA,
    describirErrorRed,
    fetchConProxyOpcional,
    abrirPaginaAislada
} = require('./proxy_helper.cjs');

const URL_PRIVYNOTE = 'https://app3902.privynote.net/api/v1/transit/vehicle-owner';
const esperar = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

// Consulta de propietario actual vía Privynote (HTTP directo con reintentos + fallback Puppeteer aislado)
async function consultarPropietario(placaBuscada, browser = null) {
    let errorDirecto = null;
    let ultimoStatus = null;

    // 1. Intento HTTP directo con 2 reintentos ante 500/502/503 (usando AUDITORIA_PROXY_URL si está configurada)
    const maxIntentos = 3;
    for (let intento = 1; intento <= maxIntentos; intento++) {
        try {
            const res = await fetchConProxyOpcional(URL_PRIVYNOTE, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json, text/plain, */*',
                    'Accept-Language': 'es-EC,es;q=0.9',
                    'Content-Type': 'application/json',
                    'Origin': 'https://consultasecuador.com',
                    'Referer': 'https://consultasecuador.com/',
                    'User-Agent': DEFAULT_UA
                },
                body: JSON.stringify({ placa: placaBuscada }),
                timeoutMs: 15000
            });

            ultimoStatus = res.status;

            if (res.ok) {
                const json = await res.json();
                const nombre = String(json?.data?.name || json?.name || '').trim();
                return { ok: true, nombre, motivo: null, error: null };
            }

            if (res.status === 404) {
                errorDirecto = 'Placa no encontrada en el padrón oficial (HTTP 404).';
                break;
            }

            if ([500, 502, 503].includes(res.status)) {
                errorDirecto = `Placa no encontrada o servicio temporalmente no disponible (HTTP ${res.status}).`;
                if (intento < maxIntentos) {
                    await esperar(1200);
                    continue;
                }
            } else {
                errorDirecto = `Privynote rechazó la consulta (HTTP ${res.status}).`;
                break;
            }
        } catch (e) {
            errorDirecto = describirErrorRed(e, 'Propietario (Privynote)');
            if (intento < maxIntentos) {
                await esperar(1200);
                continue;
            }
        }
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

    const mensajeFinal = errorDirecto || (ultimoStatus
        ? `Placa no encontrada o servicio temporalmente no disponible (HTTP ${ultimoStatus}).`
        : 'No se pudo consultar el propietario del vehículo.');

    return {
        ok: false,
        nombre: '',
        motivo: mensajeFinal,
        error: mensajeFinal
    };
}

module.exports = {
    consultarPropietario
};

if (require.main === module) {
    const placa = String(process.argv[2] || '').trim().toUpperCase();
    if (!placa) {
        process.stdout.write(JSON.stringify({ ok: false, nombre: '', error: 'Debe proporcionar una placa.' }));
        process.exit(1);
    }

    consultarPropietario(placa, null)
        .then((resultado) => {
            process.stdout.write(JSON.stringify(resultado));
            process.exit(0);
        })
        .catch((err) => {
            process.stdout.write(JSON.stringify({
                ok: false,
                nombre: '',
                error: err?.message || 'Error inesperado al consultar propietario.'
            }));
            process.exit(1);
        });
}
