const { test } = require('node:test');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function element(tagName) {
    const classes = new Set();
    const listeners = {};
    return {
        tagName: tagName.toUpperCase(),
        children: [],
        parentElement: null,
        attributes: {},
        style: {},
        classList: { add: (...names) => names.forEach(name => classes.add(name)), remove: (...names) => names.forEach(name => classes.delete(name)), contains: name => classes.has(name), toggle: (name, on) => on ? classes.add(name) : classes.delete(name) },
        dataset: {},
        value: '',
        setAttribute(name, value) { this.attributes[name] = String(value); },
        getAttribute(name) { return this.attributes[name] ?? null; },
        addEventListener(type, listener) { (listeners[type] ||= []).push(listener); },
        dispatchEvent(event) { for (const listener of listeners[event.type] || []) listener(event); },
        focus() { this.focused = true; },
        contains(node) { return node === this || this.children.some(child => child.contains(node)); },
        getBoundingClientRect() { return { top: 20, bottom: 40, left: 10, width: 300, height: 200 }; },
        remove() { if (this.parentElement) this.parentElement.children = this.parentElement.children.filter(child => child !== this); },
        replaceChildren(...children) { this.children = []; children.forEach(child => this.appendChild(child)); },
        scrollIntoView() {},
        appendChild(child) {
            child.parentElement = this;
            this.children.push(child);
            return child;
        },
        insertBefore(child, before) {
            child.parentElement = this;
            const index = this.children.indexOf(before);
            this.children.splice(index < 0 ? this.children.length : index, 0, child);
            return child;
        },
        insertAdjacentElement(position, sibling) {
            const index = this.parentElement.children.indexOf(this);
            sibling.parentElement = this.parentElement;
            this.parentElement.children.splice(index + 1, 0, sibling);
            return sibling;
        },
        querySelectorAll(selector) {
            if (selector === 'button.dropdown-item') return this.children.flatMap(child => [ ...(child.tagName === 'BUTTON' && child.className.includes('dropdown-item') ? [child] : []), ...child.querySelectorAll(selector) ]);
            if (selector !== 'input[type="hidden"]') return [];
            return this.children.filter((child) => child.tagName === 'INPUT' && child.type === 'hidden');
        },
    };
}

const document = {
    body: element('body'),
    createElement: element,
    getElementById() { return null; },
    addEventListener() {},
    removeEventListener() {},
};
const window = {
    location: { origin: 'http://localhost' },
    innerHeight: 800,
    innerWidth: 1000,
    addEventListener() {},
    removeEventListener() {},
};
let fetchImplementation = async () => { throw new Error('Unexpected fetch'); };
const source = fs.readFileSync(path.resolve(__dirname, '../../../../../assets/controllers/typeahead_controller.js'), 'utf8')
    .replace("import { Controller } from '@hotwired/stimulus';", 'class Controller {}')
    .replace('export default class extends Controller', 'class TypeaheadController extends Controller');
class TestCustomEvent extends Event {
    constructor(type, options = {}) {
        super(type, options);
        this.detail = options.detail;
    }
}
const TypeaheadController = vm.runInNewContext(`${source}\nTypeaheadController;`, {
    document, window, URL, Event, AbortController, CustomEvent: TestCustomEvent, setTimeout, clearTimeout,
    fetch: (...args) => fetchImplementation(...args),
});

function connectedTypeahead(hiddenName, id, title, ControllerClass = TypeaheadController) {
    const parent = element('div');
    const search = parent.appendChild(element('input'));
    const hidden = parent.appendChild(element('input'));
    hidden.type = 'hidden';
    hidden.name = hiddenName;
    const controller = new ControllerClass();
    controller.element = search;
    controller.hiddenNameValue = hiddenName;
    controller.existingValue = { id, title };
    controller.parentFieldValue = '';
    controller.endpointValue = '/suggest';
    controller.mainFieldValue = 'title';
    controller.auxFieldsValue = [];
    controller.displayFieldValue = '';
    controller.verticalResultsValue = false;
    controller.allowCreateValue = false;
    controller.minLengthValue = 3;
    controller.connect();

    return controller;
}

test('manual address text does not trigger the unsaved-selection hint and typing clears the flag', () => {
    const controller = connectedTypeahead('trips[0][locationId]', '', '');
    const classes = new Set(['d-none']);
    controller._hint.classList = { add: (name) => classes.add(name), remove: (name) => classes.delete(name), contains: (name) => classes.has(name) };
    controller.element.value = 'Россия, Курган, Пичугина, 6 к 2';
    controller.element.dataset.manualAddress = 'true';

    controller._onBlur();

    assert.equal(classes.has('d-none'), true);

    controller.element.value = 'Ро';
    controller._onInput();

    assert.equal(controller.element.dataset.manualAddress, undefined);
});

