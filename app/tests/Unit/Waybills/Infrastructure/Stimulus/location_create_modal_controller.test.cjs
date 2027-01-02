const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const addressFields = require('./location_fields_fixture.cjs');

const modal = { shown: 0, hidden: 0, show() { ++this.shown; }, hide() { ++this.hidden; } };
const window = { bootstrap: { Modal: { getOrCreateInstance: () => modal } } };
const document = { getElementById: () => ({}) };
const source = fs.readFileSync(path.resolve(__dirname, '../../../../../assets/controllers/location_create_modal_controller.js'), 'utf8')
    .replace("import { Controller } from '@hotwired/stimulus';", 'class Controller {}')
    .replace("import { withPending } from '../pending';", fs.readFileSync(path.resolve(__dirname, '../../../../../assets/pending.js'), 'utf8').replace('export async function', 'async function'))
    .replace(/import \{[^}]+\} from '\.\.\/location_address\.js';/, fs.readFileSync(path.resolve(__dirname, '../../../../../assets/location_address.js'), 'utf8').replaceAll('export ', ''))
    .replace('export default class extends Controller', 'class LocationCreateModalController extends Controller');
const context = { Event, window, document, setTimeout, fetch: null };
const LocationCreateModalController = vm.runInNewContext(`${source}\nLocationCreateModalController;`, context);

function input() {
    return { value: '', events: [], focused: false, dispatchEvent(event) { this.events.push(event.type); }, focus() { this.focused = true; } };
}

