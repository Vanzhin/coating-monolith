const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const addressFields = require('./location_fields_fixture.cjs');

const source = fs.readFileSync(path.resolve(__dirname, '../../../../../assets/controllers/location_edit_controller.js'), 'utf8')
    .replace("import { Controller } from '@hotwired/stimulus';", 'class Controller {}')
    .replace("import { conflictValues } from '../location_conflict.js';", fs.readFileSync(path.resolve(__dirname, '../../../../../assets/location_conflict.js'), 'utf8').replaceAll('export ', ''))
    .replace(/import \{[^}]+\} from '\.\.\/location_address\.js';/, fs.readFileSync(path.resolve(__dirname, '../../../../../assets/location_address.js'), 'utf8').replaceAll('export ', ''))
    .replace("import { showToast } from '../flash_toast.js';", 'function showToast(message, type) { toasts.push({ message, type }); }')
    .replace('export default class extends Controller', 'class LocationEdit extends Controller');

function fixture(refreshResult = true, fetchImpl = null) {
    const calls = [];
    const toasts = [];
    let controller;
    class FormData {
        constructor() {
            this.values = Object.fromEntries(['country', 'cityType', 'city', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude']
                .map((field) => [`location[${field}]`, controller[`${field}Target`].value]));
            this.values.locationProof = controller.proofTarget?.value ?? '';
        }
        set(key, value) { this.values[key] = value; }
    }
    const context = {
        FormData, toasts,
        document: { querySelector: () => null },
        window: { bootstrap: { Modal: { getOrCreateInstance: () => ({ show() {}, hide() {} }) } } },
        fetch: async (url, options) => {
            calls.push({ url, options });
            if (fetchImpl) return fetchImpl(url, options);
            return { ok: true, json: async () => ({ id: 'one' }) };
        },
    };
    const Controller = vm.runInNewContext(`${source}\nLocationEdit;`, context);
    controller = new Controller();
    for (const field of ['country', 'cityType', 'city', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude']) {
        controller[`${field}Target`] = { value: '' };
        controller[`has${field.charAt(0).toUpperCase() + field.slice(1)}Target`] = true;
    }
    controller.proofTarget = { value: '' };
    controller.hasProofTarget = true;
    const box = (hidden) => {
        const element = { hidden, textContent: '' };
        element.classList = {
            add(name) { if (name === 'd-none') element.hidden = true; },
            remove(name) { if (name === 'd-none') element.hidden = false; },
        };
        return element;
    };
    controller.errorBoxTarget = box(true);
    controller.hasErrorBoxTarget = true;
    controller.conflictBoxTarget = box(true);
    controller.hasConflictBoxTarget = true;
    controller.conflictAddressTarget = { textContent: '' };
    controller.hasConflictAddressTarget = true;
    controller.element = { dataset: { destinationsUrl: '/destinations' }, querySelector: () => null };
    controller.formTarget = { querySelector: () => null, querySelectorAll: () => [] };
    controller.apply = () => calls.push('apply');
    controller.application = { getControllerForElementAndIdentifier: (_element, identifier) => identifier === 'location-fields' ? addressFields(controller) : ({ refreshRoutes: async () => { calls.push('refresh'); return refreshResult; } }) };
    controller.open({ preventDefault() {}, currentTarget: { dataset: {
        locationId: 'one', updateUrl: '/update', locationProof: 'seen-proof', locationCountry: 'Россия', locationCityType: 'city',
        locationCity: 'Москва', locationStreet: 'Лесная', locationHouse: '1', locationEnterprise: 'Склад',
        locationLatitude: '55', locationLongitude: '37',
    } } });
    return { controller, calls, toasts };
}

test('поля и закрытие модалки заблокированы до завершения отложенного запроса', async () => {
    let resolveFetch;
    const { controller, calls } = fixture(true, () => new Promise((resolve) => { resolveFetch = resolve; }));
    const street = controller.streetTarget;
    const submit = { disabled: false };
    const alreadyDisabled = { disabled: true };
    const controls = [street, submit, alreadyDisabled];
    street.disabled = false;
    controller.formTarget.querySelectorAll = () => controls;
    const listeners = {};
    const modal = { addEventListener(name, listener) { listeners[name] = listener; }, removeEventListener(name) { delete listeners[name]; } };
    controller.element.querySelector = () => modal;
    controller.element.querySelectorAll = () => [];
    controller.connect();

    const saving = controller.submit({ preventDefault() {} });
    assert.equal(calls[0].options.body.values['location[street]'], 'Лесная');
    assert.ok(controls.every((control) => control.disabled));
    let prevented = false;
    listeners['hide.bs.modal']({ preventDefault() { prevented = true; } });
    assert.equal(prevented, true);
    controller.open({ preventDefault() {}, currentTarget: { dataset: { locationId: 'other', locationStreet: 'Другая' } } });
    assert.equal(street.value, 'Лесная');

    resolveFetch({ ok: true, json: async () => ({ id: 'one' }) });
    await saving;
    assert.equal(street.disabled, false);
    assert.equal(submit.disabled, false);
    assert.equal(alreadyDisabled.disabled, true);
    assert.equal(controller.busy, false);
    controller.disconnect();
    assert.equal(listeners['hide.bs.modal'], undefined);
});

test('ошибка отложенного запроса разблокирует поля и сохраняет ввод', async () => {
    let resolveFetch;
    const { controller } = fixture(true, () => new Promise((resolve) => { resolveFetch = resolve; }));
    const street = controller.streetTarget;
    street.disabled = false;
    controller.formTarget.querySelectorAll = () => [street];
    const saving = controller.submit({ preventDefault() {} });
    assert.equal(street.disabled, true);
    resolveFetch({ ok: false, json: async () => ({ message: 'Ошибка' }) });
    await saving;
    assert.equal(street.disabled, false);
    assert.equal(street.value, 'Лесная');
    assert.equal(controller.proofTarget.value, 'seen-proof');
    assert.equal(controller.errorBoxTarget.textContent, 'Ошибка');
});

test('validation error preserves structured address and proof for a corrected retry', async () => {
    let count = 0;
    const { controller, calls } = fixture(true, async () => ++count === 1
        ? { ok: false, json: async () => ({ message: 'Укажите дом' }) }
        : { ok: true, json: async () => ({ id: 'one' }) });
    controller.streetTypeTarget.value = 'avenue';
    controller.latitudeTarget.value = '0';
    controller.longitudeTarget.value = '0';
    controller.houseTarget.value = '';
    await controller.submit({ preventDefault() {} });
    assert.equal(controller.errorBoxTarget.textContent, 'Укажите дом');
    assert.equal(controller.streetTypeTarget.value, 'avenue');
    assert.equal(controller.latitudeTarget.value, '0');
    assert.equal(controller.longitudeTarget.value, '0');
    assert.equal(controller.proofTarget.value, 'seen-proof');
    controller.houseTarget.value = '2, корп. 1';
    await controller.submit({ preventDefault() {} });
    const body = calls[1].options.body.values;
    assert.equal(body['location[streetType]'], 'avenue');
    assert.equal(body['location[house]'], '2, корп. 1');
    assert.equal(body['location[latitude]'], '0');
    assert.equal(body['location[longitude]'], '0');
    assert.equal(body.locationProof, 'seen-proof');
});

test('после подключения JS показывает действия только для существующих точек', () => {
    const { controller } = fixture();
    const selected = { dataset: { locationId: 'point-id', locationCanEdit: 'true' }, hidden: true };
    const foreign = { dataset: { locationId: 'foreign', locationCanEdit: 'false' }, hidden: true };
    const empty = { dataset: { locationId: '' }, hidden: true };
    controller.element.querySelectorAll = () => [selected, foreign, empty];

    controller.connect();

    assert.equal(selected.hidden, false);
    assert.equal(foreign.hidden, true);
    assert.equal(empty.hidden, true);
});

for (const field of ['country', 'cityType', 'city', 'streetType', 'street', 'house']) {
    test(`изменение ${field} очищает координаты в POST без потери ввода`, async () => {
        const { controller, calls } = fixture();
        if (!controller[`${field}Target`]) controller[`${field}Target`] = { value: '' };
        controller[`${field}Target`].value = 'Новое значение';
        addressFields(controller).manualInput({ target: controller[`${field}Target`] });
        await controller.submit({ preventDefault() {} });
        assert.equal(calls[0].options.body.values['location[latitude]'], '');
        assert.equal(calls[0].options.body.values['location[longitude]'], '');
        assert.equal(controller.latitudeTarget.value, '');
        assert.equal(calls[2], 'refresh');
    });
}

test('изменение только предприятия сохраняет координаты и предупреждает о конфликте выбора', async () => {
    const { controller, calls, toasts } = fixture('changed');
    controller.enterpriseTarget.value = 'Новый склад';
    await controller.submit({ preventDefault() {} });
    assert.equal(calls[0].options.body.values['location[latitude]'], '55');
    assert.equal(calls[0].options.body.values['location[longitude]'], '37');
    assert.equal(calls[2], 'refresh');
    assert.match(toasts[1].message, /Выберите направления заново/);
});

test('конфликт показывает актуальную версию, сохраняет ввод и не повторяет запись сам', async () => {
    const responses = [
        { ok: false, status: 422, json: async () => ({ result: 'error', status: 422, data: { current: { id: 'one', title: 'Актуальный адрес', approvalProof: 'fresh-proof' }, proposed: { city: 'Мой введённый город', street: 'Моя улица', latitude: 0, longitude: 0 }, reviewResultProof: 'result-proof' }, message: 'Точка изменилась.' }) },
        { ok: true, status: 200, json: async () => ({ result: 'success', status: 200, data: { id: 'one', title: 'Мой адрес', approvalProof: 'new-proof' } }) },
    ];
    const { controller, calls, toasts } = fixture(true, async () => responses.shift());
    controller.cityTarget.value = 'Мой введённый город';
    controller.streetTarget.value = 'Моя улица';

    await controller.submit({ preventDefault() {} });

    assert.equal(calls.length, 1);
    assert.equal(controller.cityTarget.value, 'Мой введённый город');
    assert.equal(controller.streetTarget.value, 'Моя улица');
    assert.equal(controller.proofTarget.value, 'seen-proof');
    assert.equal(controller.conflictBoxTarget.hidden, false);
    assert.equal(controller.errorBoxTarget.hidden, false);
    assert.match(controller.conflictAddressTarget.textContent, /Широта: не указано/);
    assert.equal(controller.conflictLocation.approvalProof, 'fresh-proof');
    assert.equal(toasts.length, 0);

    await controller.retryWithCurrent({ preventDefault() {} });

    const requests = calls.filter((call) => typeof call === 'object' && call.url);
    assert.equal(requests.length, 2);
    assert.equal(requests[1].options.body.values.locationProof, 'seen-proof');
    assert.equal(requests[1].options.body.values.reviewProof, 'fresh-proof');
    assert.equal(requests[1].options.body.values.reviewResultProof, 'result-proof');
    assert.equal(calls.filter((call) => call === 'apply').length, 1);
    assert.equal(controller.cityTarget.value, 'Мой введённый город');
    assert.match(toasts[0].message, /Точка маршрута сохранена/);
});

test('повторный конфликт не подменяет исходный proof и показывает новые координаты', async () => {
    let count = 0;
    const { controller, calls } = fixture(true, async () => ({ ok: false, json: async () => ({
        message: 'Точка изменилась', current: { id: 'one', streetType: 'avenue', latitude: ++count, longitude: 0, approvalProof: `proof-${count}` }, proposed: { latitude: count, longitude: 0 }, reviewResultProof: `result-${count}`,
    }) }));
    controller.conflictProposedTarget = { textContent: '' };
    controller.hasConflictProposedTarget = true;
    await controller.submit({ preventDefault() {} });
    assert.match(controller.conflictAddressTarget.textContent, /Широта: 1/);
    assert.match(controller.conflictProposedTarget.textContent, /Широта: 1/);
    controller.latitudeTarget.value = '42';
    await controller.retryWithCurrent({ preventDefault() {} });
    assert.equal(calls.length, 1);
    assert.match(controller.errorBoxTarget.textContent, /изменились/);
    await controller.submit({ preventDefault() {} });
    assert.equal(calls.length, 2);
    await controller.retryWithCurrent({ preventDefault() {} });
    assert.equal(calls.length, 3);
    assert.equal(calls[2].options.body.values.locationProof, 'seen-proof');
    assert.equal(calls[2].options.body.values.reviewProof, 'proof-2');
    assert.equal(controller.proofTarget.value, 'seen-proof');
    assert.match(controller.conflictAddressTarget.textContent, /Широта: 3/);
    assert.equal(controller.conflictLocation.approvalProof, 'proof-3');
});

test('сохранение общей точки обновляет карточки, первое отправление, маршруты и подпись утверждения', () => {
    const source = fs.readFileSync(path.resolve(__dirname, '../../../../../assets/controllers/location_edit_controller.js'), 'utf8')
        .replace("import { Controller } from '@hotwired/stimulus';", 'class Controller {}')
        .replace("import { conflictValues } from '../location_conflict.js';", fs.readFileSync(path.resolve(__dirname, '../../../../../assets/location_conflict.js'), 'utf8').replaceAll('export ', ''))
    .replace(/import \{[^}]+\} from '\.\.\/location_address\.js';/, fs.readFileSync(path.resolve(__dirname, '../../../../../assets/location_address.js'), 'utf8').replaceAll('export ', ''))
        .replace("import { showToast } from '../flash_toast.js';", 'function showToast() {}')
        .replace('export default class extends Controller', 'class LocationEdit extends Controller');
    const appliedLocations = [];
    const refreshCalls = [];
    const locationFieldsController = { read: () => ({ city: 'Старый' }), locationProofInput: () => ({ value: 'old-proof' }), applyLocation(location) { appliedLocations.push(location); } };
    const waybill = { initialLocationValue: { id: 'loc', city: 'Старый', locationId: 'loc' }, refreshTrips(flag) { refreshCalls.push(flag); } };
    const waybillForm = {};
    const receipt = { value: 'old-receipt' };
    const makeRow = (id) => {
        const destination = { textContent: id === 'loc' ? 'Старый адрес' : 'Ручной ввод' };
        return {
            dataset: { tripLocationId: id },
            destination,
            querySelector(selector) {
                if (selector === '[data-role="destination"]') return destination;
                if (selector === '[data-controller~="location-fields"]') return id === 'loc' ? {} : null;
                if (selector === 'input[name$="[coordinateOriginal]"]') return { value: JSON.stringify({ id, city: { name: 'Старый' } }) };
                return null;
            },
        };
    };
    const linkedRow = makeRow('loc');
    const secondLinkedRow = makeRow('loc');
    const manualRow = makeRow('');
    const triggers = [{ dataset: { locationId: 'loc' } }, { dataset: { locationId: 'loc' } }];
    const routeTitle = { textContent: '' };
    const routeAddress = { textContent: '' };
    const routeRows = [{
        dataset: { routeId: 'loc' },
        querySelector(selector) {
            if (selector === '.wb-route-title') return routeTitle;
            if (selector === '.wb-route-addr') return routeAddress;
            return null;
        },
    }];
    const document = {
        querySelector(selector) {
            if (selector === '[data-controller~="waybill-form"]') return waybillForm;
            if (selector === '[data-role="locations-receipt"]') return receipt;
            return null;
        },
        querySelectorAll(selector) {
            if (selector === '[data-trip-location-id]') return [linkedRow, secondLinkedRow, manualRow];
            if (selector.startsWith('[data-location-id=')) return triggers;
            if (selector.startsWith('[data-route-id=')) return routeRows;
            return [];
        },
    };
    const application = {
        getControllerForElementAndIdentifier(element, identifier) {
            if (identifier === 'waybill-form' && element === waybillForm) return waybill;
            if (identifier === 'location-fields') return locationFieldsController;
            return null;
        },
    };
    const Controller = vm.runInNewContext(`${source}\nLocationEdit;`, { window: {}, document, CSS: { escape: (value) => value } });
    const controller = new Controller();
    controller.application = application;
    controller.activeId = 'loc';
    controller.receiptTarget = { value: 'old-receipt' };
    controller.hasReceiptTarget = true;
    controller.proofTarget = { value: 'old-proof' };

    controller.apply({
        id: 'loc', title: 'Россия, г. Город, Новая, 1', country: 'Россия', city: 'Город', cityType: 'city',
        street: 'Новая', house: '1', enterprise: '', latitude: null, longitude: null,
        approvalProof: 'fresh-proof', receipt: 'new-receipt',
    });

    assert.equal(waybill.initialLocationValue.city, 'Город');
    assert.equal(linkedRow.destination.textContent, 'Россия, г. Город, Новая, 1');
    assert.equal(secondLinkedRow.destination.textContent, 'Россия, г. Город, Новая, 1');
    assert.equal(appliedLocations.length, 2);
    assert.equal(appliedLocations[0].street, 'Новая');
    assert.equal(manualRow.destination.textContent, 'Ручной ввод');
    assert.equal(appliedLocations.length, 2);
    for (const trigger of triggers) {
        assert.equal(trigger.dataset.locationCity, 'Город');
        assert.equal(trigger.dataset.locationProof, 'fresh-proof');
    }
    assert.equal(routeRows[0].dataset.routeStreet, 'Новая');
    assert.equal(routeRows[0].dataset.routeProof, 'fresh-proof');
    assert.equal(routeTitle.textContent, 'Город');
    assert.equal(routeAddress.textContent, 'Россия, г. Город, Новая, 1');
    assert.equal(receipt.value, 'new-receipt');
    assert.equal(controller.receiptTarget.value, 'new-receipt');
    assert.deepEqual(refreshCalls, [false]);
});

test('незавершённые координаты и proof другой строки сохраняются', () => {
    const { controller } = fixture();
    const original = JSON.stringify({ id: 'one', city: { name: 'Москва', type: 'city' }, latitude: 55, longitude: 37 });
    const row = { dataset: { tripLocationId: 'one' }, querySelector: () => ({ value: original }) };
    const fields = { read: () => ({ city: 'Москва', cityType: 'city', latitude: '56', longitude: '37' }), locationProofInput: () => ({ value: 'seen-proof' }) };
    assert.equal(controller.hasPendingInput(row, fields), true);
    fields.read = () => ({ city: 'Москва', cityType: 'city', latitude: '55', longitude: '37' });
    assert.equal(controller.hasPendingInput(row, fields), false);
    fields.locationProofInput = () => ({ value: 'other-proof' });
    assert.equal(controller.hasPendingInput(row, fields), true);
    row.querySelector = () => null;
    assert.equal(controller.hasPendingInput(row, fields), true);
});

test('apply не перезаписывает строку с незавершённым вводом и её proof', () => {
    const notices = [];
    const original = JSON.stringify({ id: 'loc', city: { name: 'Москва', type: 'city' }, latitude: 55, longitude: 37 });
    const label = { textContent: 'Старый адрес' };
    const host = {};
    const row = { dataset: { tripLocationId: 'loc' }, querySelector(selector) {
        if (selector === '[data-controller~="location-fields"]') return host;
        if (selector === '[data-role="destination"]') return label;
        if (selector === 'input[name$="[coordinateOriginal]"]') return { value: original };
        return null;
    } };
    const trigger = { dataset: { locationProof: 'old-proof' }, closest: () => row };
    const fields = { read: () => ({ city: 'Москва', cityType: 'city', latitude: '56', longitude: '37' }), locationProofInput: () => ({ value: 'old-proof' }), applyLocation() { throw new Error('нельзя перезаписывать ввод'); } };
    const document = { querySelector: () => null, querySelectorAll(selector) {
        if (selector === '[data-trip-location-id]') return [row];
        if (selector.startsWith('[data-location-id=')) return [trigger];
        return [];
    } };
    const Controller = vm.runInNewContext(`${source}\nLocationEdit;`, { document, window: {}, CSS: { escape: value => value }, toasts: notices });
    const controller = new Controller();
    controller.application = { getControllerForElementAndIdentifier: () => fields };
    controller.proofTarget = { value: 'old-proof' };
    controller.apply({ id: 'loc', title: 'Новый адрес', approvalProof: 'new-proof' });
    assert.equal(label.textContent, 'Старый адрес');
    assert.equal(trigger.dataset.locationProof, 'old-proof');
    assert.match(notices[0].message, /незавершённый ввод/);
});

test('повторный ID: receipt и неизменённая строка обновляются, ввод и proof изменённой строки сохраняются', () => {
    const notices = [];
    const receipt = { value: 'old-receipt' };
    const original = JSON.stringify({ id: 'loc', city: { name: 'Москва', type: 'city' }, latitude: 55, longitude: 37 });
    const makeRow = (latitude) => {
        const host = {};
        const proof = { value: 'old-proof' };
        const label = { textContent: 'Старый адрес' };
        const fields = {
            read: () => ({ city: 'Москва', cityType: 'city', latitude, longitude: '37' }),
            locationProofInput: () => proof,
            applyLocation(location) { proof.value = location.approvalProof; },
        };
        const row = { dataset: { tripLocationId: 'loc' }, querySelector(selector) {
            if (selector === '[data-controller~="location-fields"]') return host;
            if (selector === '[data-role="destination"]') return label;
            if (selector === 'input[name$="[coordinateOriginal]"]') return { value: original };
            return null;
        } };
        return { row, host, fields, proof, label };
    };
    const unchanged = makeRow('55');
    const edited = makeRow('56');
    const document = { querySelector(selector) { return selector === '[data-role="locations-receipt"]' ? receipt : null; }, querySelectorAll(selector) {
        return selector === '[data-trip-location-id]' ? [unchanged.row, edited.row] : [];
    } };
    const Controller = vm.runInNewContext(`${source}\nLocationEdit;`, { document, window: {}, CSS: { escape: value => value }, toasts: notices });
    const controller = new Controller();
    controller.application = { getControllerForElementAndIdentifier: host => host === unchanged.host ? unchanged.fields : edited.fields };
    controller.proofTarget = { value: 'old-proof' };
    controller.apply({ id: 'loc', title: 'Новый адрес', approvalProof: 'new-proof', receipt: 'new-receipt' });

    assert.equal(unchanged.proof.value, 'new-proof');
    assert.equal(unchanged.label.textContent, 'Новый адрес');
    assert.equal(edited.proof.value, 'old-proof');
    assert.equal(edited.fields.read().latitude, '56');
    assert.equal(edited.label.textContent, 'Старый адрес');
    assert.equal(receipt.value, 'new-receipt');
    assert.match(notices[0].message, /незавершённый ввод/);
});