test('vertical results show the configured address and details while selection keeps the full title', () => {
    const controller = connectedTypeahead('locationId', '', '');
    controller.displayFieldValue = 'searchAddress';
    controller.verticalResultsValue = true;
    controller.auxFieldsValue = [{ field: 'searchDetails', requiresDisplay: true }];
    controller._show = () => {};
    const items = [
        { id: '1', title: 'Россия, Москва, Лесная, 1, Склад', searchAddress: 'Лесная, 1', searchDetails: 'Москва, Склад' },
        { id: '2', title: 'Россия, Курган, Мира, 2', searchAddress: 'Мира, 2', searchDetails: 'Курган' },
        { id: '3', title: 'Россия, Омск, Ленина, 3, Завод', searchDetails: 'Омск, Завод' },
        { id: '4', title: 'Старый ответ, Склад' },
    ];
    controller._render(items, 'адрес', false);
    const rows = controller._menu.children;
    assert.match(rows[0].className, /flex-column align-items-start gap-0/);
    assert.equal(rows[0].children[0].textContent, 'Лесная, 1');
    assert.equal(rows[0].children[1].textContent, 'Москва, Склад');
    assert.match(rows[0].children[1].className, /text-wrap/);
    assert.equal(rows[1].children[0].textContent, 'Мира, 2');
    assert.equal(rows[1].children[1].textContent, 'Курган');
    assert.equal(rows[2].children[0].textContent, items[2].title);
    assert.equal(rows[2].children.length, 1);
    assert.equal(rows[3].children[0].textContent, items[3].title);
    assert.equal(rows[3].children.length, 1);
    controller._choose(items[0]);
    assert.equal(controller.element.value, items[0].title);
    assert.equal(controller._hiddenTitle.value, items[0].title);
    assert.equal(controller._hidden.value, '1');
    controller.disconnect();
});

test('ordinary typeaheads keep their existing result and auxiliary layout', () => {
    const controller = connectedTypeahead('organizationId', '', '');
    controller.auxFieldsValue = [{ field: 'inn', label: 'ИНН:' }];
    controller._show = () => {};
    controller._render([{ id: '1', title: 'Организация', searchAddress: 'Другое', inn: '123' }], 'орг', false);
    const row = controller._menu.children[0];
    assert.equal(row.className, 'dropdown-item typeahead-item');
    assert.equal(row.children[0].textContent, 'Организация');
    assert.equal(row.children[1].className, 'ta-aux');
    assert.equal(row.children[1].textContent, 'ИНН: 123');
    controller.disconnect();
});

test('address main field keeps the server address and falls back to the suggestion label', () => {
    const controller = connectedTypeahead('trips[0][locationId]', '', '');
    controller.mainFieldValue = 'address';
    controller._choose({ id: '1', address: 'Россия, г. Омск, ул. Мира, д. 1', title: 'Россия, г. Омск, ул. Мира, д. 1, Склад' });
    assert.equal(controller.element.value, 'Россия, г. Омск, ул. Мира, д. 1');
    assert.equal(controller._hiddenTitle.value, controller.element.value);
    controller._choose({ source: 'dadata', label: 'Омск, Мира, 1' });
    assert.equal(controller.element.value, 'Омск, Мира, 1');
    controller.disconnect();
});

test('selection without an id never writes undefined to the hidden input', () => {
    const controller = connectedTypeahead('locationId', 'old-id', 'Old');
    controller.requireSelectionValue = true;
    controller._pendingSelection = true;

    controller._choose({ source: 'dadata', label: 'Адрес' });

    assert.equal(controller._hidden.value, '');
    assert.equal(controller.ensureSelection(), true);
    controller.disconnect();
});

test('all location search contexts include the configured shared picker', () => {
    const directory = path.resolve(__dirname, '../../../../../src/Shared/Infrastructure/Templates/cabinet/waybill/location');
    const picker = fs.readFileSync(path.join(directory, '_search.html.twig'), 'utf8');
    assert.match(picker, /data-typeahead-display-field-value="searchAddress"/);
    assert.match(picker, /data-typeahead-vertical-results-value="true"/);
    assert.match(picker, /field: 'searchDetails'/);
    for (const file of ['_fields.html.twig', '_create_modal.html.twig', '_route_destination_modal.html.twig']) {
        const template = fs.readFileSync(path.join(directory, file), 'utf8');
        assert.match(template, /location\/_search\.html\.twig/, file);
    }
});

test('create event mode sends the query to its own picker without creating an address', () => {
    const controller = connectedTypeahead('locationId', '', '');
    controller.createEventValue = true;
    let emitted;
    controller.element.dispatchEvent = event => { emitted = event; };
    controller._create('  Москва, Лесная  ');
    assert.equal(emitted.type, 'typeahead:create');
    assert.equal(emitted.detail.query, 'Москва, Лесная');
    assert.equal(controller._hidden.value, '');
    controller.disconnect();
});

