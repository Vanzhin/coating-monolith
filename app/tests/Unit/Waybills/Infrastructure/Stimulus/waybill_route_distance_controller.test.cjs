const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../../../../assets/controllers/waybill_route_distance_controller.js'), 'utf8')
    .replace("import { Controller } from '@hotwired/stimulus';", 'class Controller {}')
    .replace('export default class extends Controller', 'class RouteDistanceController extends Controller');
const globals = { AbortController, setTimeout, clearTimeout, Event: class Event { constructor(type) { this.type = type; } } };
const Controller = vm.runInNewContext(`${source}\nRouteDistanceController;`, globals);

function row(latitude, longitude, distance = '', origin = 'manual') {
    const hint = { hidden: true, textContent: '' };
    const retry = { hidden: true };
    const options = { hidden: true, children: [], replaceChildren() { this.children = []; }, appendChild(button) { this.children.push(button); } };
    const template = { content: { firstElementChild: { cloneNode: () => ({ dataset: {}, textContent: '' }) } } };
    const inputs = { distance: { value: distance, dispatchEvent() { this.dispatched = true; } }, origin: { value: origin } };
    const result = {
        isConnected: true, location: { latitude, longitude }, inputs, hint, retry, options,
        querySelector(selector) {
            return {
                '[data-role="route-distance-hint"]': hint,
                '[data-role="route-distance-retry"]': retry,
                '[data-role="route-distance-options"]': options,
                '[data-role="route-distance-option"]': template,
            }[selector];
        },
    };
    return result;
}

function setup(rows = [row('55.4', '65.3')]) {
    const form = {
        initialLocationValue: { latitude: '56.8', longitude: '60.6' },
        tripRows: () => rows,
        destination: (item) => item.location,
        input: (item, field) => item.inputs[field],
    };
    const controller = new Controller();
    controller.element = { isConnected: true };
    controller.application = { getControllerForElementAndIdentifier: () => form };
    controller.urlValue = '/cabinet/route/build';
    controller.connect();
    return { controller, form, rows };
}

function response(...distances) {
    return { ok: true, json: async () => ({ data: { routes: distances.map((distanceMeters) => ({ distanceMeters })) } }) };
}

test('переводит метры в километры, удаляет повторы и подставляет основной маршрут', async () => {
    const { controller, rows } = setup();
    let payload;
    globals.fetch = async (url, options) => { payload = JSON.parse(options.body); return response(371130, 378798, 379100); };
    await controller.calculate(rows[0]);
    assert.equal(payload.points[0].latitude, 56.8);
    assert.equal(payload.points[1].longitude, 65.3);
    assert.equal(payload.alternates, 2);
    assert.equal(rows[0].inputs.distance.value, '371');
    assert.equal(rows[0].inputs.distance.dispatched, true);
    assert.deepEqual(rows[0].options.children.map((button) => button.textContent), ['371 км', '379 км']);
});

test('граница 500 метров: короткий основной маршрут не подменяется альтернативой', async () => {
    const { controller, rows } = setup();
    globals.fetch = async () => response(499, 500, 1499, 1500);
    await controller.calculate(rows[0]);
    assert.equal(rows[0].inputs.distance.value, '');
    assert.deepEqual(rows[0].options.children.map((button) => button.textContent), ['1 км', '2 км']);
});

test('не затирает ручной ввод или очистку во время запроса', async () => {
    const { controller, rows } = setup();
    let finish;
    globals.fetch = () => new Promise((resolve) => { finish = resolve; });
    const pending = controller.calculate(rows[0]);
    rows[0].inputs.distance.value = '';
    controller.distanceChanged({ target: { name: 'trips[0][distance]', closest: () => rows[0] } });
    finish(response(1500));
    await pending;
    assert.equal(rows[0].inputs.distance.value, '');
    assert.equal(rows[0].options.children[0].textContent, '2 км');
});

test('устаревший ответ не подставляется после смены точки или удаления строки', async () => {
    for (const remove of [false, true]) {
        const { controller, rows } = setup();
        const original = rows[0];
        let finish;
        globals.fetch = () => new Promise((resolve) => { finish = resolve; });
        const pending = controller.calculate(original);
        if (remove) rows.pop();
        else original.location.latitude = '55.9';
        controller.tripsChanged();
        finish(response(2000));
        await pending;
        assert.equal(original.inputs.distance.value, '');
        assert.equal(original.options.hidden, true);
    }
});

