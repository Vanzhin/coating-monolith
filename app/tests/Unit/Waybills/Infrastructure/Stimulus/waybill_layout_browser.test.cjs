const { test } = require('node:test');
const assert = require('node:assert/strict');
const { spawn } = require('node:child_process');
const { once } = require('node:events');
const fs = require('node:fs');
const path = require('node:path');

function plate(number) {
    return `<span class="wb-plate" role="img" aria-label="Госномер ${number}"><span class="wb-plate-series">${number[0]} ${number.slice(1, 4)} ${number.slice(4, 6)}</span><span class="wb-plate-region"><span>${number.slice(6)}</span><span class="wb-plate-sub"><span class="wb-plate-rus">RUS</span><span class="wb-plate-flag"></span></span></span></span>`;
}

function tripBrowserRow(index, open = false, blank = false) {
    const values = { country: blank ? '' : 'Россия', cityType: blank ? '' : 'city', city: blank ? '' : 'База', street: '', house: '', enterprise: '' };
    const fields = Object.keys(values);
    return `<div class="wb-trip-wrap wb-trip--has-content" data-waybill-form-target="tripRow" data-row-label="Поездка">
        <details name="waybill-trips" class="wb-trip" ${open ? 'open' : ''}>
            <summary class="wb-trip-summary"><span data-role="trip-date"></span><span class="wb-trip-route"><span data-role="departure"></span><b data-role="destination"></b></span><span data-role="trip-distance"></span></summary>
            <div class="waybill-trip-content wb-trip-body">
                <input type="hidden" name="trips[${index}][id]" value=""><input type="hidden" name="trips[${index}][origin]" value="manual">
                <div data-controller="date-picker"><input type="date" name="trips[${index}][date]" value="2026-11-03" data-date-picker-target="input"><div data-date-picker-target="enhanced" hidden><input data-date-picker-target="display" readonly></div><div data-date-picker-target="popup" hidden><div data-date-picker-target="calendar"></div></div></div>
                <input name="trips[${index}][distance]" value="10">
                <div><input data-controller="typeahead" data-location-fields-target="searchInput" data-typeahead-hidden-name-value="trips[${index}][locationId]"><input type="hidden" name="trips[${index}][locationId]" value="${blank ? '' : 'base-id'}"></div>
                ${fields.map((field) => `<input name="trips[${index}][${field}]" value="${values[field]}">`).join('')}
            </div>
        </details>
        <span data-role="trip-insertion"><button type="button" data-action="click->waybill-form#insert">Вставить</button></span>
    </div>`;
}

function tripBrowserForm() {
    return `<div class="form-appbar"><div class="form-appbar-inner">Путевой лист</div></div>
        <form id="waybill-form" data-controller="waybill-form" data-action="input->waybill-form#refreshDateBounds change->waybill-form#refreshDateBounds" data-waybill-form-start-value="100" data-waybill-form-initial-location-value='{"id":"base-id","country":"Россия","city":"База","cityType":"city"}' data-waybill-form-predecessor-date-value="2026-11-01">
            <input name="from" value="2026-11-01"><input name="to" value="2026-11-30">
            <input data-waybill-form-target="end" value="150"><span data-waybill-form-target="startOdometer"></span><span data-waybill-form-target="distance"></span><span data-waybill-form-target="calculated"></span>
            <div data-waybill-form-target="difference"><span data-waybill-form-target="differenceText"></span></div>
            <button id="add-top" type="button" data-action="click->waybill-form#add" data-waybill-form-kind-param="trip">Добавить поездку</button>
            <div id="trip-rows" data-waybill-form-target="tripRows">${Array.from({ length: 20 }, (_, index) => tripBrowserRow(index, index === 19)).join('')}</div>
            <button id="add-bottom" type="button" data-action="click->waybill-form#add" data-waybill-form-kind-param="trip">Добавить поездку</button>
            <template data-waybill-form-target="tripTemplate">${tripBrowserRow('__i__', false, true)}</template>
        </form><div class="form-savebar">Сохранить</div>`;
}

function delay(milliseconds) {
    return new Promise((resolve) => setTimeout(resolve, milliseconds));
}