test('location A then unselected query B blocks POST without losing either query or fields', () => {
    const controller = connectedTypeahead('base[id]', '', '');
    controller.requireSelectionValue = true;
    controller._loadingState = () => {};
    const address = { city: 'Москва', street: 'Лесная' };
    controller._choose({ id: 'A', title: 'Адрес A' });
    controller.element.value = 'Поиск B';
    controller._onInput();
    let prevented = false;
    let stopped = false;
    controller._onFormSubmit({ preventDefault() { prevented = true; }, stopImmediatePropagation() { stopped = true; } });
    assert.equal(prevented, true);
    assert.equal(stopped, true);
    assert.equal(controller._hidden.value, '');
    assert.equal(controller.element.value, 'Поиск B');
    assert.deepEqual(address, { city: 'Москва', street: 'Лесная' });
    controller.acceptManualInput();
    assert.equal(controller.ensureSelection(), true);
    controller._choose({ id: 'B', title: 'Адрес B' });
    assert.equal(controller._hidden.value, 'B');
    controller.disconnect();
});

test('configured create label does not expose the search query, default stays unchanged', () => {
    for (const [label, expected] of [['+ Создать точку', '+ Создать точку'], ['', '+ Создать «Москва»']]) {
        const controller = connectedTypeahead('locationId', '', '');
        controller.allowCreateValue = true;
        controller.createEventValue = true;
        controller.createLabelValue = label;
        controller._show = () => {};
        controller._render([], 'Москва', false);
        assert.equal(controller._menu.children[0].children[0].textContent, expected);
        controller.disconnect();
    }
});

test('nested location title keeps the UUID intact in real PHP POST parsing', () => {
    const id = '018f2f1c-0e7a-7d4a-9d2a-9a7b3d9c8b10';
    const title = 'Россия, г. Москва, Лесная, 1';
    const controller = connectedTypeahead('trips[0][locationId]', id, title);

    assert.equal(controller._hiddenTitle.name, 'trips[0][locationTitle]');
    const body = new URLSearchParams();
    body.append(controller._hidden.name, controller._hidden.value);
    body.append(controller._hiddenTitle.name, controller._hiddenTitle.value);
    const parsed = JSON.parse(execFileSync('php', [
        '-r',
        'parse_str($argv[1], $input); echo json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);',
        body.toString(),
    ], { encoding: 'utf8' }));

    assert.equal(parsed.trips[0].locationId, id);
    assert.equal(parsed.trips[0].locationTitle, title);
    assert.equal(parsed.trips[0].locationIdTitle, undefined);
});

test('switching locations submits one new id and a separate title through FormData and PHP', () => {
    const previousId = '018f2f1c-0e7a-7d4a-9d2a-9a7b3d9c8b10';
    const selectedId = '018f2f1c-0e7a-7d4a-9d2a-9a7b3d9c8b11';
    const cases = [
        { name: 'base[id]', titleName: 'base[title]', read: (parsed) => parsed.base },
        { name: 'destinations[0][location][id]', titleName: 'destinations[0][location][title]', read: (parsed) => parsed.destinations[0].location },
        { name: 'initialLocationId', titleName: 'initialLocationTitle', read: (parsed) => parsed },
    ];

    for (const testCase of cases) {
        const controller = connectedTypeahead(testCase.name, previousId, 'Прежний адрес');
        controller._choose({ id: previousId, title: 'Прежний адрес' });
        controller._choose({ id: selectedId, title: 'Новый адрес' });

        const body = new FormData();
        for (const control of controller.element.parentElement.children) {
            if (control.name) body.append(control.name, control.value);
        }
        const submittedIds = Array.from(body.entries()).filter(([name]) => name === testCase.name);
        assert.deepEqual(submittedIds, [[testCase.name, selectedId]]);
        assert.equal(controller._hiddenTitle.name, testCase.titleName);

        const parsed = JSON.parse(execFileSync('php', [
            '-r',
            'parse_str($argv[1], $input); echo json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);',
            new URLSearchParams(body).toString(),
        ], { encoding: 'utf8' }));
        assert.equal(testCase.read(parsed).id ?? testCase.read(parsed).initialLocationId, selectedId);
        assert.equal(testCase.read(parsed).title ?? testCase.read(parsed).initialLocationTitle, 'Новый адрес');
        controller.disconnect();
    }
});

