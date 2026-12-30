const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../../../../assets/controllers/waybill_form_controller.js'), 'utf8')
    .replace("import { Controller } from '@hotwired/stimulus';", 'class Controller {}')
    .replace("import { updateLocationCard, refreshLocationCardActions } from '../location_card.js';", 'function updateLocationCard() {} function refreshLocationCardActions() {}')
    .replace("import { formatStreet } from '../location_address.js';", 'function formatStreet() {}')
    .replace("import { showToast } from '../flash_toast.js';", 'function showToast(message) { globalThis.toast = message; }')
    .replace('export default class WaybillFormController extends Controller', 'class WaybillFormController extends Controller');

const globals = { FormData: class FormData { constructor(form) { this.values = form.values.map(row => [...row]); } entries() { return this.values[Symbol.iterator](); } } };
const Controller = vm.runInNewContext(`${source}\nWaybillFormController;`, globals);

function setup() {
    const controller = new Controller();
    const rows = { innerHTML: 'исходные поездки' };
    const summary = { innerHTML: 'исходный итог' };
    const receipt = { value: 'старая квитанция' };
    const listeners = {};
    const elements = {
        '[data-waybill-form-target~="tripRows"]': rows,
        '[data-waybill-form-target~="autopickResult"]': summary,
        '[name="fillReceipt"]': receipt,
    };
    controller.element = {
        values: [['_token', 'token'], ['from', '2026-01-01'], ['number', 'исходный номер']],
        isConnected: true,
        querySelector: selector => elements[selector],
        addEventListener: (name, callback) => { listeners[name] = callback; },
        removeEventListener: name => { delete listeners[name]; },
    };
    controller.tripDetails = () => [];
    controller.showJsControls = () => {};
    controller.refreshTrips = () => { controller.refreshed = true; };
    const button = { disabled: false, dataset: { previewUrl: '/preview' } };
    const event = { currentTarget: button, preventDefault() {} };
    return { controller, rows, summary, receipt, listeners, button, event };
}

const result = { tripsHtml: '<div>маршрут</div>', resultHtml: '<span>итог</span>', fillReceipt: 'квитанция', initialLocation: { city: 'База' } };

test('обновляет только результат подбора и отправляет текущую форму', async () => {
    const { controller, rows, summary, receipt, button, event } = setup();
    let request;
    globals.fetch = async (url, options) => { request = { url, options }; return { ok: true, json: async () => result }; };
    await controller.previewRoute(event);
    assert.equal(request.url, '/preview');
    assert.equal(request.options.method, 'POST');
    assert.deepEqual(Array.from(request.options.body.entries()), controller.element.values);
    assert.equal(rows.innerHTML, result.tripsHtml);
    assert.equal(summary.innerHTML, result.resultHtml);
    assert.equal(receipt.value, result.fillReceipt);
    assert.equal(controller.initialLocationValue.city, 'База');
    assert.equal(controller.refreshed, true);
    assert.equal(button.disabled, false);
});

test('не заменяет поездки, если пользователь изменил форму во время запроса', async () => {
    const { controller, rows, receipt, listeners, button, event } = setup();
    let finish;
    globals.fetch = () => new Promise(resolve => { finish = resolve; });
    const pending = controller.previewRoute(event);
    controller.element.values[2][1] = 'новый номер';
    listeners.input();
    finish({ ok: true, json: async () => result });
    await pending;
    assert.equal(rows.innerHTML, 'исходные поездки');
    assert.equal(receipt.value, 'старая квитанция');
    assert.equal(controller.element.values[2][1], 'новый номер');
    assert.match(globals.toast, /Форма изменилась/);
    assert.equal(button.disabled, false);
});

test('ошибка подбора сохраняет форму и показывает сообщение сервера', async () => {
    const { controller, rows, event } = setup();
    globals.fetch = async () => ({ ok: false, json: async () => ({ message: 'Укажите конечный одометр.' }) });
    await controller.previewRoute(event);
    assert.equal(rows.innerHTML, 'исходные поездки');
    assert.equal(controller.refreshed, undefined);
    assert.equal(globals.toast, 'Укажите конечный одометр.');
});

test('устаревший выбор обновляет только направления и предлагает выбрать заново', async () => {
    const { controller, rows, receipt, event } = setup();
    const screen = {};
    let refreshed = 0;
    controller.element.closest = () => screen;
    controller.application = { getControllerForElementAndIdentifier: (element, identifier) => {
        assert.equal(element, screen);
        assert.equal(identifier, 'route-destination-modal');
        return { refreshRoutes: async () => { refreshed++; return true; } };
    } };
    globals.fetch = async () => ({ ok: false, json: async () => ({ error: 'destination_selection_outdated', message: 'Направление отсутствует.' }) });
    await controller.previewRoute(event);
    assert.equal(refreshed, 1);
    assert.equal(rows.innerHTML, 'исходные поездки');
    assert.equal(receipt.value, 'старая квитанция');
    assert.equal(controller.element.values[2][1], 'исходный номер');
    assert.match(globals.toast, /Список направлений обновлён/);
});

test('ошибка обновления направлений оставляет форму и просит повторить', async () => {
    const { controller, rows, event } = setup();
    controller.element.closest = () => ({});
    controller.application = { getControllerForElementAndIdentifier: () => ({ refreshRoutes: async () => false }) };
    globals.fetch = async () => ({ ok: false, json: async () => ({ error: 'destination_selection_outdated' }) });
    await controller.previewRoute(event);
    assert.equal(rows.innerHTML, 'исходные поездки');
    assert.match(globals.toast, /Не удалось обновить список направлений/);
});

test('не обновляет направления после изменения формы во время подбора', async () => {
    const { controller, rows, listeners, event } = setup();
    let refreshes = 0;
    controller.element.closest = () => ({});
    controller.application = { getControllerForElementAndIdentifier: () => ({ refreshRoutes: async () => { refreshes++; return true; } }) };
    let finish;
    globals.fetch = () => new Promise(resolve => { finish = resolve; });
    const pending = controller.previewRoute(event);
    controller.element.values[2][1] = 'новый номер';
    listeners.input();
    finish({ ok: false, json: async () => ({ error: 'destination_selection_outdated' }) });
    await pending;
    assert.equal(refreshes, 0);
    assert.equal(rows.innerHTML, 'исходные поездки');
    assert.equal(controller.element.values[2][1], 'новый номер');
    assert.match(globals.toast, /Форма изменилась/);
});
