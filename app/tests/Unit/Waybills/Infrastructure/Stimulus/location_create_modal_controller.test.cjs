const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const modal = { shown: 0, hidden: 0, show() { ++this.shown; }, hide() { ++this.hidden; } };
const window = { bootstrap: { Modal: { getOrCreateInstance: () => modal } } };
const document = { getElementById: () => ({}) };
const source = fs.readFileSync(path.resolve(__dirname, '../../../../../assets/controllers/location_create_modal_controller.js'), 'utf8')
    .replace("import { Controller } from '@hotwired/stimulus';", 'class Controller {}')
    .replace('export default class extends Controller', 'class LocationCreateModalController extends Controller');
const context = { Event, window, document, setTimeout, fetch: null };
const LocationCreateModalController = vm.runInNewContext(`${source}\nLocationCreateModalController;`, context);

function input() {
    return { value: '', events: [], focused: false, dispatchEvent(event) { this.events.push(event.type); }, focus() { this.focused = true; } };
}

function modalController() {
    const controller = new LocationCreateModalController();
    for (const field of ['country', 'city', 'cityType', 'street', 'house', 'enterprise', 'searchInput']) controller[`${field}Target`] = input();
    controller.cityTypeTarget.dataset = { defaultCityType: 'city' };
    controller.errorBoxTarget = { textContent: '', classList: { add() {}, remove() {} } };
    controller.titleTarget = { textContent: '' };
    controller.searchPanelTarget = { hidden: true };
    controller.formPanelTarget = { hidden: false };
    controller.createButtonTarget = { hidden: true };
    controller.backButtonTarget = { hidden: true };
    controller.submitButtonTarget = { hidden: false };
    return controller;
}

test('picker opens the standard modal with search and create actions', () => {
    const controller = modalController();
    const requester = { createUrlValue: '/quick' };

    controller.openPicker(requester);

    assert.equal(controller.titleTarget.textContent, 'Найти или создать точку');
    assert.equal(controller.searchPanelTarget.hidden, false);
    assert.equal(controller.formPanelTarget.hidden, true);
    assert.equal(controller.createButtonTarget.hidden, false);
    assert.equal(controller.submitButtonTarget.hidden, true);
    assert.deepEqual(controller.searchInputTarget.events, ['input']);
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

    controller.openPicker(requester);
    assert.equal(controller.cityTarget.value, '');
    assert.equal(controller.streetTarget.value, '');
    assert.equal(controller.enterpriseTarget.value, '');
    assert.deepEqual(controller.searchInputTarget.events, ['input', 'input']);
    controller.searchInputTarget.value = 'Новый поиск';
    controller.showCreate();
    assert.equal(controller.cityTarget.value, '');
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

test('a late response cannot replace a newer modal session', async () => {
    const controller = modalController();
    controller.element = { dataset: { quickToken: 'token' } };
    let resolve;
    context.fetch = () => new Promise(done => { resolve = done; });
    let created = false;
    controller.open('', { createUrlValue: '/quick', addCreated() { created = true; } });
    const request = controller.submit();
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