test('real Chromium FormData submits only the newly selected nested id', { skip: process.env.CHROME_BIN ? false : 'Set CHROME_BIN to run the browser check' }, () => {
    const directory = fs.mkdtempSync(path.resolve('var/typeahead-browser-'));
    try {
        const previousId = '018f2f1c-0e7a-7d4a-9d2a-9a7b3d9c8b10';
        const selectedId = '018f2f1c-0e7a-7d4a-9d2a-9a7b3d9c8b11';
        const html = `<!doctype html><html><body><form id="form"></form><script>
            ${source}
            const results = [];
            for (const name of ['base[id]', 'destinations[0][location][id]', 'initialLocationId']) {
                const form = document.getElementById('form');
                const wrapper = document.createElement('div');
                const search = document.createElement('input');
                const hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = name;
                wrapper.append(search, hidden);
                form.appendChild(wrapper);
                const controller = new TypeaheadController();
                Object.assign(controller, {
                    element: search, hiddenNameValue: name, existingValue: {}, parentFieldValue: '',
                    endpointValue: '/suggest', mainFieldValue: 'title', auxFieldsValue: [],
                    allowCreateValue: false, minLengthValue: 1,
                });
                controller.connect();
                controller._choose({ id: '${previousId}', title: 'Прежний адрес' });
                controller._choose({ id: '${selectedId}', title: 'Новый адрес' });
                const body = new FormData(form);
                results.push({ name, titleName: controller._hiddenTitle.name, entries: Array.from(body.entries()), query: new URLSearchParams(body).toString() });
                controller.disconnect();
                form.replaceChildren();
            }
            const result = document.createElement('pre');
            result.id = 'result';
            result.textContent = JSON.stringify(results);
            document.body.appendChild(result);
        </script></body></html>`;
        const file = path.join(directory, 'check.html');
        fs.writeFileSync(file, html);
        const output = execFileSync(process.env.CHROME_BIN, [
            '--headless=new', '--disable-gpu', '--no-sandbox', '--no-first-run', '--disable-background-networking',
            `--user-data-dir=${path.join(directory, 'profile')}`, '--dump-dom', `file://${file}`,
        ], { encoding: 'utf8', timeout: 30000 });
        const match = output.match(/<pre id="result">([^<]+)<\/pre>/);
        assert.ok(match, output);
        const results = JSON.parse(match[1]);
        for (const result of results) {
            assert.deepEqual(result.entries.filter(([name]) => name === result.name), [[result.name, selectedId]]);
            const parsed = JSON.parse(execFileSync('php', [
                '-r', 'parse_str($argv[1], $input); echo json_encode($input, JSON_THROW_ON_ERROR);', result.query,
            ], { encoding: 'utf8' }));
            assert.equal(JSON.stringify(parsed).includes(selectedId), true);
        }
    } finally {
        fs.rmSync(directory, { recursive: true, force: true });
    }
});

test('flat and list companion names keep their established PHP-safe shape', () => {
    assert.equal(connectedTypeahead('organizationId', 'id', 'title')._hiddenTitle.name, 'organizationTitle');
    assert.equal(connectedTypeahead('positionIds[]', 'id', 'title')._hiddenTitle.name, 'positionIdsTitle[]');
});

function deferred() {
    let resolve;
    const promise = new Promise((res) => { resolve = res; });
    return { promise, resolve };
}

function searchResponse(title) {
    return {
        ok: true,
        async json() { return { items: [{ id: title, title }], hasMore: false }; },
    };
}

async function assertStaleResponseIsIgnored(invalidate) {
    const controller = connectedTypeahead('locationId', '', '');
    const pending = deferred();
    const rendered = [];
    controller._loadingState = () => {};
    controller._render = (items, query) => rendered.push({ items, query });
    fetchImplementation = () => pending.promise;
    const request = controller._fetch('Старый', 1, false);

    invalidate(controller);
    pending.resolve(searchResponse('Старый'));
    await request;

    assert.deepEqual(rendered, []);
    controller.disconnect();
}

test('editing the query invalidates a previous request before the debounce fires', async () => {
    await assertStaleResponseIsIgnored((controller) => {
        controller.element.value = 'Новый запрос';
        controller._onInput();
        clearTimeout(controller._debounce);
        controller._debounce = null;
    });
});

test('clearing the query invalidates a previous request and closes the results', async () => {
    await assertStaleResponseIsIgnored((controller) => {
        controller.element.value = '';
        controller._onInput();
    });
});

test('closing the picker invalidates a previous request and cancels a pending search', async () => {
    await assertStaleResponseIsIgnored((controller) => {
        controller.element.value = 'Отложенный';
        controller._onInput();
        controller._hide();
        assert.equal(controller._debounce, null);
    });
});

test('manual field edits invalidate an in-flight search without changing the input or selection', async () => {
    const controller = connectedTypeahead('locationId', 'A', 'Адрес A');
    const pending = deferred();
    const rendered = [];
    controller._render = (...args) => rendered.push(args);
    fetchImplementation = () => pending.promise;
    const request = controller._fetch('Старый', 1, false);
    controller.element.value = 'Ручной адрес';
    controller.acceptManualInput();
    pending.resolve(searchResponse('Старый'));
    await request;
    assert.deepEqual(rendered, []);
    assert.equal(controller.element.value, 'Ручной адрес');
    assert.equal(controller._hidden.value, 'A');
    controller.disconnect();
});

