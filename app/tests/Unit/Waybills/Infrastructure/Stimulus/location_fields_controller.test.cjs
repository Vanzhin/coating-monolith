const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../../../../assets/controllers/location_fields_controller.js'), 'utf8')
    .replace("import { Controller } from '@hotwired/stimulus';", 'class Controller {}')
    .replace(/import \{[^}]+\} from '\.\.\/location_address\.js';/, fs.readFileSync(path.resolve(__dirname, '../../../../../assets/location_address.js'), 'utf8').replaceAll('export ', ''))
    .replace("import { updateLocationCard } from '../location_card.js';", 'function updateLocationCard() {}')
    .replace('export default class extends Controller', 'class LocationFieldsController extends Controller');
let fetchImplementation;
const LocationFieldsController = vm.runInNewContext(`${source}\nLocationFieldsController;`, { Event, AbortController, setTimeout, fetch: (...args) => fetchImplementation(...args) });
const fields = ['country', 'city', 'cityType', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude'];

function input(value = '') {
    return { value, events: [], dataset: {}, dispatchEvent(event) { this.events.push(event.type); } };
}

function locationFields(values = {}, card = true) {
    const controller = new LocationFieldsController();
    controller.cardValue = card;
    for (const field of [...fields, 'locationId']) {
        controller[`${field}Target`] = input(values[field] || '');
        controller[`has${field.charAt(0).toUpperCase() + field.slice(1)}Target`] = true;
    }
    controller.searchInputTarget = input(values.title || '');
    controller.hasSearchInputTarget = true;
    controller.clearButtonTarget = { hidden: false };
    controller.hasClearButtonTarget = true;
    controller.manualIndicatorTarget = { hidden: true };
    controller.hasManualIndicatorTarget = true;
    return controller;
}

function coordinatesFixture(values = {}) {
    const controller = locationFields({ country: 'Россия', city: 'Нижний Тагил', cityType: 'city', streetType: 'street', street: 'Шевченко', house: '10 а', ...values }, false);
    controller.coordinatesDetailsTarget = { dataset: { addressSuggestUrl: '/suggest', addressSuggestToken: 'csrf' }, open: false };
    controller.hasCoordinatesDetailsTarget = true;
    controller.coordinatesErrorTarget = { hidden: true, textContent: '' };
    controller.hasCoordinatesErrorTarget = true;
    controller.latitudeTarget.focus = () => {};
    controller.cityTypeTarget.selectedOptions = [{ dataset: { abbreviation: 'г.' } }];
    controller.streetTypeTarget.selectedOptions = [{ dataset: { abbreviation: 'ул.' } }];
    return controller;
}

function nativeSubmitFixture(values = {}) {
    const controller = coordinatesFixture(values);
    const submissions = [];
    const form = { isConnected: true, requestSubmit(submitter) { submissions.push(submitter ?? null); } };
    controller.element = form;
    controller.connected = true;
    controller.skipSelectedCoordinatesValue = false;
    const event = { defaultPrevented: false, submitter: null, preventDefault() { this.defaultPrevented = true; } };
    return { controller, form, event, submissions };
}

test('нативная форма отправляется один раз после успешной проверки и сохраняет submitter', async () => {
    const { controller, form, event, submissions } = nativeSubmitFixture({ latitude: '0', longitude: '0' });
    const button = { form, isConnected: true, disabled: false };
    event.submitter = button;
    await controller.submitWithCoordinates(event);
    assert.equal(event.defaultPrevented, true);
    assert.deepEqual(submissions, [button]);
    assert.equal(controller.coordinateCheck, null);
});

test('проверка блокирует повторную отправку, ошибку и устаревший выбор', async () => {
    for (const outcome of ['failed', 'changed', 'disconnected', 'success']) {
        const { controller, event, submissions } = nativeSubmitFixture();
        let finish;
        controller.ensureCoordinates = () => new Promise(resolve => { finish = resolve; });
        const pending = controller.submitWithCoordinates(event);
        const second = { defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
        await controller.submitWithCoordinates(second);
        assert.equal(second.defaultPrevented, true);
        if (outcome === 'changed') controller.locationIdTarget.value = 'selected';
        if (outcome === 'disconnected') controller.disconnect();
        finish(outcome !== 'failed');
        await pending;
        assert.equal(submissions.length, outcome === 'success' ? 1 : 0);
    }
});

test('выбор сохранённого адреса базы не запускает проверку и не блокирует обычный POST', async () => {
    const { controller, event, submissions } = nativeSubmitFixture({ locationId: 'existing' });
    controller.skipSelectedCoordinatesValue = true;
    controller.ensureCoordinates = () => { throw new Error('неожиданная проверка'); };
    await controller.submitWithCoordinates(event);
    assert.equal(event.defaultPrevented, false);
    assert.equal(submissions.length, 0);
});

test('выбор сохранённой базы во время проверки не отправляет форму повторно', async () => {
    const { controller, event, submissions } = nativeSubmitFixture();
    controller.skipSelectedCoordinatesValue = true;
    let finish;
    controller.ensureCoordinates = () => new Promise(resolve => { finish = resolve; });
    const pending = controller.submitWithCoordinates(event);
    controller.locationIdTarget.value = 'existing';
    const second = { defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
    await controller.submitWithCoordinates(second);
    finish(true);
    await pending;
    assert.equal(second.defaultPrevented, true);
    assert.equal(submissions.length, 0);
});

test('повторная нативная отправка проходит обработчик без повторной проверки', async () => {
    const { controller, form, event } = nativeSubmitFixture();
    let checks = 0;
    controller.ensureCoordinates = async () => { checks += 1; return true; };
    const second = { defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
    form.requestSubmit = () => { controller.submitWithCoordinates(second); };
    await controller.submitWithCoordinates(event);
    assert.equal(checks, 1);
    assert.equal(second.defaultPrevented, false);
});

test('изменение формы перед повторной отправкой отменяет проверенный результат', async () => {
    for (const fireEvent of [true, false]) {
        const { controller, event, submissions } = nativeSubmitFixture({ latitude: '55', longitude: '37' });
        const pending = controller.submitWithCoordinates(event);
        await Promise.resolve();
        controller.cityTarget.value = 'Другой город';
        if (fireEvent) controller.manualInput({ target: controller.cityTarget });
        await pending;
        assert.equal(submissions.length, 0);
    }
});

test('изменение координат отменяет зависший поиск и позволяет немедленно отправить форму', async () => {
    const { controller, event, submissions } = nativeSubmitFixture();
    let finish;
    let signal;
    fetchImplementation = (_, options) => {
        signal = options.signal;
        return new Promise(resolve => { finish = resolve; });
    };
    const stale = controller.submitWithCoordinates(event);
    controller.latitudeTarget.value = '55';
    controller.manualInput({ target: controller.latitudeTarget });
    controller.longitudeTarget.value = '37';
    controller.manualInput({ target: controller.longitudeTarget });
    assert.equal(signal.aborted, true);

    const retry = { defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
    await controller.submitWithCoordinates(retry);
    assert.equal(retry.defaultPrevented, true);
    assert.equal(submissions.length, 1);

    finish({ ok: true, json: async () => ({ items: [{ country: 'Россия', city: 'Нижний Тагил', cityType: 'city', streetType: 'street', street: 'Шевченко', house: '10 а', latitude: 57.9, longitude: 59.9 }] }) });
    await stale;
    assert.equal(controller.latitudeTarget.value, '55');
    assert.equal(controller.longitudeTarget.value, '37');
    assert.equal(submissions.length, 1);
});

test('выбор сохранённой базы отменяет зависший поиск и разрешает повторный POST', async () => {
    const { controller, event, submissions } = nativeSubmitFixture();
    controller.skipSelectedCoordinatesValue = true;
    let finish;
    controller.ensureCoordinates = () => new Promise(resolve => { finish = resolve; });
    const stale = controller.submitWithCoordinates(event);
    controller.locationIdTarget.value = 'existing';
    controller.coordinatesInputChanged(controller.locationIdTarget);

    const retry = { defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
    await controller.submitWithCoordinates(retry);
    assert.equal(retry.defaultPrevented, false);
    finish(true);
    await stale;
    assert.equal(submissions.length, 0);
});

test('изменение предприятия отменяет ожидание, но не сбрасывает введённые координаты', async () => {
    const { controller, event } = nativeSubmitFixture();
    let finish;
    let signal;
    fetchImplementation = (_, options) => {
        signal = options.signal;
        return new Promise(resolve => { finish = resolve; });
    };
    const stale = controller.submitWithCoordinates(event);
    controller.enterpriseTarget.value = 'Склад';
    controller.manualInput({ target: controller.enterpriseTarget });
    assert.equal(signal.aborted, true);
    assert.equal(controller.coordinateCheck, null);
    controller.latitudeTarget.value = '55';
    controller.longitudeTarget.value = '37';
    controller.enterpriseTarget.value = 'Завод';
    controller.manualInput({ target: controller.enterpriseTarget });
    assert.equal(controller.latitudeTarget.value, '55');
    assert.equal(controller.longitudeTarget.value, '37');
    finish({ ok: true, json: async () => ({ items: [] }) });
    await stale;
});

test('подтверждение конфликта допускает только проверенные адрес и координаты', () => {
    const { controller, form } = nativeSubmitFixture();
    const original = { country: 'Россия', city: 'Омск', cityType: 'city', streetType: 'street', street: 'Мира', house: '1', enterprise: 'Склад', latitude: '55.900', longitude: '37.0' };
    const current = { ...original };
    form.elements = { namedItem: name => ({ value: original[name.slice(9, -1)] ?? '' }) };
    controller.reviewSource = { elements: { namedItem: name => ({ value: current[name.slice(9, -1)] ?? '' }) } };
    controller.reviewValue = { ...original, latitude: 55.9, longitude: 37 };
    controller.reviewWarningTarget = { hidden: true }; controller.hasReviewWarningTarget = true;
    controller.reviewSubmitTarget = { disabled: false }; controller.hasReviewSubmitTarget = true;
    assert.equal(controller.updateReviewState(), true);
    assert.equal(controller.reviewSubmitTarget.disabled, false);

    for (const change of [{ street: 'Другая' }, { house: '2' }, { latitude: null }, { longitude: 38 }]) {
        controller.reviewValue = { ...original, ...change };
        const event = { defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
        controller.confirmReview(event);
        assert.equal(event.defaultPrevented, true);
        assert.equal(controller.reviewWarningTarget.hidden, false);
        assert.equal(controller.reviewSubmitTarget.disabled, true);
    }

    controller.reviewValue = { ...original };
    current.enterprise = 'Новый завод';
    assert.equal(controller.updateReviewState(), false);
    current.enterprise = original.enterprise;
    original.country = current.country = ' Россия ';
    original.street = current.street = '  Мира   Победы  ';
    controller.reviewValue = { ...original, country: 'Россия', street: 'Мира Победы' };
    assert.equal(controller.updateReviewState(), true);
    original.city = current.city = 'Км №1';
    controller.reviewValue = { ...original, country: 'Россия', street: 'Мира Победы', city: 'Км No1' };
    assert.equal(controller.updateReviewState(), false);
});

test('сохранение находит координаты по полному совпадающему адресу', async () => {
    const controller = coordinatesFixture();
    let request;
    fetchImplementation = async (url, options) => {
        request = { url, options };
        return { ok: true, json: async () => ({ items: [{ country: 'Россия', city: 'Нижний Тагил', cityType: 'city', streetType: 'street', street: 'Шевченко', house: '10а', latitude: 57.9, longitude: 59.9 }] }) };
    };

    assert.equal(await controller.ensureCoordinates(), true);
    assert.equal(request.url, '/suggest');
    assert.equal(request.options.headers['X-CSRF-Token'], 'csrf');
    assert.equal(JSON.parse(request.options.body).query, 'Россия, г. Нижний Тагил, ул. Шевченко, д. 10 а');
    assert.equal(controller.latitudeTarget.value, '57.9');
    assert.equal(controller.longitudeTarget.value, '59.9');
    assert.deepEqual(controller.latitudeTarget.events, ['input']);
});

test('ручные координаты сохраняются без запроса, включая нулевые', async () => {
    const controller = coordinatesFixture({ latitude: '0', longitude: '0' });
    fetchImplementation = async () => { throw new Error('запрос не должен выполняться'); };
    assert.equal(await controller.ensureCoordinates(), true);
    assert.equal(controller.coordinatesDetailsTarget.open, false);
});

test('дом и помещения с одинаковыми координатами считаются одной точкой', async () => {
    const controller = coordinatesFixture();
    const house = { country: 'Россия', city: 'Нижний Тагил', cityType: 'city', streetType: 'street', street: 'Шевченко', house: '10 а', latitude: 57.9, longitude: 59.9 };
    fetchImplementation = async () => ({ ok: true, json: async () => ({ items: [house, { ...house, label: 'помещение 1', latitude: '57.9', longitude: '59.9' }, { ...house, label: 'квартира 1' }] }) });

    assert.equal(await controller.ensureCoordinates(), true);
    assert.equal(controller.latitudeTarget.value, '57.9');
    assert.equal(controller.longitudeTarget.value, '59.9');
});

test('неоднозначный адрес, другой дом и недоступная DaData требуют ручного ввода', async () => {
    const candidate = { country: 'Россия', city: 'Нижний Тагил', cityType: 'city', streetType: 'street', street: 'Шевченко', house: '10 а', latitude: 57.9, longitude: 59.9 };
    for (const fetchResult of [
        async () => ({ ok: true, json: async () => ({ items: [candidate, { ...candidate, latitude: 58.1 }] }) }),
        async () => ({ ok: true, json: async () => ({ items: [{ ...candidate, house: '11' }] }) }),
        async () => ({ ok: false }),
        async () => ({ ok: true, json: async () => ({ items: [{ ...candidate, latitude: null }] }) }),
        async () => ({ ok: true, json: async () => ({ items: [candidate, { ...candidate, longitude: null }] }) }),
    ]) {
        fetchImplementation = fetchResult;
        const controller = coordinatesFixture();
        assert.equal(await controller.ensureCoordinates(), false);
        assert.equal(controller.coordinatesDetailsTarget.open, true);
        assert.equal(controller.coordinatesErrorTarget.hidden, false);
        assert.equal(controller.latitudeTarget.value, '');
    }
});

test('неполные и некорректные ручные координаты не проходят проверку', async () => {
    for (const values of [{ latitude: '57', longitude: '' }, { latitude: '91', longitude: '59' }, { latitude: 'не число', longitude: '59' }]) {
        const controller = coordinatesFixture(values);
        assert.equal(await controller.ensureCoordinates(), false);
        assert.equal(controller.coordinatesDetailsTarget.open, true);
        assert.equal(controller.coordinatesErrorTarget.hidden, false);
    }
});

test('запоздалый ответ не заменяет ручной ввод или изменённый адрес', async () => {
    for (const [changedField, fireEvent] of [['latitude', true], ['house', true], ['house', false]]) {
        const controller = coordinatesFixture();
        let resolve;
        fetchImplementation = () => new Promise((done) => { resolve = done; });
        const pending = controller.ensureCoordinates();
        controller[`${changedField}Target`].value = changedField === 'house' ? '12' : '55';
        if (fireEvent) controller.manualInput({ target: controller[`${changedField}Target`] });
        resolve({ ok: true, json: async () => ({ items: [{ country: 'Россия', city: 'Нижний Тагил', cityType: 'city', streetType: 'street', street: 'Шевченко', house: '10 а', latitude: 57.9, longitude: 59.9 }] }) });
        assert.equal(await pending, false);
        assert.equal(controller[`${changedField}Target`].value, changedField === 'house' ? '12' : '55');
        assert.equal(controller.longitudeTarget.value, '');
    }
});

test('shared address fields fill, read and clear coordinates without affecting another component', () => {
    const first = locationFields({ enterprise: 'Склад' }, false);
    const second = locationFields({ city: 'Казань', latitude: '1', longitude: '2' }, false);
    first.fill({ city: 'Москва', streetType: 'street', latitude: 0, longitude: 0 }, true);
    assert.equal(first.cityTarget.value, 'Москва');
    assert.equal(first.enterpriseTarget.value, 'Склад');
    assert.equal(first.read().latitude, 0);
    first.manualInput({ target: first.streetTypeTarget });
    assert.equal(first.latitudeTarget.value, '');
    assert.equal(first.longitudeTarget.value, '');
    assert.equal(second.latitudeTarget.value, '1');
    assert.equal(second.cityTarget.value, 'Казань');
});

test('поля существующей точки не отправляются вместе с профилем, новый адрес остаётся доступным', () => {
    const controller = locationFields({ locationId: 'saved-id' }, false);
    controller.referenceFieldsTarget = { disabled: false };
    controller.hasReferenceFieldsTarget = true;
    controller.refresh();
    assert.equal(controller.referenceFieldsTarget.disabled, true);
    controller.locationIdTarget.value = '';
    controller.refresh();
    assert.equal(controller.referenceFieldsTarget.disabled, false);
});

test('координаты доступны для незавершённого ручного адреса, но не для выбранной точки', () => {
    const controller = locationFields({ locationId: 'saved-id', country: 'Россия', city: 'Москва', cityType: 'city', street: 'Новая', house: '1' });
    controller.hasLinkedTarget = true;
    controller.linkedTarget = input('1');
    controller.seenAddressInput = () => ({ value: 'Россия|Москва|city||Старая|1|' });
    controller.refresh();
    assert.equal(controller.latitudeTarget.readOnly, false);
    assert.equal(controller.longitudeTarget.readOnly, false);
    controller.streetTarget.value = 'Старая';
    controller.refresh();
    assert.equal(controller.latitudeTarget.readOnly, true);
    assert.equal(controller.longitudeTarget.readOnly, true);
    controller.locationIdTarget.value = '';
    controller.refresh();
    assert.equal(controller.latitudeTarget.readOnly, false);
});

test('connect only updates clear visibility without changing location values', () => {
    const values = { locationId: 'location-id', country: 'Россия', city: 'Москва', cityType: 'city', street: 'Лесная', house: '1', enterprise: 'Склад' };
    const controller = locationFields(values);

    controller.connect();

    assert.equal(controller.clearButtonTarget.hidden, false);
    assert.equal(controller.toggleManual, undefined);
    assert.equal(LocationFieldsController.targets.includes('manualButton'), false);
    assert.equal(LocationFieldsController.targets.includes('fieldsPanel'), false);
    for (const [field, value] of Object.entries(values)) {
        assert.equal(controller[`${field}Target`].value, value);
        assert.deepEqual(controller[`${field}Target`].events, []);
    }
});

test('an empty location hides clear after connect', () => {
    const controller = locationFields();

    controller.connect();

    assert.equal(controller.hasLocation(), false);
    assert.equal(controller.clearButtonTarget.hidden, true);
});

test('a default city type alone does not create a location', () => {
    const controller = locationFields({ cityType: 'city' });
    controller.connect();
    assert.equal(controller.hasLocation(), false);
    assert.equal(controller.clearButtonTarget.hidden, true);
});

test('country alone is a location and enables clear', () => {
    const controller = locationFields({ country: 'Россия' });

    controller.connect();

    assert.equal(controller.hasLocation(), true);
    assert.equal(controller.clearButtonTarget.hidden, false);

    controller.countryTarget.value = '  ';
    assert.equal(controller.hasLocation(), false);
    controller.locationIdTarget.value = 'selected-id';
    assert.equal(controller.hasLocation(), true);
});

test('a selected or created location replaces all destination fields and enables clear', () => {
    const controller = locationFields();
    controller.connect();

    controller.addCreated({ id: 'selected-id', country: 'Россия', city: 'Мытищи', cityType: 'city', street: 'Мира', house: '8', enterprise: 'Склад' });

    assert.equal(controller.locationIdTarget.value, 'selected-id');
    assert.equal(controller.countryTarget.value, 'Россия');
    assert.equal(controller.cityTarget.value, 'Мытищи');
    assert.equal(controller.cityTypeTarget.value, 'city');
    assert.equal(controller.streetTarget.value, 'Мира');
    assert.equal(controller.houseTarget.value, '8');
    assert.equal(controller.enterpriseTarget.value, 'Склад');
    assert.deepEqual(controller.locationIdTarget.events, ['change']);
    assert.equal(controller.cityTarget.events.at(-1), 'input');
    assert.equal(controller.clearButtonTarget.hidden, false);
});

test('DaData fills an unlinked editable address, preserving enterprise and zero coordinates', () => {
    const controller = locationFields({ locationId: 'old', enterprise: 'Склад' });
    controller.linkedTarget = input('1'); controller.hasLinkedTarget = true;
    controller.locationProofTarget = input('proof'); controller.hasLocationProofTarget = true;
    controller.manualDetailsTarget = { open: false }; controller.hasManualDetailsTarget = true;
    controller.select({ detail: { source: 'dadata', country: 'Россия', city: 'Москва', cityType: '', streetType: 'street', street: 'Лесная', house: '', latitude: 0, longitude: 0 } });
    assert.equal(controller.locationIdTarget.value, '');
    assert.equal(controller.linkedTarget.value, '0');
    assert.equal(controller.locationProofTarget.value, '');
    assert.equal(controller.enterpriseTarget.value, 'Склад');
    assert.equal(controller.cityTypeTarget.value, '');
    assert.equal(controller.streetTypeTarget.value, 'street');
    assert.equal(controller.latitudeTarget.value, 0);
    assert.equal(controller.longitudeTarget.value, 0);
    assert.equal(controller.manualDetailsTarget.open, true);
    controller.houseTarget.value = '2';
    controller.refresh({ target: controller.houseTarget });
    assert.equal(controller.latitudeTarget.value, '');
    assert.equal(controller.longitudeTarget.value, '');
});

test('DaData organization replaces enterprise and address without linking or affecting another form', () => {
    const controller = locationFields({ locationId: 'old', enterprise: 'Ручное предприятие', latitude: '1', longitude: '2' });
    const other = locationFields({ locationId: 'other', enterprise: 'Другая точка', latitude: '3', longitude: '4' });
    const seen = input('старый адрес');
    controller.linkedTarget = input('1'); controller.hasLinkedTarget = true;
    controller.locationProofTarget = input('старое подтверждение'); controller.hasLocationProofTarget = true;
    controller.manualDetailsTarget = { open: false }; controller.hasManualDetailsTarget = true;
    controller.seenAddressInput = () => seen;

    controller.select({ detail: { source: 'dadata', enterprise: 'ООО Организация', country: 'Россия', city: 'Казань', cityType: 'city', street: 'Новая', house: '1', latitude: 0, longitude: 0 } });

    assert.equal(controller.locationIdTarget.value, '');
    assert.equal(controller.linkedTarget.value, '0');
    assert.equal(controller.locationProofTarget.value, '');
    assert.equal(seen.value, '');
    assert.equal(controller.enterpriseTarget.value, 'ООО Организация');
    assert.equal(controller.cityTarget.value, 'Казань');
    assert.equal(controller.latitudeTarget.value, 0);
    assert.equal(controller.longitudeTarget.value, 0);
    assert.equal(controller.manualDetailsTarget.open, true);
    assert.equal(other.locationIdTarget.value, 'other');
    assert.equal(other.enterpriseTarget.value, 'Другая точка');
    assert.equal(other.latitudeTarget.value, '3');

    controller.enterpriseTarget.value = 'Уточнённое название';
    controller.refresh({ target: controller.enterpriseTarget });
    assert.equal(controller.latitudeTarget.value, 0);
    controller.houseTarget.value = '2';
    controller.refresh({ target: controller.houseTarget });
    assert.equal(controller.enterpriseTarget.value, 'Уточнённое название');
    assert.equal(controller.latitudeTarget.value, '');
    assert.equal(controller.longitudeTarget.value, '');
});

test('clear removes the complete destination and the visible typeahead value', () => {
    const controller = locationFields({ locationId: 'location-id', country: 'Россия', city: 'Москва', title: 'Россия, Москва' });
    controller.searchInputTarget.value = 'Россия, Москва';
    controller.connect();

    controller.clear();

    for (const field of [...fields, 'locationId']) assert.equal(controller[`${field}Target`].value, '');
    assert.equal(controller.searchInputTarget.value, '');
    assert.deepEqual(controller.locationIdTarget.events, ['input', 'change']);
    assert.equal(controller.clearButtonTarget.hidden, true);

    controller.addCreated({ id: 'country-only-id', country: 'Россия' });
    assert.equal(controller.locationIdTarget.value, 'country-only-id');
    assert.equal(controller.hasLocation(), true);
    assert.equal(controller.clearButtonTarget.hidden, false);
});

test('connect leaves ordinary editable location forms unchanged', () => {
    const controller = locationFields({ country: 'Россия', city: 'Москва' }, false);

    controller.connect();

    assert.equal(controller.countryTarget.value, 'Россия');
    assert.equal(controller.cityTarget.value, 'Москва');
    assert.deepEqual(controller.countryTarget.events, []);

    controller.select({ detail: { country: 'Россия', city: 'Мытищи', cityType: 'city' } });
    assert.equal(controller.cityTarget.value, 'Мытищи');
    assert.equal(controller.cityTypeTarget.value, 'city');
    assert.deepEqual(controller.cityTarget.events, ['input']);
});


test('ordinary forms update the optional selected-location indicator only', () => {
    const controller = locationFields({ locationId: 'selected-id', country: 'Россия' }, false);
    controller.selectedIndicatorTarget = { hidden: true };
    controller.hasSelectedIndicatorTarget = true;

    controller.connect();

    assert.equal(controller.selectedIndicatorTarget.hidden, false);
    assert.deepEqual(controller.countryTarget.events, []);

    controller.locationIdTarget.value = '';
    controller.refresh();
    assert.equal(controller.selectedIndicatorTarget.hidden, true);

    controller.addCreated({ id: 'created-id', country: 'Россия' });
    assert.equal(controller.selectedIndicatorTarget.hidden, false);
});


test('manual address editing clears the stale catalog selection', () => {
    const controller = locationFields({ locationId: 'base-id', country: 'Россия', city: 'База', title: 'Россия, База' }, false);
    controller.selectedIndicatorTarget = { hidden: false };
    controller.hasSelectedIndicatorTarget = true;
    controller.cityTarget.value = 'Новый адрес';

    controller.refresh({ type: 'input', target: controller.cityTarget });

    assert.equal(controller.locationIdTarget.value, '');
    assert.equal(controller.searchInputTarget.value, 'Россия, Новый адрес');
    assert.equal(controller.searchInputTarget.dataset.manualAddress, 'true');
    assert.equal(controller.manualIndicatorTarget.hidden, false);
    assert.equal(controller.cityTarget.value, 'Новый адрес');
    assert.deepEqual(controller.locationIdTarget.events, ['change']);
    assert.equal(controller.selectedIndicatorTarget.hidden, true);

    controller.cityTypeTarget.value = 'village';
    controller.locationIdTarget.value = 'reselected-id';
    controller.refresh({ type: 'change', target: controller.cityTypeTarget });
    assert.equal(controller.locationIdTarget.value, '');
});

test('manual address edits invalidate the picker without rewriting its text', () => {
    const controller = locationFields({ locationId: 'A', country: 'Россия', city: 'Старая' });
    controller.searchInputTarget.value = 'Незаконченный поиск';
    let invalidated = 0;
    controller.application = { getControllerForElementAndIdentifier: (element) => {
        assert.equal(element, controller.searchInputTarget);
        return { acceptManualInput() { invalidated++; } };
    } };
    controller.cityTarget.value = 'Новая';
    controller.refresh({ target: controller.cityTarget });
    assert.equal(invalidated, 1);
    assert.equal(controller.searchInputTarget.value, 'Незаконченный поиск');
    assert.equal(controller.locationIdTarget.value, '');
});

test('адрес поездки берётся из выбора и сбрасывается при ручной правке без изменения поиска', () => {
    const controller = locationFields();
    const label = { textContent: '' };
    const row = { dataset: { tripAddress: 'Старый адрес' }, querySelector: selector => selector === '[data-role="destination"]' ? label : null, closest: () => null };
    controller.element = { closest: () => row };
    controller.linkedTarget = input('0'); controller.hasLinkedTarget = true;
    controller.addCreated({ id: 'point', country: 'Россия', city: 'Омск', address: 'Россия, г. Омск', title: 'Другое название' });
    assert.equal(row.dataset.tripAddress, 'Россия, г. Омск');
    assert.equal(label.textContent, 'Россия, г. Омск');
    controller.searchInputTarget.value = 'Незавершённый поиск';
    controller.cityTarget.value = 'Казань';
    controller.refresh({ target: controller.cityTarget });
    assert.equal(row.dataset.tripAddress, '');
    assert.equal(controller.cityTarget.value, 'Казань');
    assert.equal(controller.searchInputTarget.value, 'Незавершённый поиск');
});

test('черновик и подсказка DaData раскрывают поля без сетевого форматирования', () => {
    const controller = locationFields({ city: 'Казань' });
    const row = { dataset: { tripAddress: 'Устаревший адрес' }, querySelector: () => null, closest: () => null };
    controller.element = { closest: () => row };
    controller.fallbackDetailsTarget = { open: false, hidden: true }; controller.hasFallbackDetailsTarget = true;
    controller.manualDetailsTarget = { open: false }; controller.hasManualDetailsTarget = true;
    controller.searchInputTarget.value = 'Запрос';
    fetchImplementation = () => { throw new Error('Неожиданный сетевой запрос'); };
    controller.connect();
    assert.equal(controller.fallbackDetailsTarget.hidden, false);
    assert.equal(controller.fallbackDetailsTarget.open, true);
    assert.equal(controller.manualDetailsTarget.open, true);
    assert.equal(controller.searchInputTarget.value, 'Запрос');
    controller.select({ detail: { source: 'dadata', city: 'Томск', street: 'Ленина' } });
    assert.equal(row.dataset.tripAddress, '');
    assert.equal(controller.cityTarget.value, 'Томск');
    assert.equal(controller.searchInputTarget.value, 'Запрос');
    assert.equal(controller.fallbackDetailsTarget.hidden, false);
    assert.equal(controller.manualDetailsTarget.open, true);
});

test('ошибка отправки не прячет незавершённый адрес связанной точки', () => {
    const controller = locationFields({ locationId: 'point', country: 'Россия', city: 'Новый город' });
    controller.linkedTarget = input('1'); controller.hasLinkedTarget = true;
    controller.seenAddressInput = () => ({ value: 'Россия|Старый город|||||' });
    controller.referenceFieldsTarget = { disabled: true }; controller.hasReferenceFieldsTarget = true;
    controller.fallbackDetailsTarget = { open: false, hidden: true }; controller.hasFallbackDetailsTarget = true;
    controller.manualDetailsTarget = { open: false }; controller.hasManualDetailsTarget = true;
    controller.searchInputTarget.value = 'Набранный запрос';
    controller.connect();
    assert.equal(controller.referenceFieldsTarget.disabled, false);
    assert.equal(controller.fallbackDetailsTarget.hidden, false);
    assert.equal(controller.manualDetailsTarget.open, true);
    assert.equal(controller.cityTarget.value, 'Новый город');
    assert.equal(controller.searchInputTarget.value, 'Набранный запрос');
});

test('пустой seenAddress после POST сохраняет ручной адрес, а явный выбор возвращает режим справочника', () => {
    const controller = locationFields({ locationId: 'point', country: 'Россия', city: 'Черновик', latitude: '55', longitude: '37' });
    controller.linkedTarget = input('1'); controller.hasLinkedTarget = true;
    controller.seenAddressInput = () => ({ value: '' });
    controller.fallbackDetailsTarget = { open: false, hidden: true }; controller.hasFallbackDetailsTarget = true;
    controller.manualDetailsTarget = { open: false }; controller.hasManualDetailsTarget = true;
    controller.searchInputTarget.value = 'Набранный поиск';
    controller.connect();
    assert.equal(controller.fallbackDetailsTarget.hidden, false);
    assert.equal(controller.fallbackDetailsTarget.open, true);
    assert.equal(controller.manualDetailsTarget.open, true);
    assert.equal(controller.latitudeTarget.readOnly, false);
    assert.equal(controller.longitudeTarget.readOnly, false);
    assert.equal(controller.cityTarget.value, 'Черновик');
    assert.equal(controller.searchInputTarget.value, 'Набранный поиск');
    controller.refresh();
    assert.equal(controller.latitudeTarget.readOnly, false);
    controller.addCreated({ id: 'selected', country: 'Россия', city: 'Москва', latitude: '56', longitude: '38' });
    assert.equal(controller.latitudeTarget.readOnly, true);
    assert.equal(controller.longitudeTarget.readOnly, true);
    assert.equal(controller.manualDetailsTarget.open, false);
});

test('пустой seenAddress не разблокирует поля обычной связанной точки в reference-fieldset', () => {
    const controller = locationFields({ locationId: 'point', country: 'Россия', city: 'Москва' });
    controller.linkedTarget = input('1'); controller.hasLinkedTarget = true;
    controller.seenAddressInput = () => ({ value: '' });
    controller.referenceFieldsTarget = { disabled: true }; controller.hasReferenceFieldsTarget = true;
    controller.fallbackDetailsTarget = { open: true, hidden: false }; controller.hasFallbackDetailsTarget = true;
    controller.manualDetailsTarget = { open: true }; controller.hasManualDetailsTarget = true;
    controller.connect();
    assert.equal(controller.referenceFieldsTarget.disabled, true);
    assert.equal(controller.latitudeTarget.readOnly, true);
    assert.equal(controller.fallbackDetailsTarget.hidden, true);
    assert.equal(controller.manualDetailsTarget.open, false);
});

test('invalid search opens only its own ancestor details and fallback', () => {
    const first = locationFields();
    const second = locationFields();
    const outer = { tagName: 'DETAILS', open: false, parentElement: null };
    const inner = { tagName: 'DETAILS', open: false, parentElement: outer, hidden: true };
    const other = { tagName: 'DETAILS', open: false, hidden: true };
    first.searchInputTarget.parentElement = inner;
    first.hasFallbackDetailsTarget = true;
    first.fallbackDetailsTarget = inner;
    second.fallbackDetailsTarget = other;
    second.hasFallbackDetailsTarget = true;
    first.showSearch({ target: second.searchInputTarget });
    assert.equal(inner.hidden, true);
    first.showSearch({ target: first.searchInputTarget });
    assert.equal(inner.hidden, false);
    assert.equal(inner.open, true);
    assert.equal(outer.open, true);
    assert.equal(other.open, false);
    assert.equal(other.hidden, true);
});

test('typing into search preserves the query while the previous selection is cleared', () => {
    const controller = locationFields({ country: 'Россия', city: 'Старая' });
    controller.searchInputTarget.value = 'Новая';
    controller.refresh({ type: 'change', target: controller.locationIdTarget });
    controller.refresh({ type: 'input', target: controller.searchInputTarget });
    assert.equal(controller.searchInputTarget.value, 'Новая');
});

test('поиск базы и автомобиля сохраняет ввод при сбросе выбранной точки', () => {
    for (const form of ['base', 'vehicle']) {
        const controller = locationFields({ locationId: 'old', country: 'Россия', city: 'Москва' }, false);
        controller.referenceFieldsTarget = { disabled: false }; controller.hasReferenceFieldsTarget = true;
        controller.searchInputTarget.value = `Поиск ${form}`;
        controller.locationIdTarget.value = '';
        controller.refresh({ type: 'change', target: controller.locationIdTarget });
        controller.refresh({ type: 'input', target: controller.searchInputTarget });
        assert.equal(controller.searchInputTarget.value, `Поиск ${form}`);
        assert.equal(controller.referenceFieldsTarget.disabled, false);
        assert.equal(controller.cityTarget.value, 'Москва');
        controller.addCreated({ id: 'new', country: 'Россия', city: 'Омск', address: 'Россия, г. Омск' });
        assert.equal(controller.locationIdTarget.value, 'new');
        assert.equal(controller.cityTarget.value, 'Омск');
        assert.equal(controller.referenceFieldsTarget.disabled, true);
    }
});

test('typeahead clearing the hidden id unlinks and clears the old card', () => {
    const controller = locationFields({ locationId: 'old', country: 'Россия', city: 'Старая' });
    controller.linkedTarget = input('1');
    controller.hasLinkedTarget = true;
    let cleared = 0;
    controller.clearCard = () => { cleared++; };
    controller.locationIdTarget.value = '';
    controller.refresh({ type: 'change', target: controller.locationIdTarget });
    assert.equal(controller.linkedTarget.value, '0');
    assert.equal(cleared, 1);
});

test('выбор точки сохраняет её подпись, а ручное изменение удаляет её', () => {
    const controller = locationFields();
    const proof = input();
    const seen = input();
    const row = {
        dataset: {},
        querySelector(selector) {
            if (selector === 'input[name$="[locationProof]"]') return proof;
            if (selector === 'input[name$="[seenAddress]"]') return seen;
            return null;
        },
        closest: () => null,
    };
    controller.element = { closest: () => row };
    controller.addCreated({ id: 'selected-id', country: 'Россия', city: 'Москва', approvalProof: 'signed-point' });
    assert.equal(proof.value, 'signed-point');

    controller.cityTarget.value = 'Другой город';
    controller.refresh({ type: 'input', target: controller.cityTarget });
    assert.equal(proof.value, '');
});

test('manual address without catalog id is visible in the search field', () => {
    const controller = locationFields({ country: 'Россия', city: 'Курган', street: 'Пичугина', house: '6 к 2' }, false);
    controller.selectedIndicatorTarget = { hidden: false };
    controller.hasSelectedIndicatorTarget = true;

    controller.connect();

    assert.equal(controller.locationIdTarget.value, '');
    assert.equal(controller.searchInputTarget.value, 'Россия, Курган, Пичугина, 6 к 2');
    assert.equal(controller.searchInputTarget.dataset.manualAddress, 'true');
    assert.equal(controller.manualIndicatorTarget.hidden, false);
    assert.equal(controller.selectedIndicatorTarget.hidden, true);
});

test('сохранение точки с предприятием использует address в поездке и title в остальных формах', () => {
    const location = { id: 'point', country: 'Россия', city: 'Москва', enterprise: 'Склад', title: 'Россия, г. Москва, Склад', address: 'Россия, г. Москва' };
    const trip = locationFields({}, true);
    const profile = locationFields({}, false);
    trip.applyLocation(location);
    profile.applyLocation(location);
    assert.equal(trip.searchInputTarget.value, location.address);
    assert.equal(profile.searchInputTarget.value, location.title);
    assert.equal(trip.enterpriseTarget.value, 'Склад');
    assert.equal(profile.enterpriseTarget.value, 'Склад');
});

test('programmatic catalog selection keeps its id and visible title', () => {
    const controller = locationFields({ locationId: 'selected-id', title: 'Россия, Выбранная' }, false);
    for (const field of fields) {
        const target = controller[`${field}Target`];
        target.dispatchEvent = (event) => {
            target.events.push(event.type);
            controller.refresh({ type: event.type, target });
        };
    }

    controller.select({ detail: { id: 'selected-id', country: 'Россия', city: 'Выбранная', cityType: 'city' } });

    assert.equal(controller.locationIdTarget.value, 'selected-id');
    assert.equal(controller.searchInputTarget.value, 'Россия, Выбранная');
    assert.equal(controller.cityTarget.value, 'Выбранная');
    assert.deepEqual(controller.locationIdTarget.events, []);
});

test('card collapses native manual details on connect, closes after selection and opens after clear', () => {
    const controller = locationFields({ locationId: 'selected-id', country: 'Россия', city: 'Москва' });
    controller.manualDetailsTarget = { open: true };
    controller.hasManualDetailsTarget = true;
    controller.fallbackDetailsTarget = { open: true, hidden: false };
    controller.hasFallbackDetailsTarget = true;

    controller.connect();
    assert.equal(controller.fallbackDetailsTarget.hidden, true);
    assert.equal(controller.manualDetailsTarget.open, false);
    assert.equal(LocationFieldsController.targets.includes('manualDetails'), true);
    assert.equal(LocationFieldsController.targets.includes('manualButton'), false);
    assert.equal(LocationFieldsController.targets.includes('fieldsPanel'), false);

    controller.manualDetailsTarget.open = true;
    controller.select({ detail: { country: 'Россия', city: 'Мытищи' } });
    assert.equal(controller.manualDetailsTarget.open, false);

    controller.clear();
    assert.equal(controller.manualDetailsTarget.open, true);
    assert.equal(controller.cityTarget.value, '');
});
