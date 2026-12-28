const { bloquearRecursosPesados } = require('./proxy_helper.cjs');

// Consulta de ficha técnica en AxisCloud (fail-fast)
async function consultarAxis(browser, placaBuscada) {
    const page = await browser.newPage();
    try {
        await bloquearRecursosPesados(page, { bloquearCss: true });

        let resuelto = false;
        let resolvePromesa;
        let timer;
        const promesa = new Promise((resolve) => {
            resolvePromesa = resolve;
            timer = setTimeout(() => {
                if (!resuelto) {
                    resuelto = true;
                    resolve({ error_script: 'Timeout AxisCloud' });
                }
            }, 12000);
        });

        const finalizar = (valor) => {
            if (!resuelto) {
                resuelto = true;
                clearTimeout(timer);
                resolvePromesa(valor);
            }
        };

        page.on('response', async (res) => {
            if (resuelto) return;
            const status = res.status();
            const url = res.url();
            if (url.includes('axiscloud.ec') && (status === 403 || status === 429)) {
                finalizar({ error_script: `AxisCloud bloqueado (HTTP ${status})` });
                return;
            }
            if (url.includes('datosVehiculo.jsp') && res.request().method() === 'POST') {
                try {
                    const txt = await res.text();
                    if (txt && /sesiones permitidas/i.test(txt)) {
                        finalizar({ error_script: 'AxisCloud: Ha excedido la cantidad de sesiones permitidas.' });
                        return;
                    }
                    if (txt && txt.includes('lsDatosIdentificacion')) {
                        finalizar(JSON.parse(txt.trim()));
                    }
                } catch (e) {}
            }
        });

        const navResp = await page.goto('https://servicios.axiscloud.ec/CRV/?ps_empresa=05', {
            waitUntil: 'domcontentloaded',
            timeout: 10000
        });
        if (navResp && (navResp.status() === 403 || navResp.status() === 429)) {
            return { error_script: `AxisCloud bloqueado (HTTP ${navResp.status()})` };
        }

        const input = await page.waitForSelector('input[type="text"]', { timeout: 6000 }).catch(() => null);
        if (!input) {
            return { error_script: 'AxisCloud no cargó el formulario de búsqueda' };
        }

        await input.click({ clickCount: 3 });
        await input.type(placaBuscada, { delay: 15 });
        await page.evaluate(() => {
            const btn = Array.from(document.querySelectorAll('button, input[type="submit"], a')).find(b => /buscar/i.test(b.innerText || b.value));
            if (btn) btn.click();
        });

        return await promesa;
    } catch (e) {
        return { error_script: e.message };
    } finally {
        await page.close().catch(() => {});
    }
}

module.exports = {
    consultarAxis
};