test('only the latest completed query renders its results', async () => {
    const controller = connectedTypeahead('locationId', '', '');
    const first = deferred();
    const second = deferred();
    const rendered = [];
    controller._show = () => {};
    controller._render = (items, query) => rendered.push({ items, query });
    fetchImplementation = (url) => 'Первый' === url.searchParams.get('q') ? first.promise : second.promise;
    const firstRequest = controller._fetch('Первый', 1, false);
    const secondRequest = controller._fetch('Второй', 1, false);

    second.resolve(searchResponse('Второй'));
    await secondRequest;
    first.resolve(searchResponse('Первый'));
    await firstRequest;

    assert.equal(rendered.length, 1);
    assert.equal(rendered[0].query, 'Второй');
    assert.equal(rendered[0].items[0].title, 'Второй');
    controller.disconnect();
});

function groupedTypeahead() {
    const controller = connectedTypeahead('locationId', '', '');
    controller.secondaryEndpointValue = '/address/suggest';
    controller.secondaryCsrfValue = 'csrf';
    controller.secondarySourceValue = 'dadata';
    controller._show = () => controller._menu.classList.add('show');
    controller._startGrouped('Москва');
    clearTimeout(controller._debounce);
    clearTimeout(controller._secondaryDebounce);
    return controller;
}

function secondaryResponse(items) {
    return { ok: true, redirected: false, headers: { get: () => 'application/json' }, async json() { return { items }; } };
}

test('grouped sources complete independently and local pagination does not repeat POST', async () => {
    for (const externalFirst of [true, false]) {
        const controller = groupedTypeahead();
        const local = deferred();
        const external = deferred();
        const calls = [];
        fetchImplementation = (url, options) => {
            calls.push({ url, options });
            if (options.method === 'POST') return external.promise;
            if (url.searchParams.get('page') === '2') return Promise.resolve(searchResponse('second'));
            return local.promise;
        };
        const localRequest = controller._fetchGroupedLocal('Москва', 1);
        const externalRequest = controller._fetchSecondary('Москва');
        assert.equal(controller._localGroup.children[0].attributes.role, 'status');
        assert.equal(controller._secondaryGroup.children[0].attributes.role, 'status');
        const finishLocal = async () => { local.resolve({ ok: true, async json() { return { items: [{ id: '1', title: 'local' }], hasMore: true }; } }); await localRequest; };
        const finishExternal = async () => { external.resolve(secondaryResponse([{ source: 'dadata', label: 'external' }])); await externalRequest; };
        if (externalFirst) { await finishExternal(); await finishLocal(); } else { await finishLocal(); await finishExternal(); }
        assert.equal(controller._localGroup.children[0].children[0].textContent, 'local');
        assert.equal(controller._secondaryGroup.children[0].children[0].textContent, 'external');
        await controller._fetchGroupedLocal('Москва', 2);
        assert.equal(controller._localGroup.children.length, 2);
        assert.equal(calls.filter(call => call.options.method === 'POST').length, 1);
        const post = calls.find(call => call.options.method === 'POST');
        assert.equal(post.options.body, JSON.stringify({ query: 'Москва' }));
        assert.equal(post.options.headers['X-CSRF-Token'], 'csrf');
        controller.disconnect();
    }
});

test('external errors, redirects and malformed responses are distinct from empty results', async () => {
    for (const response of [secondaryResponse([]), { ok: false }, { ...secondaryResponse([]), redirected: true }, { ...secondaryResponse([]), async json() { return {}; } }]) {
        const controller = groupedTypeahead();
        fetchImplementation = async () => response;
        await controller._fetchSecondary('Москва');
        assert.equal(controller._secondaryGroup.children[0].textContent, response.ok && !response.redirected && (await response.json()).items ? 'Ничего не найдено' : 'Подсказки временно недоступны');
        controller.disconnect();
    }
});

test('external items without the DaData source are rejected instead of selected as catalog locations', async () => {
    for (const item of [{ label: 'Москва' }, { source: 'catalog', label: 'Москва' }]) {
        const controller = groupedTypeahead();
        fetchImplementation = async () => secondaryResponse([item]);
        await controller._fetchSecondary('Москва');
        assert.equal(controller._secondaryGroup.children[0].textContent, 'Подсказки временно недоступны');
        controller.disconnect();
    }
});

test('old requests cannot replace a new search or its loading state, and closing aborts both', async () => {
    const controller = groupedTypeahead();
    const old = deferred();
    const current = deferred();
    const signals = [];
    fetchImplementation = (url, options) => { signals.push(options.signal); return signals.length === 1 ? old.promise : current.promise; };
    const first = controller._fetchSecondary('Москва');
    controller._cancelGrouped();
    controller._startGrouped('Курган');
    clearTimeout(controller._debounce);
    clearTimeout(controller._secondaryDebounce);
    const second = controller._fetchSecondary('Курган');
    assert.equal(signals[0].aborted, true);
    old.resolve(secondaryResponse([{ label: 'old' }]));
    await first;
    assert.equal(controller._secondaryGroup.children[0].attributes.role, 'status');
    controller._hide();
    assert.equal(signals[1].aborted, true);
    current.resolve(secondaryResponse([{ label: 'new' }]));
    await second;
    assert.equal(controller._menu.children.length, 0);
    controller.disconnect();
});