test('waybill layout and dynamic trips work at mobile, tablet and desktop widths', { skip: process.env.CHROME_BIN ? false : 'Set CHROME_BIN to run the browser check' }, async () => {
    const css = fs.readFileSync(path.resolve('public/build/app.css'), 'utf8');
    const entrypoints = JSON.parse(fs.readFileSync(path.resolve('public/build/entrypoints.json'), 'utf8'));
    const appScripts = entrypoints.entrypoints.app.js.map((file) => fs.readFileSync(path.resolve('public', `.${file}`), 'utf8'));
    const html = `<!doctype html><html lang="ru" data-bs-theme="light"><head><meta name="viewport" content="width=device-width, initial-scale=1"><style>${css}body{margin:0}</style></head><body class="wb-page">
        <div class="p-2 p-md-3 wb-page">
            <div class="wb-vehicle-grid mb-3"><div id="vehicle" class="wb-vehicle"><div class="wb-vehicle-top"><span class="wb-sheet-tile"></span><div class="wb-vehicle-info"><span class="wb-vehicle-name">Очень длинная модель автомобиля с дополнительным описанием</span>${plate('X121TA777')}</div><button class="wb-vehicle-kebab">⋮</button></div><div class="wb-vehicle-stats"><div id="vehicleStat" class="wb-stat">208 000 км</div></div></div></div>
            <a id="sheet" href="#" class="wb-sheet mb-3"><span class="wb-sheet-tile"></span><span class="wb-sheet-info"><span class="wb-sheet-name">Путевой лист №123456</span><span class="wb-sheet-meta d-flex align-items-center gap-2 flex-wrap"><span>Длинная модель автомобиля</span>${plate('A123BC77')}</span></span><span class="wb-sheet-stat"><span class="wb-sheet-v">10 на 200 км</span></span></a>
            <div id="meta" class="wb-meta mb-3"><div class="wb-meta-item"><div><div class="wb-meta-k">ВОДИТЕЛЬ</div><div class="wb-meta-v">Иванов Иван Иванович</div></div></div><div class="wb-meta-item"><div><div class="wb-meta-k">АВТОМОБИЛЬ</div><div class="wb-meta-v">Длинная модель автомобиля</div>${plate('X121TA777')}</div></div></div>
            <div id="profileCard" class="wb-card mb-3"><section id="profileSection" class="wb-view-sec"><div class="wb-meta-v">Базовая точка</div></section><div id="subcard" class="wb-subcard"><div id="directionField" class="wb-field"><div class="wb-field-body"><label class="wb-field-label" for="directionInput">Населённый пункт</label><input id="directionInput" class="wb-field-control" value="Очень длинное название населённого пункта"></div></div></div></div>
        </div><script>
            window.browserErrors = [];
            window.addEventListener('error', (event) => window.browserErrors.push(event.message));
            window.addEventListener('unhandledrejection', (event) => window.browserErrors.push(String(event.reason)));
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

        for (const width of [390, 1440]) {
            await send('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: width < 500 });
            const loaded = new Promise((resolve) => events.set('Page.loadEventFired', resolve));
            await send('Page.navigate', { url: `file://${file}` });
            await loaded;
            for (const appScript of appScripts) {
                const scriptEvaluation = await send('Runtime.evaluate', { expression: appScript });
                assert.equal(scriptEvaluation.exceptionDetails, undefined, JSON.stringify(scriptEvaluation.exceptionDetails));
            }
            await delay(150);
            const appStateEvaluation = await send('Runtime.evaluate', { expression: 'JSON.stringify({ stimulus: typeof window.Stimulus, errors: window.browserErrors })', returnByValue: true });
            const appState = JSON.parse(appStateEvaluation.result.value);
            assert.equal(appState.stimulus, 'object', JSON.stringify(appState));
            assert.deepEqual(appState.errors, [], JSON.stringify(appState));
            await send('Runtime.evaluate', { expression: `document.body.insertAdjacentHTML('beforeend', ${JSON.stringify(tripBrowserForm())})` });
            await delay(150);
            await send('Runtime.evaluate', { expression: 'document.querySelector("#add-bottom").click()' });
            await delay(1400);
            await send('Runtime.evaluate', { expression: `(() => {
                const rows = Array.from(document.querySelectorAll('#trip-rows [data-waybill-form-target~="tripRow"]'));
                const added = rows.at(-1);
                const summary = added.querySelector('summary');
                const summaryRect = summary.getBoundingClientRect();
                const appbarBottom = document.querySelector('.form-appbar').getBoundingClientRect().bottom;
                const savebarTop = document.querySelector('.form-savebar').getBoundingClientRect().top;
                window.additionCheck = {
                    count: rows.length,
                    previousClosed: !rows[19].querySelector('details').open,
                    open: added.querySelector('details').open,
                    focused: document.activeElement === summary,
                    search: added.querySelector('[data-location-fields-target="searchInput"]').value,
                    existing: added.querySelector('[data-location-fields-target="searchInput"]').getAttribute('data-typeahead-existing-value'),
                    locationId: added.querySelector('[name$="[locationId]"]').value,
                    dateMin: added.querySelector('[name$="[date]"]').min,
                    dateMax: added.querySelector('[name$="[date]"]').max,
                    pickerMin: added.querySelector('[data-controller~="date-picker"]').getAttribute('data-date-picker-min-date-value'),
                    pickerMax: added.querySelector('[data-controller~="date-picker"]').getAttribute('data-date-picker-max-date-value'),
                    buttons: document.querySelectorAll('#add-top, #add-bottom').length,
                    visible: summaryRect.top >= appbarBottom - 2 && summaryRect.bottom <= Math.min(window.innerHeight, savebarTop) + 2,
                };
            })()` });
            await send('Runtime.evaluate', { expression: `(async () => {
                const pause = () => new Promise((resolve) => setTimeout(resolve, 100));
                const rows = Array.from(document.querySelectorAll('#trip-rows [data-waybill-form-target~="tripRow"]'));
                const periodFrom = document.querySelector('[name="from"]');
                periodFrom.value = '2026-11-04';
                periodFrom.dispatchEvent(new Event('input', { bubbles: true }));
                await pause();
                const firstInput = rows[0].querySelector('[name$="[date]"]');
                window.additionCheck.contradiction = { min: firstInput.min, max: firstInput.max, value: firstInput.value, invalid: firstInput.classList.contains('is-invalid'), ariaInvalid: firstInput.getAttribute('aria-invalid') };
                periodFrom.value = '2026-11-01';
                periodFrom.dispatchEvent(new Event('input', { bubbles: true }));
                const previousInput = rows[19].querySelector('[name$="[date]"]');
                previousInput.value = '2026-11-02';
                previousInput.dispatchEvent(new Event('input', { bubbles: true }));
                previousInput.dispatchEvent(new Event('change', { bubbles: true }));
                await pause();
                const added = rows.at(-1);
                const picker = added.querySelector('[data-controller~="date-picker"]');
                const controller = window.Stimulus.getControllerForElementAndIdentifier(picker, 'date-picker');
                controller.open();
                const input = added.querySelector('[name$="[date]"]');
                window.additionCheck.dateLimits = {
                    nativeMin: input.min,
                    nativeMax: input.max,
                    calendarMin: controller.calendar.context.displayDateMin,
                    calendarMax: controller.calendar.context.displayDateMax,
                    value: input.value,
                    invalid: input.classList.contains('is-invalid'),
                };
                controller.close();
            })()`, awaitPromise: true });
            await send('Runtime.evaluate', { expression: 'document.querySelector("#trip-rows [data-waybill-form-target~=\\"tripRow\\"] [data-action=\\"click->waybill-form#insert\\"]").click()' });
            await delay(1400);
            const evaluation = await send('Runtime.evaluate', { expression: `JSON.stringify((() => {
                const rows = Array.from(document.querySelectorAll('#trip-rows [data-waybill-form-target~="tripRow"]'));
                const inserted = rows[1];
                const previousAdded = rows.at(-1);
                const summary = inserted.querySelector('summary');
                const summaryRect = summary.getBoundingClientRect();
                const appbarBottom = document.querySelector('.form-appbar').getBoundingClientRect().bottom;
                const savebarTop = document.querySelector('.form-savebar').getBoundingClientRect().top;
                return {
                    addition: window.additionCheck,
                    errors: window.browserErrors,
                    insertion: {
                        count: rows.length,
                        open: inserted.querySelector('details').open,
                        previousAddedClosed: !previousAdded.querySelector('details').open,
                        focused: document.activeElement === summary,
                        date: inserted.querySelector('[name$="[date]"]').value,
                        copiedLocationId: previousAdded.querySelector('[name$="[locationId]"]').value,
                        copiedSearch: previousAdded.querySelector('[data-location-fields-target="searchInput"]').value,
                        fieldsEnabled: Array.from(previousAdded.querySelectorAll('[name]')).every((input) => !input.disabled),
                        visible: summaryRect.top >= appbarBottom - 2 && summaryRect.bottom <= Math.min(window.innerHeight, savebarTop) + 2,
                    },
                };
            })())`, returnByValue: true });
            const result = JSON.parse(evaluation.result.value);
            assert.equal(result.addition.count, 21, `${width}px: appended row`);
            assert.equal(result.addition.previousClosed, true, `${width}px: previous card closes`);
            assert.equal(result.addition.open, true, `${width}px: appended card opens`);
            assert.equal(result.addition.focused, true, `${width}px: appended summary focus`);
            assert.equal(result.addition.search, 'Россия, г. База', `${width}px: copied typeahead title ${JSON.stringify(result.addition)}`);
            assert.equal(result.addition.locationId, 'base-id', `${width}px: copied location id`);
            assert.deepEqual(JSON.parse(result.addition.existing), { id: 'base-id', title: 'Россия, г. База' }, `${width}px: typeahead hydration`);
            assert.deepEqual([result.addition.dateMin, result.addition.dateMax], ['2026-11-03', '2026-11-30'], `${width}px: native date bounds`);
            assert.deepEqual([result.addition.pickerMin, result.addition.pickerMax], ['2026-11-03', '2026-11-30'], `${width}px: picker date bounds`);
            assert.deepEqual(result.addition.contradiction, { min: '2026-11-04', max: '2026-11-03', value: '2026-11-03', invalid: true, ariaInvalid: 'true' }, `${width}px: contradictory input is preserved and marked`);
            assert.deepEqual(result.addition.dateLimits, { nativeMin: '2026-11-02', nativeMax: '2026-11-30', calendarMin: '2026-11-02', calendarMax: '2026-11-30', value: '2026-11-03', invalid: false }, `${width}px: open calendar follows its neighbour`);
            assert.equal(result.addition.buttons, 2, `${width}px: both append buttons`);
            assert.equal(result.addition.visible, true, `${width}px: appended summary is visible`);
            assert.equal(result.insertion.count, 22, `${width}px: inserted row`);
            assert.equal(result.insertion.open, true, `${width}px: inserted card opens`);
            assert.equal(result.insertion.previousAddedClosed, true, `${width}px: accordion closes appended card`);
            assert.equal(result.insertion.focused, true, `${width}px: inserted summary focus`);
            assert.equal(result.insertion.date, '2026-11-03', `${width}px: insertion keeps its date default`);
            assert.equal(result.insertion.copiedLocationId, 'base-id', `${width}px: renumber keeps location id`);
            assert.equal(result.insertion.copiedSearch, 'Россия, г. База', `${width}px: renumber keeps typeahead title`);
            assert.equal(result.insertion.fieldsEnabled, true, `${width}px: closed card fields remain enabled`);
            assert.equal(result.insertion.visible, true, `${width}px: inserted summary is visible`);
            assert.deepEqual(result.errors, [], `${width}px: no browser errors`);
        }
    } finally {
        if (socket) socket.close();
        if (null === browser.exitCode && null === browser.signalCode) {
            const exited = once(browser, 'exit');
            browser.kill();
            await exited;
        }
        fs.rmSync(directory, { recursive: true, force: true, maxRetries: 10, retryDelay: 50 });
    }
});
