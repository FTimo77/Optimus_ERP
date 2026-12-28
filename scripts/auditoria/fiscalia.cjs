const {
    DEFAULT_UA,
    describirErrorRed,
    fetchConProxyOpcional,
    abrirPaginaAislada
} = require('./proxy_helper.cjs');

const URL_AJX_FISCALIA = 'https://www.gestiondefiscalias.gob.ec/siaf/sitio/consulta_ndd_ext/AJX_consulta_noticiasdelito.php';
const URL_REDIRECT_FISCALIA = 'https://www.gestiondefiscalias.gob.ec/siaf/sitio/consulta_ndd_ext/redirect.php?data=L3Zhci93d3cvaHRtbC9zaWFmL2luZm9ybWFjaW9uL3dlYi9ub3RpY2lhc2RlbGl0by8uLi8uLi8uLi9zaXRpby9jb25zdWx0YV9uZGRfZXh0L2NvbnN1bHRhX2NpdWRhZGFuYS5waHA%3D';

async function llamarAjaxFiscalia(browser, criterio, valor) {
    let errorDirecto = null;

    // 1. Consulta HTTP directa a AJX_consulta_noticiasdelito.php (con AUDITORIA_PROXY_URL opcional)
    try {
        const res = await fetchConProxyOpcional(URL_AJX_FISCALIA, {
            method: 'POST',
            headers: {
                'Accept': 'application/json, text/javascript, */*; q=0.01',
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                'X-Requested-With': 'XMLHttpRequest',
                'Origin': 'https://www.gestiondefiscalias.gob.ec',
                'Referer': URL_REDIRECT_FISCALIA,
                'User-Agent': DEFAULT_UA
            },
            body: new URLSearchParams({
                tipo: 'buscar_general',
                criterio: String(criterio),
                valor: String(valor)
            }).toString(),
            timeoutMs: 6000
        });

        if (res.ok) {
            const json = await res.json();
            if (json && typeof json === 'object' && !json.error) {
                const cabecera = Array.isArray(json.cabecera)
                    ? json.cabecera
                    : (json.cabecera && typeof json.cabecera === 'object' ? Object.values(json.cabecera) : []);
                return { ok: true, cabecera, error: null };
            }
            errorDirecto = json?.error ? `Fiscalía devolvió error: ${json.error}` : 'Respuesta inválida de Fiscalía';
        } else if (res.status === 403 || res.status === 429) {
            return {
                ok: false,
                cabecera: [],
                error: `Fiscalía bloqueó la consulta directa (HTTP ${res.status} - WAF/geobloqueo)`
            };
        } else {
            errorDirecto = `Fiscalía devolvió HTTP ${res.status}`;
        }
    } catch (e) {
        errorDirecto = describirErrorRed(e, 'Fiscalía');
    }

    // 2. Fallback en contexto aislado de Puppeteer (iframe SIAF de Fiscalía)
    if (!browser) {
        return { ok: false, cabecera: [], error: errorDirecto || 'Sin navegador disponible para fallback de Fiscalía.' };
    }

    let sesion = null;
    try {
        sesion = await abrirPaginaAislada(browser, { usarProxy: true, bloquearCss: true });
        const { page } = sesion;

        const respNav = await page.goto(URL_REDIRECT_FISCALIA, {
            waitUntil: 'domcontentloaded',
            timeout: 10000
        });

        if (respNav && (respNav.status() === 403 || respNav.status() === 429)) {
            return {
                ok: false,
                cabecera: [],
                error: `Portal de Fiscalía bloqueó el acceso desde este servidor (HTTP ${respNav.status}).`
            };
        }

        // Espera dinámica corta a que el documento SIAF esté listo
        await page.waitForFunction(
            () => document.readyState === 'interactive' || document.readyState === 'complete',
            { timeout: 5000 }
        ).catch(() => {});

        const respuesta = await page.evaluate(async (crit, val) => {
            try {
                const controller = new AbortController();
                const timer = setTimeout(() => controller.abort(), 8000);
                const r = await fetch('AJX_consulta_noticiasdelito.php', {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json, text/javascript, */*; q=0.01',
                        'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: new URLSearchParams({
                        tipo: 'buscar_general',
                        criterio: String(crit),
                        valor: String(val)
                    }),
                    signal: controller.signal
                });
                clearTimeout(timer);
                if (!r.ok) {
                    return { __http_error: r.status };
                }
                return await r.json();
            } catch (err) {
                return { __fetch_error: err?.message || 'Error en petición AJAX de Fiscalía' };
            }
        }, criterio, valor);

        if (respuesta?.__http_error) {
            return {
                ok: false,
                cabecera: [],
                error: respuesta.__http_error === 403
                    ? 'Fiscalía bloqueó la consulta AJAX (HTTP 403 - posible geobloqueo).'
                    : `Fiscalía devolvió HTTP ${respuesta.__http_error} en navegador.`
            };
        }

        if (respuesta?.__fetch_error) {
            return {
                ok: false,
                cabecera: [],
                error: errorDirecto || `Fiscalía: ${respuesta.__fetch_error}`
            };
        }

        if (respuesta && typeof respuesta === 'object' && !respuesta.error) {
            const cabecera = Array.isArray(respuesta.cabecera)
                ? respuesta.cabecera
                : (respuesta.cabecera && typeof respuesta.cabecera === 'object' ? Object.values(respuesta.cabecera) : []);
            return { ok: true, cabecera, error: null };
        }

        return {
            ok: false,
            cabecera: [],
            error: respuesta?.error ? `Fiscalía: ${respuesta.error}` : (errorDirecto || 'Respuesta no válida de Fiscalía.')
        };
    } catch (e) {
        return {
            ok: false,
            cabecera: [],
            error: errorDirecto || describirErrorRed(e, 'Fiscalía (Puppeteer)')
        };
    } finally {
        if (sesion) await sesion.cerrar();
    }
}

async function consultarFiscalia(browser, placaBuscada) {
    try {
        // Criterio 5 = Placa en AJX_consulta_noticiasdelito.php
        const res = await llamarAjaxFiscalia(browser, 5, placaBuscada);
        if (!res.ok) {
            return {
                ok: false,
                tiene_denuncias: false,
                cantidad: 0,
                listado: [],
                error: res.error || 'Servicio de Fiscalía no disponible en este momento.'
            };
        }

        const listado = res.cabecera
            .filter(row => row && typeof row === 'object')
            .map(row => ({
                ndd: String(row.ndd || row.ndd1 || 'S/N').trim(),
                noticiaDelito: String(row.ndd || row.ndd1 || 'S/N').trim(),
                fecha: String(row.fecha || '').trim(),
                hora: String(row.hora || '').trim(),
                provincia: String(row.pro_descripcion || '').trim(),
                canton: String(row.ciudad || '').trim(),
                delito: String(row.gen_delito_tipopenal || row.tipoincidente || 'Noticia de delito registrada').trim(),
                descripcion: String(row.gen_delito_tipopenal || row.tipoincidente || 'Noticia de delito registrada').trim(),
                unidad: String(row.unidad || '').trim()
            }));

        return {
            ok: true,
            tiene_denuncias: listado.length > 0,
            cantidad: listado.length,
            listado,
            error: null
        };
    } catch (e) {
        return {
            ok: false,
            tiene_denuncias: false,
            cantidad: 0,
            listado: [],
            error: describirErrorRed(e, 'Fiscalía')
        };
    }
}

async function consultarFiscaliaCedula(browser, cedulaBuscada) {
    const limpia = String(cedulaBuscada || '')
        .replace(/[^0-9]/g, '')
        .replace(/^(\d{10})001$/, '$1');
    if (limpia.length !== 10 && limpia.length !== 13) {
        return {
            ok: false,
            consultado: false,
            cedula: limpia,
            motivo: 'cedula_invalida',
            tiene_denuncias: false,
            cantidad: 0,
            total_procesos_vista: 0,
            procesos_otros_roles: 0,
            listado: [],
            error: 'Cédula no detectada o inválida para consulta en Fiscalía.'
        };
    }

    try {
        // Criterio 2 = Cédula (10 dígitos), Criterio 3 = RUC (13 dígitos)
        const criterio = limpia.length === 13 ? 3 : 2;
        const res = await llamarAjaxFiscalia(browser, criterio, limpia);

        if (!res.ok) {
            const detalle = res.error || 'Servicio de Fiscalía bloqueado o no disponible en este momento.';
            return {
                ok: false,
                consultado: true,
                cedula: limpia,
                motivo: detalle,
                tiene_denuncias: false,
                cantidad: 0,
                total_procesos_vista: 0,
                procesos_otros_roles: 0,
                listado: [],
                error: detalle
            };
        }

        const listadoAlertas = [];
        let totalProcesosVista = 0;

        for (const row of res.cabecera) {
            if (!row || typeof row !== 'object') continue;
            totalProcesosVista++;

            const sujetos = Array.isArray(row.sujetos) ? row.sujetos : [];
            const coincidenciasSujeto = sujetos.filter(
                s => s && typeof s === 'object' && String(s.cedula || '').trim() === limpia
            );

            let rolDetectado = null;
            let nombreDetectado = '';

            for (const s of coincidenciasSujeto) {
                const tipoUpper = String(s.tipo || '').trim().toUpperCase();
                if (tipoUpper.includes('SOSPECHOSO')) {
                    rolDetectado = 'SOSPECHOSO';
                    nombreDetectado = String(s.persona || '').trim();
                    break;
                }
                if (tipoUpper.includes('DENUNCIADO')) {
                    rolDetectado = 'DENUNCIADO';
                    nombreDetectado = String(s.persona || '').trim();
                    break;
                }
            }

            if (rolDetectado) {
                listadoAlertas.push({
                    ndd: String(row.ndd || row.ndd1 || 'S/N').trim(),
                    noticiaDelito: String(row.ndd || row.ndd1 || 'S/N').trim(),
                    fecha: String(row.fecha || '').trim(),
                    provincia: String(row.pro_descripcion || '').trim(),
                    canton: String(row.ciudad || '').trim(),
                    delito: String(row.gen_delito_tipopenal || row.tipoincidente || 'Investigación fiscal registrada').trim(),
                    descripcion: String(row.gen_delito_tipopenal || row.tipoincidente || 'Investigación fiscal registrada').trim(),
                    rol: rolDetectado,
                    nombre_sujeto: nombreDetectado
                });
            }
        }

        return {
            ok: true,
            consultado: true,
            cedula: limpia,
            tiene_denuncias: listadoAlertas.length > 0,
            cantidad: listadoAlertas.length,
            total_procesos_vista: totalProcesosVista,
            procesos_otros_roles: Math.max(0, totalProcesosVista - listadoAlertas.length),
            listado: listadoAlertas,
            error: null
        };
    } catch (e) {
        const detalle = describirErrorRed(e, 'Fiscalía');
        return {
            ok: false,
            consultado: true,
            cedula: limpia,
            motivo: detalle,
            tiene_denuncias: false,
            cantidad: 0,
            total_procesos_vista: 0,
            procesos_otros_roles: 0,
            listado: [],
            error: detalle
        };
    }
}

module.exports = {
    consultarFiscalia,
    consultarFiscaliaCedula
};
