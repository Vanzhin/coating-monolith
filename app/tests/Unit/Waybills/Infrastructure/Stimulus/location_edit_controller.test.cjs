const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const addressFields = require('./location_fields_fixture.cjs');

const source = fs.readFileSync(path.resolve(__dirname, '../../../../../assets/controllers/location_edit_controller.js'), 'utf8')
    .replace("import { Controller } from '@hotwired/stimulus';", 'class Controller {}')
    .replace("import { withPending } from '../pending';", fs.readFileSync(path.resolve(__dirname, '../../../../../assets/pending.js'), 'utf8').replace('export async function', 'async function'))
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
    controller.submitTarget = addressFields.pendingButton();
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
    controller.dispatch = (name, options) => { controller.lastEvent = { name, ...options }; };
    controller.application = { getControllerForElementAndIdentifier: (_element, identifier) => identifier === 'location-fields' ? addressFields(controller) : ({ refreshRoutes: async () => { calls.push('refresh'); return refreshResult; } }) };
    controller.openLocation({
        locationId: 'one', updateUrl: '/update', locationProof: 'seen-proof', locationCountry: 'Россия', locationCityType: 'city',
        locationCity: 'Москва', locationStreet: 'Лесная', locationHouse: '1', locationEnterprise: 'Склад',
        locationLatitude: '55', locationLongitude: '37',
    });
    return { controller, calls, toasts };
}

test('общий редактор принимает данные точки и сообщает результат сохранения', async () => {
    const { controller } = fixture(true, async () => ({ ok: true, json: async () => ({ id: 'other' }) }));
    controller.openLocation({
        locationId: 'other', updateUrl: '/locations/other', locationProof: 'other-proof',
        locationCity: 'Казань', locationStreetType: 'avenue', locationLatitude: '0', locationLongitude: '0',
    });
    assert.equal(controller.formTarget.action, '/locations/other');
    assert.equal(controller.cityTarget.value, 'Казань');
    assert.equal(controller.streetTypeTarget.value, 'avenue');
    assert.equal(controller.latitudeTarget.value, '0');
    assert.equal(controller.proofTarget.value, 'other-proof');

    await controller.submit({ preventDefault() {} });

    assert.equal(controller.lastEvent.name, 'saved');
    assert.equal(controller.lastEvent.detail.location.id, 'other');
});

test('отказ сервера и ответ с другим ID не сообщают об успешном сохранении', async () => {
    for (const response of [
        { ok: false, json: async () => ({ message: 'Недостаточно прав' }) },
        { ok: true, json: async () => ({ id: 'other' }) },
    ]) {
        const { controller } = fixture(true, async () => response);
        controller.cityTarget.value = 'Несохранённый город';
        await controller.submit({ preventDefault() {} });
        assert.equal(controller.lastEvent, undefined);
        assert.equal(controller.cityTarget.value, 'Несохранённый город');
        assert.equal(controller.errorBoxTarget.hidden, false);
    }
});

test('редактор не отправляет точку, пока компонент не подтвердил координаты', async () => {
    const { controller, calls } = fixture();
    const fields = addressFields(controller);
    fields.ensureCoordinates = async () => false;
    controller.application = { getControllerForElementAndIdentifier: () => fields };

    await controller.submit({ preventDefault() {} });

    assert.deepEqual(calls, []);
    assert.equal(controller.busy, false);
});

test('редактор показывает ожидание во время проверки и восстанавливает кнопку при отказе', async () => {
    const { controller, calls } = fixture();
    const fields = addressFields(controller);
    let finish;
    fields.ensureCoordinates = () => new Promise((resolve) => { finish = resolve; });
    controller.application = { getControllerForElementAndIdentifier: () => fields };
    const pending = controller.submit({ preventDefault() {} });

    assert.equal(controller.submitTarget.disabled, true);
    assert.equal(controller.submitTarget.classList.contains('is-pending'), true);
    assert.equal(controller.submitTarget.attributes['aria-busy'], 'true');
    finish(false);
    await pending;
    assert.deepEqual(calls, []);
    assert.equal(controller.submitTarget.disabled, false);
    assert.equal(controller.submitTarget.classList.contains('is-pending'), false);
    assert.equal(controller.submitTarget.attributes['aria-busy'], undefined);
});

test('редактор отправляет координаты, полученные перед сохранением', async () => {
    const { controller, calls } = fixture();
    const fields = addressFields(controller);
    fields.ensureCoordinates = async () => {
        controller.latitudeTarget.value = '57.9';
        controller.longitudeTarget.value = '59.9';
        return true;
    };
    controller.application = { getControllerForElementAndIdentifier: () => fields };

    await controller.submit({ preventDefault() {} });

    assert.equal(calls[0].options.body.values['location[latitude]'], '57.9');
    assert.equal(calls[0].options.body.values['location[longitude]'], '59.9');
});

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
    await new Promise(setImmediate);
    assert.equal(calls[0].options.body.values['location[street]'], 'Лесная');
    assert.ok(controls.every((control) => control.disabled));
    let prevented = false;
    listeners['hide.bs.modal']({ preventDefault() { prevented = true; } });
    assert.equal(prevented, true);
    controller.openLocation({ locationId: 'other', locationStreet: 'Другая' });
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
    await new Promise(setImmediate);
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
        assert.equal(calls.length, 1);
    });
}

test('изменение только предприятия сохраняет координаты', async () => {
    const { controller, calls, toasts } = fixture('changed');
    controller.enterpriseTarget.value = 'Новый склад';
    await controller.submit({ preventDefault() {} });
    assert.equal(calls[0].options.body.values['location[latitude]'], '55');
    assert.equal(calls[0].options.body.values['location[longitude]'], '37');
    assert.equal(calls.length, 1);
    assert.match(toasts[0].message, /Адрес сохранён/);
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
    assert.equal(controller.lastEvent.detail.location.id, 'one');
    assert.equal(controller.cityTarget.value, 'Мой введённый город');
    assert.match(toasts[0].message, /Адрес сохранён/);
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
