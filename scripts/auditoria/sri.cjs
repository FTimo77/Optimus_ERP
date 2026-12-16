const { abrirPaginaAislada, describirErrorRed } = require('./proxy_helper.cjs');

// Consulta de matrícula, rubros pendientes y transferencias de dominio en el SRI
async function consultarSRI(browser, placaBuscada) {
    let sesion = null;
    try {
        sesion = await abrirPaginaAislada(browser, { usarProxy: false });
        const { page } = sesion;

        await page.goto('https://srienlinea.sri.gob.ec/sri-en-linea/SriVehiculosWeb/ConsultaValoresPagarVehiculos/Consultas/consultaRubros', {
            waitUntil: 'domcontentloaded',
            timeout: 25000
        });

        return await page.evaluate(async (p) => {
            const base = 'https://srienlinea.sri.gob.ec/sri-matriculacion-vehicular-recaudacion-servicio-internet/rest';

            const rVeh = await fetch(`${base}/BaseVehiculo/obtenerPorNumeroPlacaOPorNumeroCampvOPorNumeroCpn?numeroPlacaCampvCpn=${p}`, { headers: { 'Accept': 'application/json' } });
            if (!rVeh.ok) {
                return { ok: false, vehiculo: null, rubros: [], total_transferencias: 0, fechas_transferencias: [], error: `SRI devolvió HTTP ${rVeh.status}` };
            }
            const vehiculo = await rVeh.json();
            const cod = vehiculo?.codigoVehiculo || vehiculo?.vehiculo?.codigoVehiculo || null;

            let rubros = [];
            if (cod) {
                const rRub = await fetch(`${base}/ConsultaRubros/obtenerPorCodigoVehiculo?codigoVehiculo=${cod}`, { headers: { 'Accept': 'application/json' } });
                const txt = await rRub.text();
                try { rubros = txt ? JSON.parse(txt) : []; } catch (e) {}
            }

            let pagos = [];
            try {
                const rPagos = await fetch(`${base}/consultaPagos/obtenerPorPlacaCampvCpn?placaCampvCpn=${p}`, { headers: { 'Accept': 'application/json' } });
                const txtPagos = await rPagos.text();
                const jsonPagos = txtPagos ? JSON.parse(txtPagos) : {};
                pagos = jsonPagos.data || [];
            } catch (e) {}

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