function modalController() {
    const controller = new LocationCreateModalController();
    for (const field of ['country', 'city', 'cityType', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude', 'searchInput']) {
        controller[`${field}Target`] = input();
        controller[`has${field.charAt(0).toUpperCase() + field.slice(1)}Target`] = true;
    }
    controller.cityTypeTarget.dataset = { defaultCityType: 'city' };
    controller.errorBoxTarget = { textContent: '', classList: { add() {}, remove() {} } };
    controller.titleTarget = { textContent: '' };
    controller.searchPanelTarget = { hidden: true };
    controller.formPanelTarget = { hidden: false };
    controller.createButtonTarget = { hidden: true };
    controller.backButtonTarget = { hidden: true };
    controller.submitButtonTarget = addressFields.pendingButton();
    controller.addressFields = () => addressFields(controller);
    return controller;
}

test('DaData selection opens the editor without creating or closing and preserves the enterprise', () => {
    const controller = modalController();
    const shown = modal.shown;
    let selected = false;
    controller.openPicker({ addCreated() { selected = true; } });
    controller.enterpriseTarget.value = 'Склад';
    const before = modal.hidden;
    controller.selectLocation({ target: controller.searchInputTarget, detail: { source: 'dadata', city: 'Москва', cityType: '', streetType: 'street', street: 'Лесная', house: '', latitude: 0, longitude: 0 } });
    assert.equal(selected, false);
    assert.equal(modal.hidden, before);
    assert.equal(controller.formPanelTarget.hidden, false);
    assert.equal(controller.enterpriseTarget.value, 'Склад');
    assert.equal(controller.cityTypeTarget.value, '');
    assert.equal(controller.countryTarget.focused, true);
    assert.equal(controller.streetTypeTarget.value, 'street');
    assert.equal(controller.latitudeTarget.value, 0);
    controller.addressFields().manualInput({ target: controller.houseTarget });
    assert.equal(controller.latitudeTarget.value, '');
    assert.equal(controller.longitudeTarget.value, '');
    modal.shown = shown;
});

test('organization selection opens only its editor and submits manually corrected fields on confirmation', async () => {
    const controller = modalController();
    const other = modalController();
    const shown = modal.shown;
    controller.element = { dataset: { quickToken: 'token' } };
    let created = null;
    controller.openPicker({ createUrlValue: '/quick', addCreated(value) { created = value; } });
    other.enterpriseTarget.value = 'Другое предприятие';
    other.cityTarget.value = 'Другой город';
    controller.enterpriseTarget.value = 'Старое предприятие';
    let requests = 0;
    let body;
    context.fetch = async (_url, options) => {
        requests++;
        body = JSON.parse(options.body);
        return { status: 201, json: async () => ({ data: { id: 'new' } }) };
    };
    const hidden = modal.hidden;

    controller.selectLocation({ target: controller.searchInputTarget, detail: { source: 'dadata', enterprise: 'ООО Организация', country: 'Россия', city: 'Казань', cityType: 'city', street: 'Новая', house: '1', latitude: 0, longitude: 0 } });

    assert.equal(requests, 0);
    assert.equal(created, null);
    assert.equal(modal.hidden, hidden);
    assert.equal(controller.formPanelTarget.hidden, false);
    assert.equal(controller.enterpriseTarget.value, 'ООО Организация');
    assert.equal(controller.cityTarget.value, 'Казань');
    assert.equal(controller.latitudeTarget.value, 0);
    assert.equal(controller.longitudeTarget.value, 0);
    assert.equal(other.enterpriseTarget.value, 'Другое предприятие');
    assert.equal(other.cityTarget.value, 'Другой город');

    controller.enterpriseTarget.value = 'Уточнённое название';
    controller.houseTarget.value = '2';
    controller.addressFields().manualInput({ target: controller.houseTarget });
    await controller.submit();
    assert.equal(requests, 1);
    assert.equal(body.enterprise, 'Уточнённое название');
    assert.equal(body.house, '2');
    assert.equal(body.latitude, '');
    assert.equal(body.longitude, '');
    assert.equal(created.id, 'new');
    modal.shown = shown;
});

test('ordinary address selection submits the previously entered enterprise after confirmation', async () => {
    const controller = modalController();
    const shown = modal.shown;
    controller.element = { dataset: {} };
    controller.openPicker({ createUrlValue: '/quick', addCreated() {} });
    controller.enterpriseTarget.value = 'Введённое предприятие';
    let body;
    context.fetch = async (_url, options) => {
        body = JSON.parse(options.body);
        return { status: 422, json: async () => ({ message: 'Укажите дом' }) };
    };
    controller.selectLocation({ target: controller.searchInputTarget, detail: { source: 'dadata', country: 'Россия', city: 'Москва', cityType: 'city', street: 'Лесная' } });
    assert.equal(body, undefined);
    await controller.submit();
    assert.equal(body.enterprise, 'Введённое предприятие');
    assert.equal(body.city, 'Москва');
    modal.shown = shown;
});

test('delayed picker focus does not return to the hidden search after choosing DaData', async () => {
    const controller = modalController();
    const shown = modal.shown;
    controller.openPicker({ addCreated() {} });
    controller.selectLocation({ target: controller.searchInputTarget, detail: { source: 'dadata', country: 'Россия', city: 'Москва', cityType: 'city', street: 'Лесная', house: '' } });

    assert.equal(controller.houseTarget.focused, true);
    await new Promise(resolve => setTimeout(resolve, 230));
    assert.equal(controller.searchInputTarget.focused, false);
    modal.shown = shown;
});

test('picker opens the standard modal with search and create actions', () => {
    const controller = modalController();
    const requester = { createUrlValue: '/quick' };

    controller.openPicker(requester);

    assert.equal(controller.titleTarget.textContent, 'Найти или создать адрес');
    assert.equal(controller.searchPanelTarget.hidden, false);
    assert.equal(controller.formPanelTarget.hidden, true);
    assert.equal(controller.createButtonTarget.hidden, false);
    assert.equal(controller.submitButtonTarget.hidden, true);
    assert.deepEqual(controller.searchInputTarget.events, []);
    controller._openPickerSearch();
    assert.deepEqual(controller.searchInputTarget.events, ['input']);
    assert.equal(controller.searchInputTarget.focused, true);
    assert.equal(modal.shown, 1);

    controller.searchInputTarget.value = 'Москва';
    controller.showCreate();
    assert.equal(controller.cityTarget.value, '');
    assert.equal(controller.searchPanelTarget.hidden, true);
    assert.equal(controller.formPanelTarget.hidden, false);
    assert.equal(controller.backButtonTarget.hidden, false);
    assert.equal(controller.submitButtonTarget.hidden, false);

    controller.streetTarget.value = 'Лесная';
    controller.enterpriseTarget.value = 'Склад';
    controller.showSearch();
    assert.equal(controller.searchPanelTarget.hidden, false);
    assert.equal(controller.formPanelTarget.hidden, true);
    controller.searchInputTarget.value = 'Другой запрос';
    controller.showCreate();
    assert.equal(controller.cityTarget.value, '');
    assert.equal(controller.streetTarget.value, 'Лесная');
    assert.equal(controller.enterpriseTarget.value, 'Склад');

    controller._modalShown = true;
    controller.openPicker(requester);
    assert.equal(controller.cityTarget.value, '');
    assert.equal(controller.streetTarget.value, '');
    assert.equal(controller.enterpriseTarget.value, '');
    assert.deepEqual(controller.searchInputTarget.events, ['input', 'input']);
    controller.searchInputTarget.value = 'Новый поиск';
    controller.showCreate();
    assert.equal(controller.cityTarget.value, '');
});

test('picker waits for the modal and cancels pending search when closed or switched to creation', () => {
    const controller = modalController();
    const listeners = {};
    let cancelled = 0;
    controller.application = { getControllerForElementAndIdentifier: () => ({ cancelSearch() { cancelled++; } }) };
    const modalElement = {
        addEventListener(name, listener) { listeners[name] = listener; },
        removeEventListener(name) { delete listeners[name]; },
    };
    controller.element = { querySelector: () => modalElement };
    controller.connect();
    controller.openPicker({});
    assert.deepEqual(controller.searchInputTarget.events, []);
    listeners['shown.bs.modal']();
    assert.deepEqual(controller.searchInputTarget.events, ['input']);
    listeners['hide.bs.modal']();
    assert.equal(cancelled, 2);
    listeners['hidden.bs.modal']();
    controller.openPicker({});
    controller.showCreate();
    listeners['shown.bs.modal']();
    assert.deepEqual(controller.searchInputTarget.events, ['input']);
    controller.disconnect();
    assert.deepEqual(Object.keys(listeners), []);
});

test('selecting a found location returns it to the trip requester and closes the modal', () => {
    const controller = modalController();
    const location = { id: 'location-id', title: 'Москва' };
    let received = null;
    controller.openPicker({ addCreated(value) { received = value; } });
    const before = modal.hidden;

    controller.selectLocation({ detail: location, target: controller.searchInputTarget });

    assert.equal(received, location);
    assert.equal(modal.hidden, before + 1);
});

test('the existing create-only entry point remains available to other location forms', () => {
    const controller = modalController();

    controller.open('Мытищи', { createUrlValue: '/quick' });

    assert.equal(controller.cityTarget.value, '');
    assert.equal(controller.cityTypeTarget.value, 'city');
    assert.equal(controller.searchPanelTarget.hidden, true);
    assert.equal(controller.formPanelTarget.hidden, false);
    assert.equal(controller.backButtonTarget.hidden, true);
    assert.equal(controller.submitButtonTarget.hidden, false);
});

test('создание точки отправляет JSON с CSRF-токеном', async () => {
    const controller = modalController();
    controller.element = { dataset: { quickToken: 'csrf-token' } };
    controller.countryTarget.value = 'Россия';
    controller.cityTarget.value = 'Город';
    controller.cityTypeTarget.value = 'city';
    let received = null;
    context.fetch = async (url, options) => {
        received = { url, options };
        return { status: 201, json: async () => ({ data: { id: 'location-id', title: 'Россия, г. Город' } }) };
    };
    let created = null;
    controller._requester = { createUrlValue: '/quick', addCreated(value) { created = value; } };

    await controller.submit();

    assert.equal(received.url, '/quick');
    assert.equal(received.options.headers['Content-Type'], 'application/json');
    const body = JSON.parse(received.options.body);
    assert.equal(body._token, 'csrf-token');
    assert.equal(body.city, 'Город');
    assert.equal(body.cityType, 'city');
    assert.equal(created.id, 'location-id');
});

test('validation error keeps structured address and zero coordinates for retry', async () => {
    const controller = modalController();
    controller.element = { dataset: { quickToken: 'csrf-token' } };
    let created = null;
    controller.open('', { createUrlValue: '/quick', addCreated(value) { created = value; } });
    Object.assign(controller.cityTarget, { value: 'Тестоград' });
    controller.streetTypeTarget.value = 'avenue';
    controller.streetTarget.value = 'Примерный';
    controller.latitudeTarget.value = '0';
    controller.longitudeTarget.value = '0';
    const requests = [];
    context.fetch = async (_url, options) => {
        requests.push(JSON.parse(options.body));
        return requests.length === 1
            ? { status: 422, json: async () => ({ message: 'Укажите дом' }) }
            : { status: 201, json: async () => ({ data: { id: 'new-location' } }) };
    };
    const hidden = modal.hidden;
    await controller.submit();
    assert.equal(modal.hidden, hidden);
    assert.equal(controller.errorBoxTarget.textContent, 'Укажите дом');
    assert.equal(controller.streetTypeTarget.value, 'avenue');
    assert.equal(controller.latitudeTarget.value, '0');
    assert.equal(controller.longitudeTarget.value, '0');
    controller.houseTarget.value = '2, корп. 1';
    await controller.submit();
    assert.equal(requests[1].streetType, 'avenue');
    assert.equal(requests[1].house, '2, корп. 1');
    assert.equal(requests[1].latitude, '0');
    assert.equal(requests[1].longitude, '0');
    assert.equal(created.id, 'new-location');
});

test('a late response cannot replace a newer modal session', async () => {
    const controller = modalController();
    controller.element = { dataset: { quickToken: 'token' } };
    let resolve;
    context.fetch = () => new Promise(done => { resolve = done; });
    let created = false;
    controller.open('', { createUrlValue: '/quick', addCreated() { created = true; } });
    const request = controller.submit();
    await new Promise(setImmediate);
    controller.open('', { createUrlValue: '/quick', addCreated() { created = true; } });
    controller.cityTarget.value = 'Новый ввод';
    resolve({ status: 201, json: async () => ({ data: { id: 'old' } }) });
    await request;
    assert.equal(created, false);
    assert.equal(controller.cityTarget.value, 'Новый ввод');
});

test('network errors preserve the entered address', async () => {
    const controller = modalController();
    controller.element = { dataset: {} };
    controller.open('', { createUrlValue: '/quick' });
    controller.cityTarget.value = 'Курган';
    controller.streetTarget.value = 'Ленина';
    context.fetch = async () => { throw new Error('offline'); };
    await controller.submit();
    assert.equal(controller.cityTarget.value, 'Курган');
    assert.equal(controller.streetTarget.value, 'Ленина');
    assert.match(controller.errorBoxTarget.textContent, /Сетевая ошибка/);
});

test('создание точки не отправляется, пока компонент не подтвердил координаты', async () => {
    const controller = modalController();
    controller.element = { dataset: {} };
    controller.open('', { createUrlValue: '/quick' });
    const fields = addressFields(controller);
    fields.ensureCoordinates = async () => false;
    controller.addressFields = () => fields;
    let sent = false;
    context.fetch = async () => { sent = true; };

    await controller.submit();

    assert.equal(sent, false);
    assert.equal(controller.submitButtonTarget.disabled, false);
});

test('создание показывает ожидание во время проверки и восстанавливает кнопку при отказе', async () => {
    const controller = modalController();
    controller.element = { dataset: {} };
    controller.open('', { createUrlValue: '/quick' });
    const fields = addressFields(controller);
    let finish;
    let checks = 0;
    fields.ensureCoordinates = () => { checks++; return new Promise((resolve) => { finish = resolve; }); };
    controller.addressFields = () => fields;
    const pending = controller.submit();

    assert.equal(controller.submitButtonTarget.disabled, true);
    assert.equal(controller.submitButtonTarget.classList.contains('is-pending'), true);
    assert.equal(controller.submitButtonTarget.attributes['aria-busy'], 'true');
    await controller.submit();
    assert.equal(checks, 1);
    finish(false);
    await pending;
    assert.equal(controller.submitButtonTarget.disabled, false);
    assert.equal(controller.submitButtonTarget.classList.contains('is-pending'), false);
    assert.equal(controller.submitButtonTarget.attributes['aria-busy'], undefined);
});

test('создание отправляет координаты, полученные перед сохранением, без второго нажатия', async () => {
    const controller = modalController();
    controller.element = { dataset: { quickToken: 'token' } };
    controller.open('', { createUrlValue: '/quick', addCreated() {} });
    const fields = addressFields(controller);
    fields.ensureCoordinates = async () => {
        controller.latitudeTarget.value = '57.9';
        controller.longitudeTarget.value = '59.9';
        return true;
    };
    controller.addressFields = () => fields;
    let body;
    context.fetch = async (_url, options) => {
        body = JSON.parse(options.body);
        return { status: 201, json: async () => ({ id: 'new' }) };
    };

    await controller.submit();

    assert.equal(body.latitude, '57.9');
    assert.equal(body.longitude, '59.9');
});

for (const outcome of ['created', 'error', 'network']) {
    test(`returning to search invalidates a late ${outcome} response without losing either draft`, async () => {
        const controller = modalController();
        controller.element = { dataset: {} };
        let finish;
        context.fetch = () => new Promise((resolve, reject) => {
            finish = outcome === 'network' ? () => reject(new Error('offline')) : () => resolve({
                status: outcome === 'created' ? 201 : 422,
                json: async () => outcome === 'created' ? { data: { id: 'old' } } : { message: 'Ошибка' },
            });
        });
        let created = false;
        controller.openPicker({ createUrlValue: '/quick', addCreated() { created = true; } });
        controller.showCreate();
        controller.cityTarget.value = 'Черновик города';
        const request = controller.submit();
        await new Promise(setImmediate);
        const before = modal.hidden;
        controller.showSearch();
        controller.searchInputTarget.value = 'Новый запрос';
        finish();
        await request;
        assert.equal(created, false);
        assert.equal(modal.hidden, before);
        assert.equal(controller.searchPanelTarget.hidden, false);
        assert.equal(controller.searchInputTarget.value, 'Новый запрос');
        assert.equal(controller.cityTarget.value, 'Черновик города');
        assert.equal(controller.errorBoxTarget.textContent, '');
        assert.equal(controller.submitButtonTarget.disabled, false);
    });
}

test('create action cancels only its own picker search, including keyboard events', () => {
    const first = modalController();
    const second = modalController();
    let cancelledFirst = 0;
    let cancelledSecond = 0;
    first.application = { getControllerForElementAndIdentifier: (input) => {
        assert.equal(input, first.searchInputTarget);
        return { cancelSearch() { cancelledFirst++; } };
    } };
    second.application = { getControllerForElementAndIdentifier: () => ({ cancelSearch() { cancelledSecond++; } }) };
    first.showCreate({ type: 'typeahead:create', target: second.searchInputTarget });
    assert.equal(cancelledFirst, 0);
    first.showCreate({ type: 'typeahead:create', target: first.searchInputTarget });
    assert.equal(cancelledFirst, 1);
    assert.equal(cancelledSecond, 0);
    assert.equal(first.searchPanelTarget.hidden, true);
});