test('short external queries do not request and selecting an external candidate keeps id empty', () => {
    const controller = groupedTypeahead();
    controller._cancelGrouped();
    controller._startGrouped('а б');
    assert.equal(controller._secondaryGroup.children[0].textContent, 'Введите не менее 3 символов');
    assert.equal(controller._secondaryDebounce, null);
    controller.requireSelectionValue = true;
    controller._choose({ source: 'dadata', label: 'Москва' });
    assert.equal(controller._hidden.value, '');
    assert.equal(controller.element.value, 'Москва');
    assert.equal(controller.ensureSelection(), true);
    controller.disconnect();
});

function locationTypeahead(query = 'Москва') {
    const controller = connectedTypeahead('locationId', '', '');
    Object.assign(controller, {
        secondaryEndpointValue: '/address/suggest', partyEndpointValue: '/party/suggest',
        secondaryCsrfValue: 'csrf', secondarySourceValue: 'dadata', minLengthValue: 1,
        verticalResultsValue: true, displayFieldValue: 'searchAddress',
        allowCreateValue: true, createEventValue: true, createLabelValue: '+ Создать точку',
    });
    controller._show = () => controller._menu.classList.add('show');
    controller._startLocationSearch(query);
    clearTimeout(controller._debounce);
    clearTimeout(controller._secondaryDebounce);
    return controller;
}

test('location sources are independent in both orders, preserve rows and paginate before external rows', async () => {
    for (const partyFirst of [true, false]) {
        const controller = locationTypeahead();
        const pending = { local: deferred(), address: deferred(), party: deferred() };
        const calls = [];
        fetchImplementation = (url, options) => {
            calls.push({ url, options });
            if (options.method === 'POST') return pending[url.includes('party') ? 'party' : 'address'].promise;
            if (url.searchParams.get('page') === '2') return Promise.resolve(searchResponse('second'));
            return pending.local.promise;
        };
        const local = controller._fetchLocationLocal('Москва', 1);
        const address = controller._fetchLocationExternal('Москва', 'address');
        const party = controller._fetchLocationExternal('Москва', 'party');
        const results = name => Array.from({ length: 5 }, (_, i) => ({ source: 'dadata', label: `${name}${i}`, enterprise: name === 'party' ? '<Завод>' : '' }));
        assert.equal(controller._locationLoading.hidden, false);
        const finish = async (name, request) => { pending[name].resolve(secondaryResponse(results(name))); await request; };
        if (partyFirst) await finish('party', party); else await finish('address', address);
        assert.equal(controller._locationLoading.hidden, false);
        const firstGroup = partyFirst ? controller._partyGroup : controller._secondaryGroup;
        const selectedRow = firstGroup.children[0];
        selectedRow.classList.add('active');
        if (partyFirst) await finish('address', address); else await finish('party', party);
        assert.equal(controller._locationLoading.hidden, false);
        pending.local.resolve({ ok: true, async json() { return { items: [{ id: '1', title: 'local', isRoute: true }], hasMore: true }; } });
        await local;
        assert.equal(controller._locationLoading.hidden, true);
        assert.equal(firstGroup.children[0], selectedRow);
        assert.equal(selectedRow.classList.contains('active'), true);
        assert.equal(controller._secondaryGroup.children.length, 5);
        assert.equal(controller._partyGroup.children.length, 5);
        assert.equal(controller._partyGroup.children[0].children[0].children[1].textContent, '<Завод>');
        assert.match(controller._localGroup.children[0].children[1].className, /bi-star-fill/);
        assert.equal(controller._localGroup.children[0].children[1].attributes['aria-label'], 'В моих адресах');
        assert.equal(controller._menu.children[0], controller._localGroup);
        await controller._fetchLocationLocal('Москва', 2);
        assert.equal(controller._localGroup.children.length, 2);
        assert.equal(calls.filter(call => call.options.method === 'POST').length, 2);
        for (const call of calls.filter(call => call.options.method === 'POST')) {
            assert.equal(call.options.headers['X-CSRF-Token'], 'csrf');
            assert.equal(call.options.body, JSON.stringify({ query: 'Москва' }));
        }
        controller.disconnect();
    }
});

