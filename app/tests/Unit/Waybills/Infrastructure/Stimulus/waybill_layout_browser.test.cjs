const { test } = require('node:test');
const assert = require('node:assert/strict');
const { spawn } = require('node:child_process');
const { once } = require('node:events');
const fs = require('node:fs');
const path = require('node:path');

function plate(number) {
    return `<span class="wb-plate" role="img" aria-label="Госномер ${number}"><span class="wb-plate-series">${number[0]} ${number.slice(1, 4)} ${number.slice(4, 6)}</span><span class="wb-plate-region"><span>${number.slice(6)}</span><span class="wb-plate-sub"><span class="wb-plate-rus">RUS</span><span class="wb-plate-flag"></span></span></span></span>`;
}

function delay(milliseconds) {
    return new Promise((resolve) => setTimeout(resolve, milliseconds));
}

test('waybill layout keeps plates and fields visible at mobile, tablet and desktop widths', { skip: process.env.CHROME_BIN ? false : 'Set CHROME_BIN to run the browser check' }, async () => {
    const css = fs.readFileSync(path.resolve('public/build/app.css'), 'utf8');
    const html = `<!doctype html><html lang="ru" data-bs-theme="light"><head><meta name="viewport" content="width=device-width, initial-scale=1"><style>${css}body{margin:0}</style></head><body class="wb-page">
        <div class="p-2 p-md-3 wb-page">
            <div class="wb-vehicle-grid mb-3"><div id="vehicle" class="wb-vehicle"><div class="wb-vehicle-top"><span class="wb-sheet-tile"></span><div class="wb-vehicle-info"><span class="wb-vehicle-name">Очень длинная модель автомобиля с дополнительным описанием</span>${plate('X121TA777')}</div><button class="wb-vehicle-kebab">⋮</button></div><div class="wb-vehicle-stats"><div id="vehicleStat" class="wb-stat">208 000 км</div></div></div></div>
            <a id="sheet" href="#" class="wb-sheet mb-3"><span class="wb-sheet-tile"></span><span class="wb-sheet-info"><span class="wb-sheet-name">Путевой лист №123456</span><span class="wb-sheet-meta d-flex align-items-center gap-2 flex-wrap"><span>Длинная модель автомобиля</span>${plate('A123BC77')}</span></span><span class="wb-sheet-stat"><span class="wb-sheet-v">10 на 200 км</span></span></a>
            <div id="meta" class="wb-meta mb-3"><div class="wb-meta-item"><div><div class="wb-meta-k">ВОДИТЕЛЬ</div><div class="wb-meta-v">Иванов Иван Иванович</div></div></div><div class="wb-meta-item"><div><div class="wb-meta-k">АВТОМОБИЛЬ</div><div class="wb-meta-v">Длинная модель автомобиля</div>${plate('X121TA777')}</div></div></div>
            <div id="profileCard" class="wb-card mb-3"><section id="profileSection" class="wb-view-sec"><div class="wb-meta-v">Базовая точка</div></section><div id="subcard" class="wb-subcard"><div id="directionField" class="wb-field"><div class="wb-field-body"><label class="wb-field-label" for="directionInput">Населённый пункт</label><input id="directionInput" class="wb-field-control" value="Очень длинное название населённого пункта"></div></div></div></div>
        </div><script>
            function measure() {
                const style = (selector) => getComputedStyle(document.querySelector(selector));
                const input = document.getElementById('directionInput');
                input.focus();
                const focusShadow = style('#directionField').boxShadow;
                input.blur();
                return {
                    clientWidth: document.documentElement.clientWidth,
                    scrollWidth: document.documentElement.scrollWidth,
                    plates: Array.from(document.querySelectorAll('.wb-plate')).map((element) => {
                        const plateRect = element.getBoundingClientRect();
                        const regionRect = element.querySelector('.wb-plate-region').getBoundingClientRect();
                        return { right: plateRect.right, width: plateRect.width, regionRight: regionRect.right, scrollWidth: element.scrollWidth, clientWidth: element.clientWidth };
                    }),
                    pageBg: style('.wb-page').backgroundColor,
                    vehicleBg: style('#vehicle').backgroundColor,
                    sheetBg: style('#sheet').backgroundColor,
                    statBg: style('#vehicleStat').backgroundColor,
                    profileBg: style('#profileCard').backgroundColor,
                    sectionBg: style('#profileSection').backgroundColor,
                    subcardBg: style('#subcard').backgroundColor,
                    fieldBg: style('#directionField').backgroundColor,
                    focusShadow,
                };
            }
            function measureThemes() {
                const themes = { light: measure() };
                document.documentElement.dataset.bsTheme = 'dark';
                themes.dark = measure();
                return { viewport: window.innerWidth, themes };
            }
        </script></body></html>`;

    const directory = fs.mkdtempSync(path.resolve('var/waybill-layout-'));
    const file = path.join(directory, 'layout.html');
    fs.writeFileSync(file, html);
    const browser = spawn(process.env.CHROME_BIN, [
        '--headless=new', '--disable-gpu', '--no-sandbox', '--no-first-run', '--disable-background-networking',
        '--remote-debugging-port=0', `--user-data-dir=${path.join(directory, 'profile')}`, 'about:blank',
    ], { stdio: 'ignore' });
    let socket;
    try {
        const portFile = path.join(directory, 'profile', 'DevToolsActivePort');
        let port;
        for (let attempt = 0; attempt < 200; ++attempt) {
            if (fs.existsSync(portFile)) {
                port = fs.readFileSync(portFile, 'utf8').split(/\r?\n/)[0];
                break;
            }
            if (null !== browser.exitCode) throw new Error('Chromium exited before DevTools became available');
            await delay(50);
        }
        assert.ok(port, 'Chromium DevTools port was not created');
        const targets = await (await fetch(`http://127.0.0.1:${port}/json/list`)).json();
        const page = targets.find((target) => 'page' === target.type);
        assert.ok(page, 'Chromium page target was not created');
        socket = new WebSocket(page.webSocketDebuggerUrl);
        await once(socket, 'open');
        let sequence = 0;
        const pending = new Map();
        const events = new Map();
        socket.addEventListener('message', ({ data }) => {
            const message = JSON.parse(data);
            if (message.id) {
                const request = pending.get(message.id);
                if (!request) return;
                pending.delete(message.id);
                if (message.error) request.reject(new Error(message.error.message));
                else request.resolve(message.result);
            } else if (events.has(message.method)) {
                events.get(message.method)(message.params);
                events.delete(message.method);
            }
        });
        const send = (method, params = {}) => new Promise((resolve, reject) => {
            const id = ++sequence;
            pending.set(id, { resolve, reject });
            socket.send(JSON.stringify({ id, method, params }));
        });
        await send('Page.enable');

        for (const width of [320, 360, 390, 768, 1440]) {
            await send('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: width < 500 });
            const loaded = new Promise((resolve) => events.set('Page.loadEventFired', resolve));
            await send('Page.navigate', { url: `file://${file}` });
            await loaded;
            const evaluation = await send('Runtime.evaluate', { expression: 'JSON.stringify(measureThemes())', returnByValue: true });
            const result = JSON.parse(evaluation.result.value);
            assert.equal(result.viewport, width);
            for (const [theme, layout] of Object.entries(result.themes)) {
                const label = `${width}px ${theme}`;
                assert.ok(layout.scrollWidth <= layout.clientWidth, `${label}: horizontal overflow ${layout.scrollWidth} > ${layout.clientWidth}`);
                for (const plateLayout of layout.plates) {
                    assert.ok(plateLayout.right <= layout.clientWidth + 1, `${label}: plate is outside the viewport`);
                    assert.ok(plateLayout.regionRight <= plateLayout.right + 1, `${label}: region is clipped`);
                    assert.ok(plateLayout.scrollWidth <= plateLayout.clientWidth + 1, `${label}: plate content is clipped`);
                    assert.ok(plateLayout.width > 0, `${label}: plate is hidden`);
                }
                assert.notEqual(layout.vehicleBg, layout.pageBg, label);
                assert.equal(layout.vehicleBg, layout.profileBg, label);
                assert.equal(layout.sheetBg, layout.profileBg, label);
                assert.equal(layout.statBg, layout.subcardBg, label);
                assert.equal(layout.sectionBg, layout.subcardBg, label);
                assert.notEqual(layout.sectionBg, layout.profileBg, label);
                assert.notEqual(layout.fieldBg, layout.subcardBg, label);
                assert.notEqual(layout.focusShadow, 'none', label);
            }
            let focusedId = '';
            for (let tab = 0; tab < 6 && 'directionInput' !== focusedId; ++tab) {
                await send('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Tab', code: 'Tab', windowsVirtualKeyCode: 9 });
                await send('Input.dispatchKeyEvent', { type: 'keyUp', key: 'Tab', code: 'Tab', windowsVirtualKeyCode: 9 });
                const active = await send('Runtime.evaluate', { expression: 'document.activeElement.id', returnByValue: true });
                focusedId = active.result.value;
            }
            const focused = await send('Runtime.evaluate', { expression: `JSON.stringify({ id: document.activeElement.id, shadow: getComputedStyle(document.querySelector('#directionField')).boxShadow })`, returnByValue: true });
            assert.equal(focusedId, 'directionInput', `${width}px: keyboard focus`);
            assert.notEqual(JSON.parse(focused.result.value).shadow, 'none', `${width}px: keyboard focus shadow`);
        }
    } finally {
        if (socket) socket.close();
        if (null === browser.exitCode && null === browser.signalCode) {
            const exited = once(browser, 'exit');
            browser.kill();
            await exited;
        }
        fs.rmSync(directory, { recursive: true, force: true });
    }
});