test('при отсутствии координат и ошибке сети сохраняет ручной ввод', async () => {
    const { controller, rows } = setup([row('', '')]);
    let calls = 0;
    globals.fetch = async () => { calls++; throw new Error('offline'); };
    await controller.calculate(rows[0]);
    assert.equal(calls, 0);
    assert.match(rows[0].hint.textContent, /Нет координат/);
    rows[0].location = { latitude: '55.4', longitude: '65.3' };
    rows[0].inputs.distance.value = '23';
    await controller.calculate(rows[0]);
    assert.equal(rows[0].inputs.distance.value, '23');
    assert.match(rows[0].hint.textContent, /вручную/);
});

test('для обратной поездки сохраняет скопированное расстояние и предлагает новый вариант', async () => {
    const first = row('55.4', '65.3', '371');
    const { controller, rows } = setup([first]);
    const reverse = row('56.8', '60.6', '371');
    let payload;
    globals.fetch = async (url, options) => { payload = JSON.parse(options.body); return response(370400); };
    rows.push(reverse);
    controller.tripsChanged();
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(payload.points[0].latitude, 55.4);
    assert.equal(payload.points[1].latitude, 56.8);
    assert.equal(reverse.inputs.distance.value, '371');
    assert.equal(reverse.options.children[0].textContent, '370 км');
});

test('при подключении и для автоматических поездок запрос не выполняется', async () => {
    let calls = 0;
    globals.fetch = async () => { calls++; return response(1000); };
    const automatic = row('55.4', '65.3', '', 'automatic');
    const { controller } = setup([automatic]);
    await controller.calculate(automatic);
    assert.equal(calls, 0);
});

test('точка назначения одной поездки меняет отправление следующей и отменяет старые ответы', async () => {
    const first = row('55', '65');
    const second = row('54', '64');
    const { controller } = setup([first, second]);
    let finish;
    globals.fetch = () => new Promise((resolve) => { finish = resolve; });
    const pending = controller.calculate(second);
    first.location.latitude = '56';
    controller.tripsChanged();
    finish(response(5000));
    await pending;
    assert.equal(second.inputs.distance.value, '');
    assert.equal(second.options.hidden, true);
});

test('выбор варианта явным нажатием заменяет расстояние и обновляет форму', async () => {
    const { controller, rows } = setup([row('55', '65', '10')]);
    globals.fetch = async () => response(12000, 15000);
    await controller.calculate(rows[0]);
    assert.equal(rows[0].inputs.distance.value, '10');
    controller.choose({ currentTarget: { dataset: { kilometers: '15' }, closest: () => rows[0] } });
    assert.equal(rows[0].inputs.distance.value, '15');
    assert.equal(rows[0].inputs.distance.dispatched, true);
});

test('после выбора точки расчёт автоматически запускается и для заполненного поля', async () => {
    const { controller, rows } = setup([row('55', '65', '10')]);
    let calls = 0;
    globals.fetch = async () => { calls++; return response(12000); };
    controller.locationSelected({ target: { closest: () => rows[0] } });
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(calls, 1);
    assert.equal(rows[0].inputs.distance.value, '10');
    assert.equal(rows[0].options.children[0].textContent, '12 км');
});

test('ручной ввод координат запускает расчёт после паузы, без потери фокуса', async () => {
    const { controller, rows } = setup();
    let callback;
    let calls = 0;
    const originalSetTimeout = globals.setTimeout;
    const originalClearTimeout = globals.clearTimeout;
    globals.setTimeout = (fn) => { callback = fn; return 1; };
    globals.clearTimeout = () => {};
    globals.fetch = async () => { calls++; return response(12500); };
    try {
        controller.coordinateInput({ isTrusted: true, target: { name: 'trips[0][longitude]', closest: () => rows[0] } });
        assert.equal(calls, 0);
        callback();
        await new Promise((resolve) => setImmediate(resolve));
        assert.equal(calls, 1);
        assert.equal(rows[0].inputs.distance.value, '13');
    } finally {
        globals.setTimeout = originalSetTimeout;
        globals.clearTimeout = originalClearTimeout;
    }
});

test('после отключения контроллера запоздавший ответ не меняет расстояние', async () => {
    const { controller, rows } = setup();
    let finish;
    globals.fetch = () => new Promise((resolve) => { finish = resolve; });
    const pending = controller.calculate(rows[0]);
    controller.disconnect();
    finish(response(1000));
    await pending;
    assert.equal(rows[0].inputs.distance.value, '');
});