test('location external failures and empty results are independent; only local true gets a star', async () => {
    for (const emptySource of ['address', 'party']) {
        const controller = locationTypeahead();
        fetchImplementation = async url => url.includes(emptySource) ? secondaryResponse([]) : { ok: false };
        await Promise.all([controller._fetchLocationExternal('Москва', 'address'), controller._fetchLocationExternal('Москва', 'party')]);
        const emptyGroup = emptySource === 'address' ? controller._secondaryGroup : controller._partyGroup;
        const errorGroup = emptySource === 'address' ? controller._partyGroup : controller._secondaryGroup;
        assert.equal(emptyGroup.children.length, 0);
        assert.match(errorGroup.children[0].textContent, /недоступен/);
        controller.disconnect();
    }
    const controller = locationTypeahead();
    const group = element('div');
    controller._appendGroupedItem(group, { title: 'Не маршрут', isRoute: 'true' }, false, true);
    controller._appendGroupedItem(group, { label: 'Адрес', isRoute: true }, true, true);
    controller._appendGroupedItem(group, { label: 'Москва', country: 'Россия', enterprise: '<Завод>' }, true, true);
    assert.equal(group.children[0].children.length, 1);
    assert.equal(group.children[1].children.length, 1);
    assert.equal(group.children[2].children[0].children[1].textContent, 'Россия, <Завод>');
    assert.equal(group.children[2].title, 'Москва — Россия, <Завод>');
    controller.disconnect();
});

test('empty DaData sources do not hide local results or leave a loader', async () => {
    const controller = locationTypeahead();
    fetchImplementation = async (url, options) => options.method === 'POST' ? secondaryResponse([]) : searchResponse('local');
    await Promise.all([
        controller._fetchLocationLocal('Москва', 1),
        controller._fetchLocationExternal('Москва', 'address'),
        controller._fetchLocationExternal('Москва', 'party'),
    ]);
    assert.equal(controller._localGroup.children[0].children[0].children[0].textContent, 'local');
    assert.equal(controller._secondaryGroup.children.length, 0);
    assert.equal(controller._partyGroup.children.length, 0);
    assert.equal(controller._locationLoading.hidden, true);
    controller.disconnect();
});

test('one location loader survives source failures and is isolated from stale searches', async () => {
    const controller = locationTypeahead();
    const old = deferred();
    fetchImplementation = () => old.promise;
    const request = controller._fetchLocationExternal('Москва', 'party');
    assert.equal(controller._locationLoading.hidden, false);
    controller.element.value = 'Новый';
    controller._onInput();
    const newLoader = controller._locationLoading;
    assert.equal(newLoader.hidden, false);
    old.resolve({ ok: false });
    await request;
    assert.equal(controller._locationLoading, newLoader);
    assert.equal(newLoader.hidden, false);
    controller.cancelSearch();
    assert.equal(controller._locationPending.size, 0);
    controller.disconnect();
});

test('location card markup is isolated from the existing grouped and ordinary typeaheads', () => {
    const controller = groupedTypeahead();
    const group = element('div');
    controller._appendGroupedItem(group, { title: 'Точка', isRoute: true }, false);
    controller._appendGroupedItem(group, { label: 'Адрес', enterprise: 'Организация' }, true);
    assert.equal(group.children[0].className, 'dropdown-item typeahead-item rounded mb-1');
    assert.equal(group.children[1].className, 'dropdown-item typeahead-item rounded mb-1');
    assert.equal(group.children[0].children[0].textContent, 'Точка');
    assert.equal(group.children[1].children[0].textContent, 'Адрес');
    controller.disconnect();
});

test('all three stale responses are cancelled on selection and cannot replace it', async () => {
    const controller = locationTypeahead();
    const pending = [deferred(), deferred(), deferred()];
    const signals = [];
    fetchImplementation = (url, options) => { signals.push(options.signal); return pending[signals.length - 1].promise; };
    const requests = [controller._fetchLocationLocal('Москва', 1), controller._fetchLocationExternal('Москва', 'address'), controller._fetchLocationExternal('Москва', 'party')];
    controller._choose({ id: 'chosen', title: 'Выбрано' });
    assert.ok(signals.every(signal => signal.aborted));
    pending[0].resolve(searchResponse('old'));
    pending[1].resolve(secondaryResponse([{ source: 'dadata', label: 'old address' }]));
    pending[2].resolve(secondaryResponse([{ source: 'dadata', label: 'old party' }]));
    await Promise.all(requests);
    assert.equal(controller._hidden.value, 'chosen');
    assert.equal(controller.element.value, 'Выбрано');
    assert.equal(controller._menu.children.length, 0);
    controller.disconnect();
});

test('location search keeps the 3 non-space threshold and empty input opens the menu without requests', () => {
    const controller = locationTypeahead('а б');
    assert.equal(controller._secondaryGroup.children[0].textContent, 'Введите не менее 3 символов');
    assert.equal(controller._secondaryDebounce, undefined);
    controller.element.value = '';
    controller._onInput();
    assert.equal(controller._menu.classList.contains('show'), true);
    assert.equal(controller._localGroup.children[0].textContent, 'Ничего не найдено');
    assert.equal(controller._secondaryGroup.children[0].textContent, 'Введите не менее 3 символов');
    assert.equal(controller._secondaryDebounce, null);
    controller.disconnect();
});

