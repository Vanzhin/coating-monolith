const { test } = require('node:test');
const assert = require('node:assert/strict');
const { spawn, spawnSync } = require('node:child_process');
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
            <div id="trip-rows" data-waybill-form-target="tripRows">${Array.from({ length: 20 }, (_, index) => tripBrowserRow(index, index === 19)).join('')}</div>
            <button id="add-bottom" type="button" data-action="click->waybill-form#add" data-waybill-form-kind-param="trip">Добавить поездку</button>
            <template data-waybill-form-target="tripTemplate">${tripBrowserRow('__i__', false, true)}</template>
        </form><div class="form-savebar">Сохранить</div>`;
}

function delay(milliseconds) {
    return new Promise((resolve) => setTimeout(resolve, milliseconds));
}

function renderWaybillFixtures(directory) {
    const fixtureDirectory = path.relative(process.cwd(), directory).split(path.sep).join('/');
    const project = process.env.WAYBILL_BROWSER_PROJECT || `coating-waybill-browser-${process.pid}`;
    const cwd = path.resolve('..');
    const compose = ['compose', '-p', project, '-f', path.resolve('..', 'docker-compose.test.yml')];
    try {
        const result = spawnSync('docker', [
            ...compose, 'run', '--rm', '-e', `WAYBILL_BROWSER_FIXTURE_DIR=/app/${fixtureDirectory}`,
            'test_php-cli', 'vendor/bin/phpunit', 'tests/Functional/Waybills/Infrastructure/Controller/WaybillControllerTest.php',
            '--filter', 'test_draft_and_locked_forms_have_matching_stimulus_controllers',
        ], { cwd, encoding: 'utf8', timeout: 300000 });
        assert.equal(result.status, 0, `${result.stdout}\n${result.stderr}`);
        for (const name of ['creating', 'draft', 'locked']) {
            const file = path.join(directory, `${name}.html`);
            assert.ok(fs.existsSync(file), `Real Twig fixture was not rendered: ${name}`);
            const html = fs.readFileSync(file, 'utf8').replace(/<script[^>]+src="[^"]+"[^>]*><\/script>/g, '');
            fs.writeFileSync(file, html);
        }
    } finally {
        spawnSync('docker', [...compose, 'down', '-v'], { cwd, stdio: 'ignore', timeout: 60000 });
    }
}

test('waybill layout and dynamic trips work at mobile, tablet and desktop widths', { skip: process.env.CHROME_BIN ? false : 'Set CHROME_BIN to run the browser check' }, async () => {
    const css = fs.readFileSync(path.resolve('public/build/app.css'), 'utf8');
    const entrypoints = JSON.parse(fs.readFileSync(path.resolve('public/build/entrypoints.json'), 'utf8'));
    const appScripts = entrypoints.entrypoints.app.js.map((file) => fs.readFileSync(path.resolve('public', `.${file}`), 'utf8'));
    const html = `<!doctype html><html lang="ru" data-bs-theme="light"><head><meta name="viewport" content="width=device-width, initial-scale=1"><style>${css}body{margin:0}</style></head><body class="wb-page">
        <div class="p-2 p-md-3 wb-page">
            <div class="wb-vehicle-grid mb-3"><div id="vehicle" class="wb-vehicle"><span class="wb-vehicle-dot"></span><div class="wb-vehicle-main"><span class="wb-vehicle-name">Очень длинная модель автомобиля с дополнительным описанием</span></div><div class="wb-vehicle-plate">${plate('X121TA777')}</div><div class="wb-vehicle-stats"><span id="vehicleStat" class="wb-vehicle-metric"><b>208 000</b> км</span></div><button class="wb-vehicle-kebab">⋮</button></div></div>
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
    renderWaybillFixtures(directory);
    const browser = spawn(process.env.CHROME_BIN, [
        '--headless=new', '--disable-gpu', '--no-sandbox', '--no-first-run', '--disable-background-networking',
        '--remote-debugging-port=0', `--user-data-dir=${path.join(directory, 'profile')}`, 'about:blank',
    ], { stdio: 'ignore', detached: true });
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
            let diagnostic = '';
            if (result.viewport !== width) {
                const details = await send('Runtime.evaluate', { expression: `JSON.stringify({
                    innerWidth: window.innerWidth,
                    clientWidth: document.documentElement.clientWidth,
                    scrollWidth: document.documentElement.scrollWidth,
                    wide: Array.from(document.querySelectorAll('body *')).map((element) => {
                        const rect = element.getBoundingClientRect();
                        const style = getComputedStyle(element);
                        return { tag: element.tagName, id: element.id, class: element.className, left: rect.left, right: rect.right, width: rect.width, minWidth: style.minWidth, whiteSpace: style.whiteSpace };
                    }).filter((item) => item.right > ${width} + 1 || item.width > ${width} + 1).slice(0, 40),
                })`, returnByValue: true });
                diagnostic = details.result.value;
            }
            assert.equal(result.viewport, width, diagnostic);
            for (const [theme, layout] of Object.entries(result.themes)) {
                const label = `${width}px ${theme}`;
                assert.ok(layout.scrollWidth <= layout.clientWidth, `${label}: horizontal overflow ${layout.scrollWidth} > ${layout.clientWidth}`);
                assert.ok(layout.plates.some((plate) => plate.width > 0), `${label}: no visible plate`);
                for (const plateLayout of layout.plates) {
                    if (0 === plateLayout.width) continue;
                    assert.ok(plateLayout.right <= layout.clientWidth + 1, `${label}: plate is outside the viewport`);
                    assert.ok(plateLayout.regionRight <= plateLayout.right + 1, `${label}: region is clipped`);
                    assert.ok(plateLayout.scrollWidth <= plateLayout.clientWidth + 1, `${label}: plate content is clipped`);
                    assert.ok(plateLayout.width > 0, `${label}: plate is hidden`);
                }
                assert.notEqual(layout.vehicleBg, layout.pageBg, label);
                assert.equal(layout.vehicleBg, layout.profileBg, label);
                assert.equal(layout.sheetBg, layout.profileBg, label);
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
                    buttons: document.querySelectorAll('#add-bottom').length,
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
            assert.equal(result.addition.buttons, 1, `${width}px: one append button`);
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

        await send('Page.addScriptToEvaluateOnNewDocument', { source: `
            window.realMarkupErrors = [];
            window.addEventListener('error', (event) => window.realMarkupErrors.push(event.message));
            window.addEventListener('unhandledrejection', (event) => window.realMarkupErrors.push(String(event.reason)));
            const originalConsoleError = console.error.bind(console);
            console.error = (...args) => {
                window.realMarkupErrors.push(args.map(String).join(' '));
                originalConsoleError(...args);
            };
            let stimulusApplication;
            Object.defineProperty(window, 'Stimulus', {
                configurable: true,
                get: () => stimulusApplication,
                set: (application) => {
                    stimulusApplication = application;
                    if (!application || application.realMarkupErrorHandlerInstalled) return;
                    application.realMarkupErrorHandlerInstalled = true;
                    const originalHandleError = application.handleError;
                    application.handleError = function (error, message, detail) {
                        window.realMarkupErrors.push(String(error));
                        originalHandleError.call(this, error, message, detail);
                    };
                },
            });
        ` });
        let fixtureNavigation = 0;
        const openRealMarkup = async (name, hash = '') => {
            const loaded = new Promise((resolve) => events.set('Page.loadEventFired', resolve));
            await send('Page.navigate', { url: `file://${path.join(directory, `${name}.html`)}?fixture=${++fixtureNavigation}${hash}` });
            await loaded;
            // The Twig asset URLs are absolute web paths, not file:// paths.
            await send('Runtime.evaluate', { expression: `(() => {
                for (const contents of ${JSON.stringify(entrypoints.entrypoints.app.css.map((file) => fs.readFileSync(path.resolve('public', `.${file}`), 'utf8')))}) {
                    const style = document.createElement('style');
                    style.textContent = contents;
                    document.head.appendChild(style);
                }
            })()` });
            for (const appScript of appScripts) {
                const scriptEvaluation = await send('Runtime.evaluate', { expression: appScript });
                assert.equal(scriptEvaluation.exceptionDetails, undefined, JSON.stringify(scriptEvaluation.exceptionDetails));
            }
            await delay(400);
        };

        await openRealMarkup('draft', '#routes');
        const directRoute = await send('Runtime.evaluate', { expression: `JSON.stringify({
            active: document.querySelector('.wb-entry-tab.active')?.dataset.bsTarget,
            savebarDisplay: getComputedStyle(document.querySelector('.form-savebar')).display,
        })`, returnByValue: true });
        assert.deepEqual(JSON.parse(directRoute.result.value), {
            active: '#sec-routes', savebarDisplay: 'none',
        }, 'The save panel is shown only on the trips tab');

        for (const width of [320, 390, 768, 1024, 1440]) {
            await send('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: width < 500 });
            for (const theme of ['light', 'dark']) {
                for (const tab of ['trips', 'refuel', 'absences', 'routes']) {
                    const measurement = await send('Runtime.evaluate', { expression: `(async () => {
                        document.documentElement.dataset.bsTheme = ${JSON.stringify(theme)};
                        const button = document.querySelector('[data-bs-target="#sec-${tab}"]');
                        if (!button.classList.contains('active')) {
                            const shown = new Promise((resolve) => button.addEventListener('shown.bs.tab', resolve, { once: true }));
                            window.bootstrap.Tab.getOrCreateInstance(button).show();
                            await shown;
                        }
                        const bar = document.querySelector('.form-savebar');
                        const rect = bar.getBoundingClientRect();
                        const controls = Array.from(bar.children);
                        return JSON.stringify({
                            active: document.querySelector('.wb-entry-tab.active')?.dataset.bsTarget,
                            display: getComputedStyle(bar).display,
                            order: controls.map((element) => element.textContent.trim()),
                            radius: getComputedStyle(bar).borderBottomLeftRadius,
                            approveLabel: getComputedStyle(bar.querySelector('.btn-success span')).display,
                            deleteLabel: getComputedStyle(bar.querySelector('.btn-outline-danger span')).display,
                            saveForm: bar.querySelector('[type="submit"]').form?.id,
                            approval: bar.querySelector('.btn-success').dataset.bsTarget,
                            deletion: bar.querySelector('.btn-outline-danger').dataset.bsTarget,
                            withinViewport: rect.left >= -1 && rect.right <= window.innerWidth + 1,
                            controlsVisible: controls.every((element) => {
                                const bounds = element.getBoundingClientRect();
                                return bounds.width > 0 && bounds.left >= rect.left - 1 && bounds.right <= rect.right + 1;
                            }),
                        });
                    })()`, awaitPromise: true, returnByValue: true });
                    const bar = JSON.parse(measurement.result.value);
                    const label = `${width}px ${theme} #${tab}: ${JSON.stringify(bar)}`;
                    if (tab !== 'trips') {
                        assert.equal(bar.active, `#sec-${tab}`, label);
                        assert.equal(bar.display, 'none', label);
                        continue;
                    }
                    assert.equal(bar.active, '#sec-trips', label);
                    assert.notEqual(bar.display, 'none', label);
                    assert.deepEqual(bar.order, ['Отмена', 'Удалить', 'Утвердить', 'Сохранить'], label);
                    assert.ok(parseFloat(bar.radius) > 0, label);
                    assert.notEqual(bar.approveLabel, 'none', label);
                    assert.notEqual(bar.deleteLabel, 'none', label);
                    assert.equal(bar.saveForm, 'waybill-form', label);
                    assert.equal(bar.approval, '#approveWaybillModal', label);
                    assert.equal(bar.deletion, '#deleteWaybillModal', label);
                    assert.ok(bar.withinViewport && bar.controlsVisible, label);
                }
            }
        }

        await send('Runtime.evaluate', { expression: `window.sessionStorage.removeItem('waybill-sheet-tab')` });
        await openRealMarkup('locked', '#trips');
        const lockedSavebar = await send('Runtime.evaluate', { expression: `JSON.stringify({
            labels: Array.from(document.querySelector('.form-savebar').children).map((element) => element.textContent.trim()),
            radius: getComputedStyle(document.querySelector('.form-savebar')).borderBottomLeftRadius,
        })`, returnByValue: true });
        assert.deepEqual(JSON.parse(lockedSavebar.result.value).labels, ['Назад']);
        assert.ok(parseFloat(JSON.parse(lockedSavebar.result.value).radius) > 0);
        const lockedFocus = await send('Runtime.evaluate', { expression: `JSON.stringify((() => {
            const indicator = document.querySelector('[data-waybill-form-target="odometerNormIndicator"]');
            indicator.focus();
            window.sessionStorage.removeItem('waybill-sheet-tab');
            return { active: document.activeElement === indicator, endDisabled: document.querySelector('#odometerEnd').disabled };
        })())`, returnByValue: true });
        assert.deepEqual(JSON.parse(lockedFocus.result.value), { active: true, endDisabled: true }, 'Locked odometer is disabled while the fuel norm remains focusable');

        await send('Emulation.setDeviceMetricsOverride', { width: 390, height: 900, deviceScaleFactor: 1, mobile: true });
        await openRealMarkup('creating', '#trips');
        const pinnedFocus = await send('Runtime.evaluate', { expression: `(async () => {
            const pause = () => new Promise((resolve) => setTimeout(resolve, 150));
            const card = document.querySelector('#odometer-control');
            card.querySelector('[data-summary-pin]').click();
            const target = document.querySelector('.wb-entry-tab.active');
            target.scrollIntoView({ block: 'center' });
            await pause();
            target.focus({ preventScroll: true });
            await pause();
            const a = target.getBoundingClientRect();
            const b = card.getBoundingClientRect();
            return JSON.stringify({
                focused: document.activeElement === target,
                pinned: card.querySelector('[data-summary-pin]').getAttribute('aria-pressed'),
                overlaps: a.left < b.right && a.right > b.left && a.top < b.bottom && a.bottom > b.top,
                visible: a.top >= 0 && a.bottom <= window.innerHeight,
                errors: window.realMarkupErrors,
            });
        })()`, awaitPromise: true, returnByValue: true });
        assert.deepEqual(JSON.parse(pinnedFocus.result.value), { focused: true, pinned: 'true', overlaps: false, visible: true, errors: [] }, 'Pinned summary does not cover focused trip navigation on mobile');
        await send('Emulation.setDeviceMetricsOverride', { width: 1440, height: 900, deviceScaleFactor: 1, mobile: false });

        await openRealMarkup('creating');
        const dynamicLocationActions = await send('Runtime.evaluate', { expression: `(async () => {
            const pause = () => new Promise((resolve) => setTimeout(resolve, 200));
            const own = '11111111-1111-4111-8111-111111111111';
            const foreign = '22222222-2222-4222-8222-222222222222';
            const screen = document.querySelector('.wb-sheet-screen');
            screen.dataset.locationPermissions = JSON.stringify({ [foreign]: false });
            const form = document.querySelector('#waybill-form');
            const waybill = window.Stimulus.getControllerForElementAndIdentifier(form, 'waybill-form');
            waybill.initialLocationValue = { id: foreign, country: 'Россия', city: 'Чужая', locationProof: 'foreign-proof' };
            const add = document.querySelector('#sec-trips button.wb-add[data-waybill-form-kind-param="trip"]');
            add.click();
            await pause();
            let rows = document.querySelectorAll('#trip-rows [data-waybill-form-target~="tripRow"]');
            const host = rows[0].querySelector('[data-controller~="location-fields"]');
            const fields = window.Stimulus.getControllerForElementAndIdentifier(host, 'location-fields');
            fields.locationIdTarget.value = own;
            fields.select({ detail: { id: own, country: 'Россия', city: 'Своя', title: 'Своя', approvalProof: 'own-proof', canEdit: true } });
            const destination = rows[0].querySelector('[data-location-card="destination"] [data-role="location-edit"]');
            destination.click();
            const selected = { hidden: destination.hidden, id: destination.dataset.locationId, proof: document.querySelector('#locationEditModal [name="locationProof"]').value };
            window.bootstrap.Modal.getOrCreateInstance(document.querySelector('#locationEditModal')).hide();
            add.click();
            await pause();
            rows = document.querySelectorAll('#trip-rows [data-waybill-form-target~="tripRow"]');
            const second = rows[1];
            const departure = second.querySelector('[data-location-card="departure"] [data-role="location-edit"]');
            const before = { hidden: departure.hidden, id: departure.dataset.locationId, proof: departure.dataset.locationProof };
            const deleteModal = document.querySelector('#deleteModal');
            const shown = new Promise((resolve) => deleteModal.addEventListener('shown.bs.modal', resolve, { once: true }));
            rows[0].querySelector('[data-waybill-delete-trip]').click();
            await shown;
            const hidden = new Promise((resolve) => deleteModal.addEventListener('hidden.bs.modal', resolve, { once: true }));
            deleteModal.querySelector('form[data-role="confirm-form"]').requestSubmit();
            await hidden;
            const after = { hidden: departure.hidden, id: departure.dataset.locationId, canEdit: departure.dataset.locationCanEdit };
            return JSON.stringify({ selected, before, after, errors: window.realMarkupErrors });
        })()`, awaitPromise: true, returnByValue: true });
        assert.deepEqual(JSON.parse(dynamicLocationActions.result.value), {
            selected: { hidden: false, id: '11111111-1111-4111-8111-111111111111', proof: 'own-proof' },
            before: { hidden: false, id: '11111111-1111-4111-8111-111111111111', proof: 'own-proof' },
            after: { hidden: true, id: '22222222-2222-4222-8222-222222222222', canEdit: 'false' },
            errors: [],
        }, 'Dynamic Twig cards preserve the selected point proof and follow its edit permission');

        await openRealMarkup('creating');
        await send('Runtime.evaluate', { expression: `(async () => {
            const add = document.querySelector('#sec-trips button.wb-add[data-waybill-form-kind-param="trip"]');
            const pause = () => new Promise((resolve) => setTimeout(resolve, 300));
            const address = 'ОченьДлинныйАдресБезПробелов'.repeat(12);
            for (let index = 0; index < 2; index++) {
                add.click();
                await pause();
                const row = document.querySelectorAll('#trip-rows [data-waybill-form-target~="tripRow"]')[index];
                for (const [field, value] of [['city', address + index], ['distance', '123']]) {
                    const input = row.querySelector('[name$="[' + field + ']"]');
                    input.value = value;
                    input.dispatchEvent(new Event('input', { bubbles: true }));
                }
            }
            window.longAddress = address;
        })()`, awaitPromise: true });
        for (const width of [320, 390, 768, 991, 992, 1200, 1440]) {
            await send('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: width < 500 });
            await delay(150);
            for (const theme of ['light', 'dark']) {
                const measurement = await send('Runtime.evaluate', { expression: `JSON.stringify((() => {
                    document.documentElement.dataset.bsTheme = ${JSON.stringify(theme)};
                    const row = document.querySelectorAll('#trip-rows [data-waybill-form-target~="tripRow"]')[1];
                    const trip = row.querySelector('.wb-trip');
                    trip.open = false;
                    const rect = (element) => {
                        const { left, right, top, bottom, width } = element.getBoundingClientRect();
                        return { left, right, top, bottom, width };
                    };
                    const left = rect(document.querySelector('.wb-left'));
                    const right = rect(document.querySelector('.wb-right'));
                    const rightContent = rect(document.querySelector('.wb-right > :last-child'));
                    const leftContent = rect(document.querySelector('.wb-left > :first-child'));
                    const summary = rect(row.querySelector('summary'));
                    const distance = rect(row.querySelector('.wb-trip-dist'));
                    const badge = rect(row.querySelector('.wb-badge'));
                    const closedText = row.querySelector('[data-role="destination"]');
                    const truncated = closedText.scrollWidth > closedText.clientWidth;
                    const menuButton = row.querySelector('.wb-trip-menu button');
                    menuButton.click();
                    const menu = row.querySelector('.dropdown-menu');
                    const menuVisible = menu.classList.contains('show') && rect(menu).width > 0;
                    menuButton.click();
                    trip.open = true;
                    const texts = Array.from(row.querySelectorAll('summary [data-role="departure"], summary [data-role="destination"]'));
                    return {
                        clientWidth: document.documentElement.clientWidth, scrollWidth: document.documentElement.scrollWidth,
                        left, right, rightContent, leftContent, summary, distance, badge, truncated, menuVisible,
                        open: trip.open,
                        addresses: texts.map((text) => ({
                            full: text.textContent.includes(window.longAddress),
                            clipped: text.scrollWidth > text.clientWidth + 1,
                            whiteSpace: getComputedStyle(text).whiteSpace,
                            bounds: rect(text),
                        })),
                        distanceValue: row.querySelector('[name$="[distance]"]').value,
                        cityValue: row.querySelector('[name$="[city]"]').value,
                        overflowing: Array.from(document.querySelectorAll('body *')).map((element) => {
                            const bounds = rect(element);
                            const style = getComputedStyle(element);
                            return { tag: element.tagName, class: element.className, id: element.id, bounds, overflow: style.overflow, scrollWidth: element.scrollWidth, clientWidth: element.clientWidth };
                        }).filter((element) => element.bounds.width && element.bounds.right > document.documentElement.clientWidth + 1),
                    };
                })())`, returnByValue: true });
                const layout = JSON.parse(measurement.result.value);
                const label = `${width}px ${theme}: ${JSON.stringify(layout)}`;
                assert.ok(layout.scrollWidth <= layout.clientWidth + 1, label);
                assert.ok(layout.summary.left >= layout.left.left - 1 && layout.summary.right <= layout.left.right + 1, label);
                if (width >= 992) assert.ok(layout.summary.right <= layout.right.left + 1, label);
                else assert.ok(layout.rightContent.bottom <= layout.leftContent.top + 1, label);
                for (const element of [layout.distance, layout.badge]) {
                    assert.ok(element.width > 0 && element.left >= layout.summary.left - 1 && element.right <= layout.summary.right + 1, label);
                }
                assert.equal(layout.truncated, true, label);
                assert.equal(layout.menuVisible, true, label);
                assert.equal(layout.open, true, label);
                assert.equal(layout.addresses.length, 2, label);
                for (const address of layout.addresses) {
                    assert.ok(address.full && !address.clipped && address.whiteSpace === 'normal', label);
                    assert.ok(address.bounds.right <= layout.summary.right + 1, label);
                }
                assert.equal(layout.distanceValue, '123', label);
                assert.equal(layout.cityValue, `${'ОченьДлинныйАдресБезПробелов'.repeat(12)}1`, label);
            }
        }

        await openRealMarkup('creating');
        await send('Runtime.evaluate', { expression: `(async () => {
            document.dispatchEvent(new Event('DOMContentLoaded'));
            await new Promise((resolve) => setTimeout(resolve, 100));
            const form = document.querySelector('#waybill-form');
            const controller = window.Stimulus.getControllerForElementAndIdentifier(form, 'waybill-form');
            controller.consumptionRateValue = '10';
            controller.initialFuelValue = '30';
            controller.legacyRefuelingTotalValue = '180';
            controller.fuelRemainingTarget.value = '20';
            controller.endTarget.value = '2100';
            controller.refreshFuelNorm();
        })()`, awaitPromise: true });

        let fuelNormEvaluation = await send('Runtime.evaluate', { expression: `(async () => {
            document.documentElement.dataset.bsTheme = 'light';
            const pause = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
            const button = document.querySelector('[data-bs-target="#sec-refuel"]');
            if (!button.classList.contains('active')) {
                await new Promise((resolve) => {
                    button.addEventListener('shown.bs.tab', resolve, { once: true });
                    window.bootstrap.Tab.getOrCreateInstance(button).show();
                });
            }
            const indicator = document.querySelector('[data-waybill-form-target="odometerNormIndicator"]');
            const fuel = document.querySelector('[data-waybill-form-target="fuelNormValue"]');
            const field = document.querySelector('#odometerEnd');
            const instance = window.bootstrap.Tooltip.getInstance(indicator);
            const first = {
                indicatorText: indicator.querySelector('[data-waybill-form-target="odometerNormValue"]').textContent,
                fuelText: fuel.textContent,
                indicatorClass: indicator.className,
                fuelClass: fuel.className,
                fieldClass: field.className,
                tabIndex: indicator.tabIndex,
                trigger: instance ? instance._config.trigger : '',
            };
            indicator.focus();
            const focused = document.activeElement === indicator;
            instance?.show();
            await pause(250);
            const tooltip = document.querySelector('.tooltip.show');
            const over = {
                text: tooltip?.querySelector('.tooltip-inner')?.textContent ?? '',
                inBody: tooltip?.parentElement === document.body,
                visible: Boolean(tooltip && tooltip.getBoundingClientRect().width > 0),
            };
            const controller = window.Stimulus.getControllerForElementAndIdentifier(document.querySelector('#waybill-form'), 'waybill-form');
            controller.endTarget.value = '2000';
            controller.refreshFuelNorm();
            await pause(250);
            const updatedTooltip = document.querySelector('.tooltip.show');
            const equal = {
                indicatorClass: indicator.className,
                fuelClass: fuel.className,
                aria: indicator.getAttribute('aria-label'),
                text: updatedTooltip?.querySelector('.tooltip-inner')?.textContent ?? '',
            };
            document.documentElement.dataset.bsTheme = 'dark';
            instance?.hide();
            await pause(300);
            instance?.show();
            await pause(250);
            const darkTooltip = document.querySelector('.tooltip.show');
            const dark = {
                text: darkTooltip?.querySelector('.tooltip-inner')?.textContent ?? '',
                inBody: darkTooltip?.parentElement === document.body,
                visible: Boolean(darkTooltip && darkTooltip.getBoundingClientRect().width > 0),
            };
            instance?.hide();
            await pause(300);
            return JSON.stringify({
                first,
                focused,
                over,
                equal,
                dark,
                sameInstance: instance === window.bootstrap.Tooltip.getInstance(indicator),
            });
        })()`, awaitPromise: true, returnByValue: true });
        fuelNormEvaluation = JSON.parse(fuelNormEvaluation.result.value);
        assert.deepEqual(fuelNormEvaluation.first, {
            indicatorText: '≈ 2 000 км',
            fuelText: '≈ 2 000 км',
            indicatorClass: 'wb-norm wb-norm--over',
            fuelClass: 'wb-summary-v wb-norm-value wb-norm--over',
            fieldClass: 'wb-readout-input',
            tabIndex: 0,
            trigger: 'hover focus',
        }, 'Both fuel norm readouts use the same value, comparison state and accessible trigger');
        assert.equal(fuelNormEvaluation.focused, true, 'The fuel norm indicator is focusable');
        assert.equal(fuelNormEvaluation.sameInstance, true, 'The fuel norm tooltip reuses the shared instance');
        assert.equal(fuelNormEvaluation.over.inBody, true, 'The fuel norm tooltip is rendered outside the form containers');
        assert.equal(fuelNormEvaluation.over.visible, true, 'The fuel norm tooltip is visible');
        assert.ok(fuelNormEvaluation.over.text.includes('По норме топлива: ≈ 2 000 км'), fuelNormEvaluation.over.text);
        assert.ok(fuelNormEvaluation.over.text.includes('выше расчётного на 100 км'), fuelNormEvaluation.over.text);
        assert.equal(fuelNormEvaluation.equal.indicatorClass, 'wb-norm wb-norm--ok');
        assert.ok(fuelNormEvaluation.equal.aria.includes('совпадает с расчётным'), fuelNormEvaluation.equal.aria);
        assert.ok(fuelNormEvaluation.equal.text.includes('совпадает с расчётным'), fuelNormEvaluation.equal.text);
        assert.equal(fuelNormEvaluation.dark.inBody, true, 'The fuel norm tooltip is visible in the dark theme outside the form');
        assert.equal(fuelNormEvaluation.dark.visible, true, 'The fuel norm tooltip is visible in the dark theme');
        assert.ok(fuelNormEvaluation.dark.text.includes('По норме топлива: ≈ 2 000 км'), fuelNormEvaluation.dark.text);

        for (const width of [320, 1440]) {
            await send('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: width < 500 });
            for (const theme of ['light', 'dark']) {
                const layoutEvaluation = await send('Runtime.evaluate', { expression: `JSON.stringify((() => {
                    document.documentElement.dataset.bsTheme = ${JSON.stringify(theme)};
                    const field = document.querySelector('#odometerEnd');
                    const indicator = document.querySelector('[data-waybill-form-target="odometerNormIndicator"]');
                    const fuel = document.querySelector('[data-waybill-form-target="fuelNormValue"]');
                    const fieldRect = field.getBoundingClientRect();
                    const indicatorRect = indicator.getBoundingClientRect();
                    const fuelRect = fuel.getBoundingClientRect();
                    const fieldStyle = getComputedStyle(field);
                    const indicatorStyle = getComputedStyle(indicator);
                    return {
                        scrollWidth: document.documentElement.scrollWidth,
                        clientWidth: document.documentElement.clientWidth,
                        sameRow: Math.abs(fieldRect.top - indicatorRect.top) <= 1,
                        sameHeight: Math.abs(fieldRect.height - indicatorRect.height) <= 1,
                        fieldFontSize: fieldStyle.fontSize,
                        indicatorFontSize: indicatorStyle.fontSize,
                        fieldWeight: fieldStyle.fontWeight,
                        fieldBackground: fieldStyle.backgroundColor,
                        fieldRadius: fieldStyle.borderRadius,
                        fieldClass: field.className,
                        fuelVisible: fuelRect.width > 0,
                        indicatorInsideViewport: indicatorRect.left >= 0 && indicatorRect.right <= document.documentElement.clientWidth,
                        state: indicator.querySelector('[data-waybill-form-target="odometerNormValue"]').textContent,
                    };
                })())`, returnByValue: true });
                const layout = JSON.parse(layoutEvaluation.result.value);
                const label = `Fuel norm ${width}px ${theme}: ${JSON.stringify(layout)}`;
                assert.ok(layout.scrollWidth <= layout.clientWidth, label);
                assert.equal(layout.sameHeight, true, label);
                assert.ok(layout.indicatorInsideViewport, label);
                assert.equal(layout.fuelVisible, true, label);
                assert.equal(layout.state, '≈ 2 000 км', label);
                assert.ok(parseFloat(layout.indicatorFontSize) < parseFloat(layout.fieldFontSize), label);
                assert.equal(layout.fieldClass, 'wb-readout-input', label);
                assert.equal(layout.fieldWeight, '600', label);
                assert.equal(layout.fieldBackground, 'rgba(255, 255, 255, 0.12)', label);
                assert.equal(layout.fieldRadius, '9px', label);
                if (width === 1440) assert.equal(layout.sameRow, true, label);
            }
        }

        const fuelEvents = await send('Runtime.evaluate', { expression: `(async () => {
            const pause = () => new Promise((resolve) => setTimeout(resolve, 50));
            const values = () => [
                document.querySelector('[data-waybill-form-target="fuelNormValue"]').textContent,
                document.querySelector('[data-waybill-form-target="odometerNormValue"]').textContent,
            ];
            const input = (element, value) => {
                element.value = value;
                element.dispatchEvent(new Event('input', { bubbles: true }));
            };
            document.querySelector('[data-waybill-form-kind-param="refueling"][data-action*="#add"]').click();
            await pause();
            const row = document.querySelector('[data-waybill-form-target="refuelingRow"]');
            const added = values();
            const quantity = row.querySelector('[name$="[quantity]"]');
            input(quantity, '1e1');
            const entered = values();
            input(quantity, '0');
            const zero = values();
            row.querySelector('[data-action*="#remove"]').click();
            const removed = values();
            input(document.querySelector('#fuelRemaining'), '10');
            input(document.querySelector('#odometerEnd'), '2200');
            const changed = values();
            const over = document.querySelector('[data-waybill-form-target="odometerNormIndicator"]').classList.contains('wb-norm--over');
            return JSON.stringify({ added, entered, zero, removed, changed, over });
        })()`, awaitPromise: true, returnByValue: true });
        assert.deepEqual(JSON.parse(fuelEvents.result.value), {
            added: ['—', '—'],
            entered: ['≈ 300 км', '≈ 300 км'],
            zero: ['—', '—'],
            removed: ['≈ 2 000 км', '≈ 2 000 км'],
            changed: ['≈ 2 100 км', '≈ 2 100 км'],
            over: true,
        }, 'Real input and add/remove events update both fuel norm readouts');

        await openRealMarkup('creating');
        let evaluation = await send('Runtime.evaluate', { expression: `JSON.stringify({
            errors: window.realMarkupErrors,
            form: Boolean(window.Stimulus.getControllerForElementAndIdentifier(document.querySelector('#waybill-form'), 'waybill-form')),
            selection: Boolean(window.Stimulus.getControllerForElementAndIdentifier(document.querySelector('.wb-sheet-screen'), 'destination-selection')),
            modal: Boolean(document.querySelector('#destinationSelectionModal')),
        })`, returnByValue: true });
        let realState = JSON.parse(evaluation.result.value);
        assert.deepEqual(realState, { errors: [], form: true, selection: true, modal: true }, 'Real creating Twig markup connects all controllers');

        await send('Runtime.evaluate', { expression: `(async () => {
            const modal = document.querySelector('#destinationSelectionModal');
            const list = modal.querySelector('[data-destination-selection-target="list"]');
            const source = list.querySelector('.wb-select-row');
            for (let index = 2; index < 42; index++) {
                const row = source.cloneNode(true);
                row.dataset.destinationIndex = String(index);
                list.append(row);
            }
            const shown = new Promise((resolve) => modal.addEventListener('shown.bs.modal', resolve, { once: true }));
            document.querySelector('[data-action="click->destination-selection#open"]').click();
            await shown;
        })()`, awaitPromise: true });
        for (const width of [320, 390, 768, 1200]) {
            await send('Emulation.setDeviceMetricsOverride', { width, height: 700, deviceScaleFactor: 1, mobile: width < 500 });
            for (const theme of ['light', 'dark']) {
                const measurement = await send('Runtime.evaluate', { expression: `JSON.stringify((() => {
                    document.documentElement.dataset.bsTheme = ${JSON.stringify(theme)};
                    const modal = document.querySelector('#destinationSelectionModal');
                    const content = modal.querySelector('.modal-content').getBoundingClientRect();
                    const footer = modal.querySelector('.modal-footer').getBoundingClientRect();
                    const list = modal.querySelector('.wb-select-list');
                    return {
                        left: content.left, right: content.right, top: content.top, bottom: content.bottom,
                        footerBottom: footer.bottom, width: window.innerWidth, height: window.innerHeight,
                        listHeight: list.clientHeight, listScrollHeight: list.scrollHeight,
                    };
                })())`, returnByValue: true });
                const layout = JSON.parse(measurement.result.value);
                const label = `Модалка ${width}px ${theme}: ${JSON.stringify(layout)}`;
                assert.ok(layout.left >= -1 && layout.right <= layout.width + 1, label);
                assert.ok(layout.top >= -1 && layout.bottom <= layout.height + 1 && layout.footerBottom <= layout.height + 1, label);
                assert.ok(layout.listHeight > 0 && layout.listScrollHeight > layout.listHeight, label);
            }
        }

        await openRealMarkup('creating');

        await send('Runtime.evaluate', { expression: `(async () => {
            const modal = document.querySelector('#destinationSelectionModal');
            const waitFor = (event) => new Promise((resolve) => modal.addEventListener(event, resolve, { once: true }));
            const shown = waitFor('shown.bs.modal');
            document.querySelector('[data-action="click->destination-selection#open"]').click();
            await shown;
            modal.querySelector('[data-action="click->destination-selection#clearAll"]').click();
            window.selectionWasCleared = Array.from(modal.querySelectorAll('.wb-select-row input')).every((box) => !box.checked);
            modal.querySelector('[data-action="click->destination-selection#selectAll"]').click();
            const hidden = waitFor('hidden.bs.modal');
            document.querySelector('#destinationSelectionModal [data-action="click->destination-selection#apply"]').click();
            await hidden;
        })()`, awaitPromise: true });
        evaluation = await send('Runtime.evaluate', { expression: `JSON.stringify({
            mode: document.querySelector('input[name="destinationSelectionMode"]').value,
            selectionWasCleared: window.selectionWasCleared,
            errors: window.realMarkupErrors,
        })`, returnByValue: true });
        assert.deepEqual(JSON.parse(evaluation.result.value), { mode: 'all', selectionWasCleared: true, errors: [] }, 'Explicit apply saves the current selection');

        await send('Runtime.evaluate', { expression: `(async () => {
            const modal = document.querySelector('#destinationSelectionModal');
            const waitFor = (event) => new Promise((resolve) => modal.addEventListener(event, resolve, { once: true }));
            const open = document.querySelector('[data-action="click->destination-selection#open"]');
            let shown = waitFor('shown.bs.modal');
            open.click();
            await shown;
            document.querySelector('#destinationSelectionModal [data-action="click->destination-selection#clearAll"]').click();
            let hidden = waitFor('hidden.bs.modal');
            document.querySelector('#destinationSelectionModal [data-bs-dismiss="modal"]').click();
            await hidden;
            window.realSelectionAfterCancel = document.querySelector('input[name="destinationSelectionMode"]').value;
            shown = waitFor('shown.bs.modal');
            open.click();
            await shown;
            window.realSelectionAfterReopen = Array.from(document.querySelectorAll('#destinationSelectionModal .wb-select-row input')).every((box) => box.checked);
            document.querySelector('#destinationSelectionModal [data-action="click->destination-selection#clearAll"]').click();
            const search = document.querySelector('#destinationSelectionModal [data-destination-selection-target="search"]');
            search.value = 'нет такой точки';
            search.dispatchEvent(new Event('input', { bubbles: true }));
            window.realSelectionEmpty = !document.querySelector('#destinationSelectionModal [data-destination-selection-target="empty"]').hidden;
            search.value = 'ВТОРАЯ';
            search.dispatchEvent(new Event('input', { bubbles: true }));
            document.querySelector('#destinationSelectionModal [data-action="click->destination-selection#selectVisible"]').click();
            hidden = waitFor('hidden.bs.modal');
            document.querySelector('#destinationSelectionModal [data-action="click->destination-selection#apply"]').click();
            await hidden;
        })()`, awaitPromise: true });
        evaluation = await send('Runtime.evaluate', { expression: `JSON.stringify({
            errors: window.realMarkupErrors,
            cancelled: window.realSelectionAfterCancel,
            reopened: window.realSelectionAfterReopen,
            empty: window.realSelectionEmpty,
            mode: document.querySelector('input[name="destinationSelectionMode"]').value,
            indexes: document.querySelector('input[name="destinationSelection"]').value,
            card: document.querySelector('[data-destination-selection-target="cardState"]').textContent,
            cardText: document.querySelector('.wb-autopick-selection').textContent,
            focus: document.activeElement === document.querySelector('[data-action="click->destination-selection#open"]'),
            secondId: document.querySelector('#destinationSelectionModal .wb-select-row:nth-child(2)').dataset.destinationId,
            focusElement: document.activeElement?.outerHTML?.slice(0, 400),
        })`, returnByValue: true });
        const { focusElement, cardText, secondId, ...selectionState } = JSON.parse(evaluation.result.value);
        assert.doesNotMatch(cardText, /Первая|Вторая/, 'The card does not list destination names');
        assert.deepEqual(selectionState, {
            errors: [], cancelled: 'all', reopened: true, empty: true,
            mode: 'include', indexes: JSON.stringify([secondId]), card: 'Выбрано 1 из 2', focus: true,
        }, `Real destination modal keeps draft semantics, search, compact selection and focus; active: ${focusElement}`);

        await openRealMarkup('creating');
        const stalePreview = await send('Runtime.evaluate', { expression: `(async () => {
            const screen = document.querySelector('.wb-sheet-screen');
            const form = document.querySelector('#waybill-form');
            const route = window.Stimulus.getControllerForElementAndIdentifier(screen, 'route-destination-modal');
            const waybill = window.Stimulus.getControllerForElementAndIdentifier(form, 'waybill-form');
            const list = document.querySelector('[data-destination-selection-target="list"]');
            const replacement = list.cloneNode(true);
            const replacementRows = replacement.querySelectorAll('.wb-select-row');
            replacementRows[0].remove();
            const remainingId = replacementRows[1].dataset.destinationId;
            form.querySelector('input[name="destinationSelectionMode"]').value = 'include';
            form.querySelector('input[name="destinationSelection"]').value = JSON.stringify([list.querySelector('.wb-select-row').dataset.destinationId]);
            form.querySelector('input[name="number"]').value = '741';
            form.querySelector('input[name="odometerEnd"]').value = '130';
            form.querySelector('#sec-trips button.wb-add[data-waybill-form-kind-param="trip"]').click();
            await new Promise(resolve => setTimeout(resolve, 300));
            const trips = form.querySelector('#trip-rows');
            trips.querySelector('input[name$="[distance]"]').value = '17';
            const originalTrips = trips.innerHTML;
            const calls = [];
            window.fetch = async (url, options) => {
                calls.push({ url: String(url), method: options.method || 'GET' });
                if (calls.length === 1) return { ok: false, json: async () => ({ error: 'destination_selection_outdated', message: 'Направление отсутствует.' }) };
                return { ok: true, json: async () => ({ result: 'success', data: {
                    html: route.listTarget.innerHTML, selectionHtml: replacement.innerHTML, count: 1,
                } }) };
            };
            const button = form.querySelector('[data-action="click->waybill-form#previewRoute"]');
            await waybill.previewRoute({ preventDefault() {}, currentTarget: button });
            const before = {
                count: list.querySelectorAll('.wb-select-row').length,
                number: form.querySelector('input[name="number"]').value,
                odometer: form.querySelector('input[name="odometerEnd"]').value,
                distance: trips.querySelector('input[name$="[distance]"]').value,
                tripsUnchanged: trips.innerHTML === originalTrips,
                notice: document.querySelector('.flash-messages').textContent.includes('Список направлений обновлён'),
            };
            const modal = document.querySelector('#destinationSelectionModal');
            const shown = new Promise(resolve => modal.addEventListener('shown.bs.modal', resolve, { once: true }));
            screen.querySelector('[data-action="click->destination-selection#open"]').click();
            await shown;
            modal.querySelector('[data-action="click->destination-selection#selectAll"]').click();
            const hidden = new Promise(resolve => modal.addEventListener('hidden.bs.modal', resolve, { once: true }));
            modal.querySelector('[data-action="click->destination-selection#apply"]').click();
            await hidden;
            return JSON.stringify({ before, calls, remainingId, mode: form.querySelector('input[name="destinationSelectionMode"]').value, errors: window.realMarkupErrors });
        })()`, awaitPromise: true, returnByValue: true });
        const staleState = JSON.parse(stalePreview.result.value);
        assert.deepEqual(staleState.before, { count: 1, number: '741', odometer: '130', distance: '17', tripsUnchanged: true, notice: true });
        assert.deepEqual(staleState.calls.map((call) => call.method), ['POST', 'GET']);
        assert.notEqual(staleState.remainingId, '');
        assert.equal(staleState.mode, 'all');
        assert.deepEqual(staleState.errors, []);

        for (const operation of ['add', 'update', 'delete']) {
            await openRealMarkup('creating');
            const response = await send('Runtime.evaluate', { expression: `(async () => {
                const screen = document.querySelector('.wb-sheet-screen');
                const route = window.Stimulus.getControllerForElementAndIdentifier(screen, 'route-destination-modal');
                const modal = document.querySelector('#destinationSelectionModal');
                const list = modal.querySelector('[data-destination-selection-target="list"]');
                const oldRows = Array.from(list.querySelectorAll('.wb-select-row'));
                oldRows[0].dataset.destinationId = 'first';
                oldRows[1].dataset.destinationId = 'second';
                const newList = list.cloneNode(true);
                const rows = Array.from(newList.querySelectorAll('.wb-select-row'));
                if (${JSON.stringify(operation)} === 'add') {
                    const added = rows[0].cloneNode(true);
                    added.dataset.destinationId = 'third';
                    added.dataset.destinationIndex = '2';
                    added.querySelector('strong').textContent = 'Третья';
                    newList.append(added);
                } else if (${JSON.stringify(operation)} === 'update') {
                    rows[1].querySelector('strong').textContent = 'Вторая изменена';
                } else {
                    rows[0].remove();
                    rows[1].dataset.destinationIndex = '0';
                }
                const count = newList.querySelectorAll('.wb-select-row').length;
                const form = document.querySelector('#waybill-form');
                const odometer = form.querySelector('input[name="odometerEnd"]');
                odometer.value = '456';
                let finish;
                window.fetch = () => new Promise((resolve) => { finish = resolve; });
                const request = route.send(document.querySelector('#routeDestinationModal form'), route.modalTarget);
                const shown = new Promise((resolve) => modal.addEventListener('shown.bs.modal', resolve, { once: true }));
                document.querySelector('[data-action="click->destination-selection#open"]').click();
                await shown;
                oldRows[0].querySelector('input').checked = false;
                oldRows[0].querySelector('input').dispatchEvent(new Event('change', { bubbles: true }));
                oldRows[1].querySelector('input').checked = true;
                oldRows[1].querySelector('input').focus();
                finish({ ok: true, status: 200, json: async () => ({ result: 'success', data: {
                    html: route.listTarget.innerHTML, selectionHtml: newList.innerHTML, signature: 'new-signature',
                    count, selectedCount: count, selectionMode: 'all', selectionJson: '[]',
                } }) });
                await request;
                const before = {
                    checks: Array.from(list.querySelectorAll('input[type="checkbox"]'), (box) => box.checked),
                    mode: form.querySelector('input[name="destinationSelectionMode"]').value,
                    card: screen.querySelector('[data-destination-selection-target="cardState"]').textContent,
                    notice: !modal.querySelector('[data-destination-selection-target="updateNotice"]').hidden,
                    disabled: modal.querySelector('[data-destination-selection-target="applyButton"]').disabled,
                    focus: document.activeElement === list.querySelector('[data-destination-id="second"] input'),
                    odometer: odometer.value,
                };
                modal.querySelector('[data-destination-selection-target="applyButton"]').click();
                return JSON.stringify({ before, after: {
                    mode: form.querySelector('input[name="destinationSelectionMode"]').value,
                    indexes: form.querySelector('input[name="destinationSelection"]').value,
                }, errors: window.realMarkupErrors });
            })()`, awaitPromise: true, returnByValue: true });
            const state = JSON.parse(response.result.value);
            const count = operation === 'add' ? 3 : operation === 'delete' ? 1 : 2;
            assert.deepEqual(state.before, {
                checks: operation === 'add' ? [false, true, false] : operation === 'delete' ? [true] : [false, true],
                mode: 'all', card: `Все ${count} ${count === 1 ? 'направление' : 'направления'}`, notice: true, disabled: false, focus: true, odometer: '456',
            }, `${operation}: draft survives without changing the applied selection`);
            if (operation === 'delete') assert.deepEqual(state.after, { mode: 'all', indexes: '[]' });
            else assert.deepEqual(state.after, { mode: 'include', indexes: '["second"]' });
            assert.deepEqual(state.errors, [], operation);
        }

        await openRealMarkup('creating');
        const recoveredSelection = await send('Runtime.evaluate', { expression: `(async () => {
            const screen = document.querySelector('.wb-sheet-screen');
            const route = window.Stimulus.getControllerForElementAndIdentifier(screen, 'route-destination-modal');
            const modal = document.querySelector('#destinationSelectionModal');
            const list = modal.querySelector('[data-destination-selection-target="list"]');
            const rows = Array.from(list.querySelectorAll('.wb-select-row'));
            rows[0].dataset.destinationId = 'first';
            rows[1].dataset.destinationId = 'second';
            const updated = list.cloneNode(true);
            const nextRows = updated.querySelectorAll('.wb-select-row');
            nextRows[0].before(nextRows[1]);
            updated.querySelectorAll('.wb-select-row').forEach((row, index) => { row.dataset.destinationIndex = String(index); });
            const form = document.querySelector('#waybill-form');
            let rejectSave, finishRefresh, refreshStarted;
            const refreshPending = new Promise((resolve) => { refreshStarted = resolve; });
            let calls = 0;
            window.fetch = () => {
                calls++;
                if (calls === 1) return new Promise((_resolve, reject) => { rejectSave = reject; });
                return new Promise((resolve) => { finishRefresh = resolve; refreshStarted(); });
            };
            const request = route.send(document.querySelector('#routeDestinationModal form'), route.modalTarget);
            const shown = new Promise((resolve) => modal.addEventListener('shown.bs.modal', resolve, { once: true }));
            document.querySelector('[data-action="click->destination-selection#open"]').click();
            await shown;
            rows[0].querySelector('input').checked = false;
            rejectSave(new Error('offline'));
            await refreshPending;
            rows[0].querySelector('input').checked = true;
            rows[1].querySelector('input').checked = false;
            rows[1].querySelector('input').dispatchEvent(new Event('change', { bubbles: true }));
            finishRefresh({ ok: true, status: 200, json: async () => ({ result: 'success', data: {
                html: route.listTarget.innerHTML, selectionHtml: updated.innerHTML, signature: 'recovered-signature',
                count: 2, selectedCount: 0, selectionMode: 'include', selectionJson: '[]',
            } }) });
            await request;
            const before = {
                checks: Array.from(list.querySelectorAll('input[type="checkbox"]'), (box) => box.checked),
                card: screen.querySelector('[data-destination-selection-target="cardState"]').textContent,
                notice: !modal.querySelector('[data-destination-selection-target="updateNotice"]').hidden,
            };
            modal.querySelector('[data-destination-selection-target="applyButton"]').click();
            return JSON.stringify({ before, after: {
                indexes: form.querySelector('input[name="destinationSelection"]').value,
            }, errors: window.realMarkupErrors });
        })()`, awaitPromise: true, returnByValue: true });
        assert.deepEqual(JSON.parse(recoveredSelection.result.value), {
            before: { checks: [false, true], card: 'Все 2 направления', notice: true },
            after: { indexes: '["first"]' }, errors: [],
        }, 'Network recovery keeps the open draft and does not confirm a changed route snapshot');

        await openRealMarkup('creating');
        const ambiguousSelection = await send('Runtime.evaluate', { expression: `(async () => {
            const screen = document.querySelector('.wb-sheet-screen');
            const route = window.Stimulus.getControllerForElementAndIdentifier(screen, 'route-destination-modal');
            const modal = document.querySelector('#destinationSelectionModal');
            const list = modal.querySelector('[data-destination-selection-target="list"]');
            const rows = Array.from(list.querySelectorAll('.wb-select-row'));
            rows.forEach((row) => { row.dataset.destinationId = 'duplicate'; });
            const updated = list.cloneNode(true);
            updated.querySelectorAll('.wb-select-row')[1].remove();
            const form = document.querySelector('#waybill-form');
            let finish;
            window.fetch = () => new Promise((resolve) => { finish = resolve; });
            const request = route.send(document.querySelector('#routeDestinationModal form'), route.modalTarget);
            const shown = new Promise((resolve) => modal.addEventListener('shown.bs.modal', resolve, { once: true }));
            document.querySelector('[data-action="click->destination-selection#open"]').click();
            await shown;
            rows[0].querySelector('input').checked = false;
            rows[1].querySelector('input').checked = true;
            finish({ ok: true, status: 200, json: async () => ({ result: 'success', data: {
                html: route.listTarget.innerHTML, selectionHtml: updated.innerHTML, signature: 'new-signature',
                count: 1, selectedCount: 1, selectionMode: 'all', selectionJson: '[]',
            } }) });
            await request;
            const apply = modal.querySelector('[data-destination-selection-target="applyButton"]');
            const before = {
                checks: Array.from(list.querySelectorAll('input[type="checkbox"]'), (box) => box.checked),
                disabled: apply.disabled,
                notice: modal.querySelector('[data-destination-selection-target="noticeMessage"]').textContent,
            };
            modal.querySelector('[data-destination-selection-target="refreshButton"]').click();
            const after = {
                checks: Array.from(list.querySelectorAll('input[type="checkbox"]'), (box) => box.checked),
                disabled: apply.disabled,
                previous: modal.querySelector('[data-destination-selection-target="previousSelection"]').textContent,
                previousHidden: modal.querySelector('[data-destination-selection-target="previousContainer"]').hidden,
                previousOpen: modal.querySelector('[data-destination-selection-target="previousContainer"]').open,
                previousMaxHeight: getComputedStyle(modal.querySelector('[data-destination-selection-target="previousSelection"]')).maxHeight,
            };
            list.querySelector('input[type="checkbox"]').checked = true;
            apply.click();
            return JSON.stringify({ before, after, mode: form.querySelector('input[name="destinationSelectionMode"]').value, errors: window.realMarkupErrors });
        })()`, awaitPromise: true, returnByValue: true });
        const ambiguous = JSON.parse(ambiguousSelection.result.value);
        assert.deepEqual(ambiguous.before.checks, [false, true]);
        assert.equal(ambiguous.before.disabled, true);
        assert.match(ambiguous.before.notice, /однозначно перенести отметки нельзя/);
        assert.deepEqual(ambiguous.after.checks, [false]);
        assert.equal(ambiguous.after.disabled, false);
        assert.match(ambiguous.after.previous, /Вторая.*выбрано/);
        assert.equal(ambiguous.after.previousHidden, false);
        assert.equal(ambiguous.after.previousOpen, false);
        assert.equal(ambiguous.after.previousMaxHeight, '220px');
        assert.equal(ambiguous.mode, 'all');
        assert.deepEqual(ambiguous.errors, []);

        await openRealMarkup('creating', '#trips');
        await send('Runtime.evaluate', { expression: `document.querySelector('#sec-trips button.wb-add[data-waybill-form-kind-param="trip"]').click()` });
        await delay(600);
        await send('Runtime.evaluate', { expression: `(async () => {
            const pause = () => new Promise((resolve) => setTimeout(resolve, 300));
            const input = (row, field, value) => {
                const control = row.querySelector('[name$="[' + field + ']"]');
                control.value = value;
                control.dispatchEvent(new Event('input', { bubbles: true }));
            };
            for (const [name, value] of [['from', '2026-01-01'], ['to', '2026-01-31']]) {
                const control = document.querySelector('[name="' + name + '"]');
                control.value = value;
                control.dispatchEvent(new Event('input', { bubbles: true }));
            }
            const target = document.querySelector('#odometerEnd');
            target.value = '150';
            target.dispatchEvent(new Event('input', { bubbles: true }));
            let rows = Array.from(document.querySelectorAll('#trip-rows [data-waybill-form-target~="tripRow"]'));
            input(rows[0], 'date', '2026-01-10');
            input(rows[0], 'distance', '10');
            document.querySelector('#sec-trips button.wb-add[data-waybill-form-kind-param="trip"]').click();
            await new Promise((resolve) => setTimeout(resolve, 700));
            rows = Array.from(document.querySelectorAll('#trip-rows [data-waybill-form-target~="tripRow"]'));
            input(rows[1], 'distance', '20');
            rows[1].querySelector('[name$="[origin]"]').value = 'automatic';
            input(rows[1], 'date', '2026-01-10');
            window.realSameDayState = {
                groups: document.querySelectorAll('#trip-rows > .wb-day-head').length,
                stacks: document.querySelectorAll('.wb-timeline-stack').length,
                dots: document.querySelectorAll('.wb-timeline-stack .wb-timeline-dot').length,
                sum: document.querySelector('.wb-day-sum').textContent,
            };
            const secondDate = rows[1].querySelector('[name$="[date]"]');
            const visibleDate = secondDate.closest('[data-controller~="date-picker"]').querySelector('[data-date-picker-target="display"]');
            visibleDate.focus();
            window.realTimelineFocusBeforeInput = document.activeElement === visibleDate;
            input(rows[1], 'date', '2026-01-11');
            await pause();
            window.realTimelineFocusElement = visibleDate;
            window.realTimelineActiveAfterInput = { tag: document.activeElement?.tagName, id: document.activeElement?.id };
            window.realTimelineFocusPreserved = document.activeElement === visibleDate;
            document.querySelectorAll('.wb-timeline-stack')[1].focus();
        })()`, awaitPromise: true });
        evaluation = await send('Runtime.evaluate', { expression: `JSON.stringify((() => {
            const rows = Array.from(document.querySelectorAll('#trip-rows [data-waybill-form-target~="tripRow"]'));
            return {
                errors: window.realMarkupErrors,
                groups: Array.from(document.querySelectorAll('#trip-rows > .wb-day-head')).map((group) => ({
                    day: group.dataset.day,
                    label: group.querySelector('.wb-day-date').textContent,
                    sum: group.querySelector('.wb-day-sum').textContent,
                    trips: Number(group.dataset.tripCount),
                })),
                order: rows.map((row) => row.querySelector('[name$="[distance]"]').value),
                count: document.querySelector('[data-waybill-form-target="tripCount"]').textContent,
                timelineCount: document.querySelector('[data-waybill-form-target="timelineTripCount"]').textContent,
                dots: document.querySelectorAll('.wb-timeline-stack').length,
                kinds: [document.querySelectorAll('.wb-timeline-dot--manual').length, document.querySelectorAll('.wb-timeline-dot--auto').length],
                sameDay: window.realSameDayState,
                selectedDay: document.querySelector('[data-waybill-form-target="timelineDayInfo"]').textContent,
                focus: window.realTimelineFocusPreserved,
                open: rows[1].querySelector('details').open,
                remaining: document.querySelector('[data-waybill-form-target="autopickRemaining"]').textContent,
                width: document.querySelector('[data-waybill-form-target="autopickBarFill"]').style.width,
                meter: document.querySelector('[data-waybill-form-target="autopickBar"]').getAttribute('aria-label'),
            };
        })())`, returnByValue: true });
        realState = JSON.parse(evaluation.result.value);
        if (!realState.focus) {
            const active = await send('Runtime.evaluate', { expression: `JSON.stringify({
                active: window.realTimelineActiveAfterInput,
                focusedBeforeInput: window.realTimelineFocusBeforeInput,
                expected: window.realTimelineFocusElement?.outerHTML,
                connected: window.realTimelineFocusElement?.isConnected,
                display: getComputedStyle(window.realTimelineFocusElement).display,
                visibility: getComputedStyle(window.realTimelineFocusElement).visibility,
                bounds: window.realTimelineFocusElement?.getBoundingClientRect().toJSON(),
                tab: window.realTimelineFocusElement?.closest('.tab-pane')?.className,
                hiddenAncestor: window.realTimelineFocusElement?.closest('[hidden], [inert]')?.outerHTML.slice(0, 300),
                detailsOpen: window.realTimelineFocusElement?.closest('details')?.open,
            })`, returnByValue: true });
            assert.fail(`Focus was not preserved: ${active.result.value}`);
        }
        assert.deepEqual(realState, {
            errors: [],
            groups: [
                { day: '2026-01-10', label: '10 января', sum: '10 км', trips: 1 },
                { day: '2026-01-11', label: '11 января', sum: '20 км', trips: 1 },
            ],
            order: ['10', '20'], count: '2', timelineCount: '2', dots: 2, kinds: [2, 2],
            sameDay: { groups: 1, stacks: 1, dots: 2, sum: '30 км' },
            selectedDay: '11 янв · автоматических: 1', focus: true, open: true,
            remaining: '20 км', width: '60%', meter: 'Поездки: 30 км из 50 км. Осталось 20 км',
        }, 'Real Twig timeline and journal regroup without losing order, values, focus or open state');

        // Дни без поездок на общей шкале: фон из тех же полей формы, доступные подписи и конфликт с поездкой.
        await send('Runtime.evaluate', { expression: `(() => {
            const pause = (milliseconds = 150) => new Promise((resolve) => setTimeout(resolve, milliseconds));
            window.absenceTimeline = {
                pause,
                write(field, value) {
                    const control = document.querySelector('#absence-rows [name$="[' + field + ']"]');
                    control.value = value;
                    control.dispatchEvent(new Event('input', { bubbles: true }));
                    control.dispatchEvent(new Event('change', { bubbles: true }));
                },
                period(name, value) {
                    const control = document.querySelector('[name="' + name + '"]');
                    control.value = value;
                    control.dispatchEvent(new Event('input', { bubbles: true }));
                },
                band() {
                    const band = document.querySelector('.wb-timeline-absence');
                    if (!band) return null;
                    return {
                        from: band.dataset.from,
                        to: band.dataset.to,
                        left: Number.parseFloat(band.style.left),
                        width: Number.parseFloat(band.style.width),
                        label: band.getAttribute('aria-label'),
                        title: band.title,
                        role: band.getAttribute('role'),
                        focusable: band.tabIndex === 0,
                        clipped: band.classList.contains('wb-timeline-absence--clipped'),
                        conflict: band.classList.contains('wb-timeline-absence--conflict'),
                        height: Math.round(band.getBoundingClientRect().height),
                    };
                },
                read() {
                    const track = document.querySelector('[data-waybill-form-target="timelineTrack"]');
                    return JSON.stringify({
                        count: document.querySelectorAll('.wb-timeline-absence').length,
                        band: window.absenceTimeline.band(),
                        caption: document.querySelector('[data-waybill-form-target="timelineAbsences"]').textContent,
                        stacks: Array.from(document.querySelectorAll('.wb-timeline-stack')).map((stack) => ({
                            day: stack.dataset.day,
                            conflict: stack.classList.contains('wb-timeline-stack--conflict'),
                            label: stack.getAttribute('aria-label'),
                        })),
                        trackHeight: Math.round(track.getBoundingClientRect().height),
                        trackWidth: Math.round(track.getBoundingClientRect().width),
                        focusedDay: document.activeElement?.dataset?.day ?? '',
                        focusInsideTrack: track.contains(document.activeElement),
                        info: document.querySelector('[data-waybill-form-target="timelineDayInfo"]').textContent,
                        errors: window.realMarkupErrors,
                    });
                },
                swatch() {
                    const style = getComputedStyle(document.querySelector('.wb-timeline-absence-swatch'));
                    return JSON.stringify({
                        background: style.backgroundImage,
                        borderColor: style.borderBottomColor,
                        width: style.width,
                        height: style.height,
                    });
                },
            };
        })()` });
        const readTimeline = async (expression) => {
            const evaluation = await send('Runtime.evaluate', {
                expression: `(async () => { ${expression}; return window.absenceTimeline.read(); })()`,
                awaitPromise: true,
                returnByValue: true,
            });
            assert.equal(evaluation.exceptionDetails, undefined, JSON.stringify(evaluation.exceptionDetails));

            return JSON.parse(evaluation.result.value);
        };

        await send('Runtime.evaluate', { expression: `(async () => {
            document.querySelector('#sec-absences [data-waybill-form-kind-param="absence"]').click();
            await window.absenceTimeline.pause();
            window.absenceTimeline.write('from', '2026-01-05');
            window.absenceTimeline.write('to', '2026-01-07');
        })()`, awaitPromise: true, returnByValue: true });
        let absenceState = await readTimeline('void 0');
        assert.equal(absenceState.errors.length, 0, JSON.stringify(absenceState.errors));
        assert.equal(absenceState.count, 1, JSON.stringify(absenceState));
        assert.deepEqual([absenceState.band.from, absenceState.band.to], ['2026-01-05', '2026-01-07']);
        assert.ok(Math.abs(absenceState.band.left - 11.667) < 0.02, JSON.stringify(absenceState.band));
        assert.ok(Math.abs(absenceState.band.width - 10) < 0.02, JSON.stringify(absenceState.band));
        assert.equal(absenceState.band.label, 'Период без поездок: 05.01.2026–07.01.2026');
        assert.equal(absenceState.band.title, absenceState.band.label);
        assert.equal(absenceState.band.role, 'img');
        assert.equal(absenceState.band.focusable, true);
        assert.equal(absenceState.band.clipped, false);
        assert.equal(absenceState.band.conflict, false);
        assert.equal(absenceState.band.height, absenceState.trackHeight, 'отсутствие занимает всю высоту шкалы');
        assert.equal(absenceState.caption, 'Без поездок: 05.01.2026–07.01.2026.');
        assert.ok(absenceState.trackWidth > 100, JSON.stringify(absenceState));
        const swatch = JSON.parse((await send('Runtime.evaluate', { expression: 'window.absenceTimeline.swatch()', returnByValue: true })).result.value);
        assert.match(swatch.background, /repeating-linear-gradient/, JSON.stringify(swatch));
        assert.notEqual(swatch.borderColor, 'rgba(0, 0, 0, 0)', JSON.stringify(swatch));

        absenceState = await readTimeline(`window.absenceTimeline.write('to', '2026-01-11')`);
        assert.equal(absenceState.band.conflict, true, JSON.stringify(absenceState.band));
        assert.equal(absenceState.band.label, 'Период без поездок: 05.01.2026–11.01.2026 · пересечение с поездкой: 10.01.2026, 11.01.2026');
        assert.equal(absenceState.caption, 'Без поездок: 05.01.2026–11.01.2026 — пересечение с поездкой.');
        assert.equal(absenceState.stacks.length, 2, 'поездки не скрываются отсутствием');
        for (const stack of absenceState.stacks) {
            assert.equal(stack.conflict, true, JSON.stringify(stack));
            assert.match(stack.label, /день отмечен как без поездок/, JSON.stringify(stack));
        }

        absenceState = await readTimeline(`window.absenceTimeline.write('from', '2026-01-12'); window.absenceTimeline.write('to', '2026-01-10')`);
        assert.equal(absenceState.count, 0, 'обратный период не рисуется вымышленной полосой');
        assert.equal(absenceState.caption, 'Не показаны: 1 период с неполными или обратными датами.');
        assert.deepEqual(absenceState.stacks.map((stack) => stack.conflict), [false, false]);

        absenceState = await readTimeline(`window.absenceTimeline.write('from', '2025-12-28'); window.absenceTimeline.write('to', '2026-01-03')`);
        assert.equal(absenceState.band.clipped, true, JSON.stringify(absenceState.band));
        assert.ok(Math.abs(absenceState.band.left) < 0.01, JSON.stringify(absenceState.band));
        assert.ok(Math.abs(absenceState.band.width - 8.333) < 0.02, JSON.stringify(absenceState.band));
        assert.equal(absenceState.band.label, 'Период без поездок: 28.12.2025–03.01.2026 · в границах листа: 01.01.2026–03.01.2026');
        assert.equal(absenceState.caption, 'Без поездок: 28.12.2025–03.01.2026 (в границах листа 01.01.2026–03.01.2026).');

        absenceState = await readTimeline(`
            window.absenceTimeline.period('from', '2026-01-02');
            await window.absenceTimeline.pause(60);
        `);
        assert.deepEqual([absenceState.band.from, absenceState.band.to], ['2026-01-02', '2026-01-03'], 'полоса обрезана по границам листа');
        assert.equal(absenceState.band.label, 'Период без поездок: 28.12.2025–03.01.2026 · в границах листа: 02.01.2026–03.01.2026');
        assert.equal(absenceState.caption, 'Без поездок: 28.12.2025–03.01.2026 (в границах листа 02.01.2026–03.01.2026).');
        absenceState = await readTimeline(`
            window.absenceTimeline.period('from', '2026-01-01');
            await window.absenceTimeline.pause(60);
            window.absenceTimeline.write('from', '2026-01-05');
            window.absenceTimeline.write('to', '2026-01-07');
            await window.absenceTimeline.pause(60);
            document.querySelector('.wb-timeline-stack[data-day="2026-01-10"]').focus();
        `);
        assert.equal(absenceState.focusedDay, '2026-01-10');
        const focusedBefore = absenceState.info;
        absenceState = await readTimeline(`window.absenceTimeline.write('to', '2026-01-08')`);
        assert.equal(absenceState.band.to, '2026-01-08');
        assert.ok(Math.abs(absenceState.band.width - 13.333) < 0.03, JSON.stringify(absenceState.band));
        assert.equal(absenceState.focusInsideTrack, true, 'фокус на шкале сохраняется при перерисовке');
        assert.equal(absenceState.focusedDay, '2026-01-10');
        assert.equal(absenceState.info, focusedBefore, 'выбор дня поездки сохраняется при перерисовке');

        absenceState = await readTimeline(`
            window.absenceTimeline.period('from', '2026-01-10');
            window.absenceTimeline.period('to', '2026-01-10');
            await window.absenceTimeline.pause(60);
            window.absenceTimeline.write('from', '2026-01-10');
            window.absenceTimeline.write('to', '2026-01-10');
        `);
        assert.equal(absenceState.count, 1, JSON.stringify(absenceState));
        assert.deepEqual([absenceState.band.left, absenceState.band.width], [0, 100], 'однодневный лист занимает всю ширину');
        assert.equal(absenceState.band.conflict, true, JSON.stringify(absenceState.band));
        assert.equal(absenceState.band.label, 'Период без поездок: 10.01.2026 · пересечение с поездкой: 10.01.2026');
        assert.equal(absenceState.caption, 'Без поездок: 10.01.2026 — пересечение с поездкой.');
        absenceState = await readTimeline(`
            window.absenceTimeline.period('from', '2026-01-01');
            window.absenceTimeline.period('to', '2026-01-31');
            await window.absenceTimeline.pause(60);
            window.absenceTimeline.write('from', '2026-01-05');
            window.absenceTimeline.write('to', '2026-01-07');
        `);
        assert.equal(absenceState.band.from, '2026-01-05', JSON.stringify(absenceState));

        absenceState = await readTimeline(`
            document.querySelector('#absence-rows [data-action="click->waybill-form#remove"]').click();
            await window.absenceTimeline.pause(60);
        `);
        assert.equal(absenceState.count, 0, 'удаление периода убирает фон');
        assert.equal(absenceState.caption, '');
        assert.deepEqual(absenceState.stacks.map((stack) => stack.conflict), [false, false]);
        assert.equal(absenceState.errors.length, 0, JSON.stringify(absenceState.errors));

        await send('Runtime.evaluate', { expression: `(() => {
            const row = document.querySelectorAll('#trip-rows [data-waybill-form-target~="tripRow"]')[1];
            const distance = row.querySelector('[name$="[distance]"]');
            distance.value = '';
            distance.dispatchEvent(new Event('input', { bubbles: true }));
        })()` });
        evaluation = await send('Runtime.evaluate', { expression: `JSON.stringify({
            remaining: document.querySelector('[data-waybill-form-target="autopickRemaining"]').textContent,
            state: document.querySelector('[data-waybill-form-target="autopickState"]').textContent,
            daySum: document.querySelectorAll('.wb-day-sum')[1].textContent,
        })`, returnByValue: true });
        assert.deepEqual(JSON.parse(evaluation.result.value), { remaining: '—', state: 'Проверьте расстояния поездок', daySum: '—' }, 'Incomplete distance clears stale totals');

        await send('Runtime.evaluate', { expression: `(async () => {
            const pause = () => new Promise((resolve) => setTimeout(resolve, 50));
            let rows = document.querySelectorAll('#trip-rows [data-waybill-form-target~="tripRow"]');
            const distance = rows[1].querySelector('[name$="[distance]"]');
            distance.value = '20';
            distance.dispatchEvent(new Event('input', { bubbles: true }));
            const target = document.querySelector('#odometerEnd');
            target.value = '110';
            target.dispatchEvent(new Event('input', { bubbles: true }));
            const modal = document.querySelector('#deleteModal');
            while (document.querySelector('#trip-rows [data-waybill-delete-trip]')) {
                const shown = new Promise((resolve) => modal.addEventListener('shown.bs.modal', resolve, { once: true }));
                document.querySelector('#trip-rows [data-waybill-delete-trip]').click();
                await shown;
                const hidden = new Promise((resolve) => modal.addEventListener('hidden.bs.modal', resolve, { once: true }));
                modal.querySelector('form[data-role="confirm-form"]').requestSubmit();
                await hidden;
            }
        })()`, awaitPromise: true });
        await send('Runtime.evaluate', { expression: `(async () => {
            for (const key of ['refuel', 'absences', 'routes', 'trips']) {
                document.querySelector('[data-bs-target="#sec-' + key + '"]').click();
                await new Promise((resolve) => setTimeout(resolve, 100));
            }
        })()`, awaitPromise: true });
        evaluation = await send('Runtime.evaluate', { expression: `JSON.stringify({
            errors: window.realMarkupErrors,
            trips: document.querySelectorAll('#trip-rows [data-waybill-form-target~="tripRow"]').length,
            active: document.querySelector('.tab-pane.active').id,
            calculated: document.querySelector('[data-waybill-form-target="calculated"]').textContent,
        })`, returnByValue: true });
        realState = JSON.parse(evaluation.result.value);
        assert.deepEqual(realState, { errors: [], trips: 0, active: 'sec-trips', calculated: '110 км' }, 'Real creating Twig markup supports add, remove and Bootstrap tabs, and the odometer readout follows the entered target');

        await openRealMarkup('locked');
        evaluation = await send('Runtime.evaluate', { expression: `(async () => {
            const states = [];
            for (const key of ['refuel', 'absences', 'routes', 'trips']) {
                const button = document.querySelector('[data-bs-target="#sec-' + key + '"]');
                button.click();
                await new Promise((resolve) => setTimeout(resolve, 100));
                states.push({ key, disabled: button.disabled, active: document.querySelector('.tab-pane.active').id });
            }
            return JSON.stringify({
                errors: window.realMarkupErrors,
                selection: Boolean(window.Stimulus.getControllerForElementAndIdentifier(document.querySelector('.wb-sheet-screen'), 'destination-selection')),
                modal: Boolean(document.querySelector('#destinationSelectionModal')),
                fill: Boolean(document.querySelector('button[name="action"][value="fill_route"]')),
                states,
            });
        })()`, awaitPromise: true, returnByValue: true });
        realState = JSON.parse(evaluation.result.value);
        assert.deepEqual(realState, {
            errors: [], selection: false, modal: false, fill: false,
            states: [
                { key: 'refuel', disabled: false, active: 'sec-refuel' },
                { key: 'absences', disabled: false, active: 'sec-absences' },
                { key: 'routes', disabled: false, active: 'sec-routes' },
                { key: 'trips', disabled: false, active: 'sec-trips' },
            ],
        }, 'Real locked Twig markup keeps every tab available without selection mutations');
    } finally {
        if (socket) socket.close();
        if (null === browser.exitCode && null === browser.signalCode) {
            const exited = once(browser, 'exit');
            try {
                process.kill(-browser.pid);
            } catch {
                browser.kill();
            }
            await exited;
        }
        for (let attempt = 0; attempt < 20; ++attempt) {
            try {
                fs.rmSync(directory, { recursive: true, force: true });
                break;
            } catch (error) {
                if (19 === attempt || !['ENOTEMPTY', 'EBUSY'].includes(error.code)) throw error;
                await delay(100);
            }
        }
    }
});
