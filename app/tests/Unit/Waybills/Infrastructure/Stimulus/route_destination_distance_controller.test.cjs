const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../../../../assets/controllers/route_destination_distance_controller.js'), 'utf8')
    .replace("import { Controller } from '@hotwired/stimulus';", 'class Controller {}')
    .replace('export default class extends Controller', 'class DistanceController extends Controller');
const globals = { AbortController, setTimeout: () => 1, clearTimeout() {}, Event: class Event { constructor(type) { this.type = type; } } };
const Controller = vm.runInNewContext(`${source}\nDistanceController;`, globals);

function setup(distance = '') {
    const controller = new Controller();
    const fields = Object.fromEntries(['country', 'city', 'cityType', 'street', 'streetType', 'house', 'latitude', 'longitude'].map(name => [name, { name, value: '' }]));
    fields.country.value = 'Россия';
    fields.city.value = 'Москва';
    fields.latitude.value = '55.7';
    fields.longitude.value = '37.6';
    controller.baseValue = { id: 'base', latitude: 56.8, longitude: 60.6 };
    controller.urlValue = '/cabinet/route/build';
    controller.element = { elements: fields, isConnected: true, closest: () => null };
    controller.distanceTarget = { name: 'distance', value: distance, dispatchEvent() {} };
    controller.hintTarget = { hidden: true, textContent: '' };
    controller.suggestionTarget = { hidden: true, dataset: {}, textContent: '' };
    controller.connect();
    controller.reset();
    return { controller, fields };
}

const response = meters => ({ ok: true, json: async () => ({ data: { routes: [{ distanceMeters: meters }] } }) });

test('подставляет основной маршрут от базы в пустое неизменённое поле', async () => {
    const { controller } = setup();
    let body;
    globals.fetch = async (_, request) => { body = JSON.parse(request.body); return response(371130); };
    await controller.calculate();
    assert.equal(body.points[0].latitude, 56.8);
    assert.equal(body.points[1].longitude, 37.6);
    assert.equal(body.alternates, 0);
    assert.equal(controller.distanceTarget.value, '371');
    assert.equal(controller.suggestionTarget.hidden, true);
});

test('заполненное расстояние не перезаписывается без явного выбора', async () => {
    const { controller } = setup('12');
    globals.fetch = async () => response(1500);
    await controller.calculate();
    assert.equal(controller.distanceTarget.value, '12');
    assert.equal(controller.suggestionTarget.textContent, 'Использовать 2 км');
    controller.choose();
    assert.equal(controller.distanceTarget.value, '2');
    assert.equal(controller.suggestionTarget.hidden, true);
});

test('не перезаписывает ввод и очистку во время расчёта', async () => {
    const { controller } = setup();
    let finish;
    globals.fetch = () => new Promise(resolve => { finish = resolve; });
    const request = controller.calculate();
    controller.distanceTarget.value = '';
    controller.changed({ target: controller.distanceTarget });
    finish(response(2500));
    await request;
    assert.equal(controller.distanceTarget.value, '');
    assert.equal(controller.suggestionTarget.textContent, 'Использовать 3 км');
});

test('старый ответ игнорируется после смены адреса и закрытия модалки', async () => {
    for (const close of [false, true]) {
        const { controller, fields } = setup();
        let finish;
        globals.fetch = () => new Promise(resolve => { finish = resolve; });
        const request = controller.calculate();
        if (close) controller.cancel();
        else {
            fields.city.value = 'Другой';
            controller.changed({ target: fields.city });
        }
        finish(response(2500));
        await request;
        assert.equal(controller.distanceTarget.value, '');
        assert.equal(controller.suggestionTarget.hidden, true);
    }
});

test('без координат или при отказе сервиса остаётся ручной ввод', async () => {
    const { controller, fields } = setup();
    controller.baseValue = { id: 'base', latitude: null, longitude: null };
    globals.fetch = async () => { throw new Error('network'); };
    await controller.calculate();
    assert.match(controller.hintTarget.textContent, /координаты базы/);
    controller.baseValue = { id: 'base', latitude: 0, longitude: 0 };
    fields.latitude.value = '';
    await controller.calculate();
    assert.match(controller.hintTarget.textContent, /координаты адреса/);
    fields.latitude.value = '55.7';
    await controller.calculate();
    assert.match(controller.hintTarget.textContent, /вручную/);
    assert.equal(controller.distanceTarget.value, '');
});

test('смена координат базы отменяет прежнюю подсказку', async () => {
    const { controller } = setup('10');
    globals.fetch = async () => response(5000);
    await controller.calculate();
    assert.equal(controller.suggestionTarget.hidden, false);
    controller.baseSaved({ detail: { location: { id: 'base', latitude: 0, longitude: 0 } } });
    assert.equal(controller.suggestionTarget.hidden, true);
    assert.equal(controller.baseValue.latitude, 0);
    assert.equal(controller.distanceTarget.value, '10');
});
