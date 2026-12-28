const { abrirPaginaAislada, describirErrorRed } = require('./proxy_helper.cjs');

// Consulta de matrícula, rubros pendientes y transferencias de dominio en el SRI (fail-fast)
async function consultarSRI(browser, placaBuscada) {
    let sesion = null;
    try {
        sesion = await abrirPaginaAislada(browser, { usarProxy: false, bloquearCss: true });
        const { page } = sesion;

        const navResp = await page.goto('https://srienlinea.sri.gob.ec/sri-en-linea/SriVehiculosWeb/ConsultaValoresPagarVehiculos/Consultas/consultaRubros', {
            waitUntil: 'domcontentloaded',
            timeout: 10000
        });
        if (navResp && (navResp.status() === 403 || navResp.status() === 429)) {
            return {
                ok: false,
                vehiculo: null,
                rubros: [],
                total_transferencias: 0,
                fechas_transferencias: [],
                error: `SRI bloqueado (HTTP ${navResp.status()})`
            };
        }

        return await page.evaluate(async (p) => {
            const base = 'https://srienlinea.sri.gob.ec/sri-matriculacion-vehicular-recaudacion-servicio-internet/rest';
            const fetchCorto = async (url, ms = 6000) => {
                const c = new AbortController();
                const t = setTimeout(() => c.abort(), ms);
                try {
                    return await fetch(url, { headers: { 'Accept': 'application/json' }, signal: c.signal });
                } finally {
                    clearTimeout(t);
                }
            };

            const rVeh = await fetchCorto(`${base}/BaseVehiculo/obtenerPorNumeroPlacaOPorNumeroCampvOPorNumeroCpn?numeroPlacaCampvCpn=${p}`, 6000);
            if (!rVeh.ok) {
                return { ok: false, vehiculo: null, rubros: [], total_transferencias: 0, fechas_transferencias: [], error: `SRI devolvió HTTP ${rVeh.status}` };
            }
            const vehiculo = await rVeh.json();
            const cod = vehiculo?.codigoVehiculo || vehiculo?.vehiculo?.codigoVehiculo || null;

            const [rubros, pagos] = await Promise.all([
                cod
                    ? fetchCorto(`${base}/ConsultaRubros/obtenerPorCodigoVehiculo?codigoVehiculo=${cod}`, 5500)
                        .then(r => r.text())
                        .then(txt => { try { return txt ? JSON.parse(txt) : []; } catch { return []; } })
                        .catch(() => [])
                    : Promise.resolve([]),
                fetchCorto(`${base}/consultaPagos/obtenerPorPlacaCampvCpn?placaCampvCpn=${p}`, 5500)
                    .then(r => r.text())
                    .then(txt => { try { return (txt ? JSON.parse(txt) : {}).data || []; } catch { return []; } })
                    .catch(() => [])
            ]);

            const transferencias = pagos.filter(item =>
                (item.tipoDeuda || '').toUpperCase().includes('TRANSFERENCIA DE DOMINIO')
            );

            const fechasTransferencias = Array.from(
                new Set(
                    transferencias
                        .map(item => String(item.fechaDePago || item.fechaPago || '').trim())
                        .filter(Boolean)
                )
            ).sort((a, b) => b.localeCompare(a));

            return {
                ok: true,
                vehiculo,
                rubros,
                total_transferencias: transferencias.length,
                fechas_transferencias: fechasTransferencias,
                error: null
            };
        }, placaBuscada);
    } catch (e) {
        return {
            ok: false,
            vehiculo: null,
            rubros: [],
            total_transferencias: 0,
            fechas_transferencias: [],
            error: describirErrorRed(e, 'SRI')
        };
    } finally {
        if (sesion) await sesion.cerrar();
    }
}

module.exports = {
    consultarSRI
};