test('location page failure keeps existing results and retries the same page explicitly', async () => {
    const controller = locationTypeahead();
    const pages = [];
    let secondAttempts = 0;
    fetchImplementation = async url => {
        const page = Number(url.searchParams.get('page'));
        pages.push(page);
        if (page === 1) return { ok: true, async json() { return { items: [{ id: '1', title: 'first' }], hasMore: true }; } };
        if (++secondAttempts === 1) return { ok: false };
        return searchResponse('second');
    };
    await controller._fetchLocationLocal('Москва', 1);
    await controller._fetchLocationLocal('Москва', 2);
    assert.equal(controller._localGroup.children[0].children[0].children[0].textContent, 'first');
    assert.match(controller._localGroup.children[1].textContent, /Повторить/);
    assert.equal(controller._groupHasMore, false);
    controller._localGroup.children[1].dispatchEvent({ type: 'mousedown', preventDefault() {} });
    await new Promise(resolve => setImmediate(resolve));
    assert.deepEqual(pages, [1, 2, 2]);
    assert.equal(controller._localGroup.children.length, 2);
    assert.equal(controller._localGroup.children[1].children[0].children[0].textContent, 'second');
    assert.equal(controller._groupPage, 2);
    controller.disconnect();
});

test('location first-page failure can be retried without repeating external searches', async () => {
    const controller = locationTypeahead();
    let calls = 0;
    fetchImplementation = async (url, options) => {
        assert.notEqual(options.method, 'POST');
        assert.equal(url.searchParams.get('page'), '1');
        return ++calls === 1 ? { ok: false } : searchResponse('first');
    };
    await controller._fetchLocationLocal('Москва', 1);
    assert.match(controller._localGroup.children[0].textContent, /Повторить/);
    controller._localGroup.children[0].dispatchEvent({ type: 'mousedown', preventDefault() {} });
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(calls, 2);
    assert.equal(controller._localGroup.children.length, 1);
    assert.equal(controller._localGroup.children[0].children[0].children[0].textContent, 'first');
    controller.disconnect();
});

test('location input starts local at 250ms and both external sources at 300ms', async () => {
    const timers = [];
    const ControllerClass = vm.runInNewContext(`${source}\nTypeaheadController;`, {
        document, window, URL, Event, AbortController, CustomEvent: TestCustomEvent,
        setTimeout: (callback, delay) => { const timer = { callback, delay }; timers.push(timer); return timer; },
        clearTimeout: timer => { timer.cancelled = true; },
        fetch: (...args) => fetchImplementation(...args),
    });
    const controller = connectedTypeahead('locationId', '', '', ControllerClass);
    Object.assign(controller, { secondaryEndpointValue: '/address/suggest', partyEndpointValue: '/party/suggest', minLengthValue: 1 });
    controller._show = () => controller._menu.classList.add('show');
    const calls = [];
    fetchImplementation = async (url, options) => {
        calls.push(options.method === 'POST' ? String(url) : 'local');
        return options.method === 'POST' ? secondaryResponse([]) : searchResponse('local');
    };
    controller.element.value = 'а б в';
    controller._onInput();
    assert.deepEqual(timers.map(timer => timer.delay), [250, 300]);
    timers[0].callback();
    assert.deepEqual(calls, ['local']);
    timers[1].callback();
    assert.deepEqual(calls, ['local', '/address/suggest', '/party/suggest']);
    await new Promise(resolve => setImmediate(resolve));
    controller.disconnect();
});

test('changing the query or closing invalidates all location sources even when abort is ignored', async () => {
    for (const action of ['input', 'close', 'disconnect']) {
        const controller = locationTypeahead();
        const pending = [deferred(), deferred(), deferred()];
        let index = 0;
        fetchImplementation = () => pending[index++].promise;
        const requests = [controller._fetchLocationLocal('Москва', 1), controller._fetchLocationExternal('Москва', 'address'), controller._fetchLocationExternal('Москва', 'party')];
        if (action === 'input') {
            controller.element.value = 'Новый';
            controller._onInput();
        } else if (action === 'close') controller.cancelSearch();
        else controller.disconnect();
        pending[0].resolve(searchResponse('old'));
        pending[1].resolve(secondaryResponse([{ source: 'dadata', label: 'old address' }]));
        pending[2].resolve(secondaryResponse([{ source: 'dadata', label: 'old party' }]));
        await Promise.all(requests);
        assert.equal(controller._menu.querySelectorAll('button.dropdown-item').some(button => button.children[0]?.textContent?.includes('old')), false);
        if (action === 'input') assert.equal(controller._groupQuery, 'Новый');
        else assert.equal(controller._menu.classList.contains('show'), action === 'disconnect');
        if (action !== 'disconnect') controller.disconnect();
    }
});
