const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../../../../assets/controllers/location_edit_controller.js'), 'utf8')
    .replace("import { Controller } from '@hotwired/stimulus';", 'class Controller {}')
    .replace("import { showToast } from '../flash_toast.js';", 'function showToast(message, type) { toasts.push({ message, type }); }')
    .replace('export default class extends Controller', 'class LocationEdit extends Controller');

function fixture(refreshResult = true, fetchImpl = null) {
    const calls = [];
    const toasts = [];
    let controller;
    class FormData {
        constructor() {
            this.values = Object.fromEntries(['country', 'cityType', 'city', 'street', 'house', 'enterprise', 'latitude', 'longitude']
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
    for (const field of ['country', 'cityType', 'city', 'street', 'house', 'enterprise', 'latitude', 'longitude']) {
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
    controller.formTarget = { querySelector: () => null };
    controller.apply = () => calls.push('apply');
    controller.application = { getControllerForElementAndIdentifier: () => ({ refreshRoutes: async () => { calls.push('refresh'); return refreshResult; } }) };
    controller.open({ preventDefault() {}, currentTarget: { dataset: {
        locationId: 'one', updateUrl: '/update', locationProof: 'seen-proof', locationCountry: 'Россия', locationCityType: 'city',
        locationCity: 'Москва', locationStreet: 'Лесная', locationHouse: '1', locationEnterprise: 'Склад',
        locationLatitude: '55', locationLongitude: '37',
    } } });
    return { controller, calls, toasts };
}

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

for (const field of ['country', 'cityType', 'city', 'street', 'house']) {
    test(`изменение ${field} очищает координаты в POST без потери ввода`, async () => {
        const { controller, calls } = fixture();
        controller[`${field}Target`].value = 'Новое значение';
        await controller.submit({ preventDefault() {} });
        assert.equal(calls[0].options.body.values['location[latitude]'], '');
        assert.equal(calls[0].options.body.values['location[longitude]'], '');
        assert.equal(controller.latitudeTarget.value, '55');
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
        { ok: false, status: 422, json: async () => ({ result: 'error', status: 422, data: { current: { id: 'one', title: 'Актуальный адрес', approvalProof: 'fresh-proof' } }, message: 'Точка изменилась.' }) },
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
    assert.equal(controller.conflictAddressTarget.textContent, 'Актуальный адрес');
    assert.equal(controller.conflictLocation.approvalProof, 'fresh-proof');
    assert.equal(toasts.length, 0);

    await controller.retryWithCurrent({ preventDefault() {} });

    const requests = calls.filter((call) => typeof call === 'object' && call.url);
    assert.equal(requests.length, 2);
    assert.equal(requests[1].options.body.values.locationProof, 'fresh-proof');
    assert.equal(calls.filter((call) => call === 'apply').length, 1);
    assert.equal(controller.cityTarget.value, 'Мой введённый город');
    assert.match(toasts[0].message, /Точка маршрута сохранена/);
});

test('сохранение общей точки обновляет карточки, первое отправление, маршруты и подпись утверждения', () => {
    const source = fs.readFileSync(path.resolve(__dirname, '../../../../../assets/controllers/location_edit_controller.js'), 'utf8')
        .replace("import { Controller } from '@hotwired/stimulus';", 'class Controller {}')
        .replace("import { showToast } from '../flash_toast.js';", 'function showToast() {}')
        .replace('export default class extends Controller', 'class LocationEdit extends Controller');
    const appliedLocations = [];
    const refreshCalls = [];
    const locationFieldsController = { applyLocation(location) { appliedLocations.push(location); } };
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
