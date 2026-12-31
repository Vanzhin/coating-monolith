const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../../../../assets/controllers/waybill_form_controller.js'), 'utf8')
    .replace("import { Controller } from '@hotwired/stimulus';", 'class Controller {}')
    .replace("import { updateLocationCard, refreshLocationCardActions } from '../location_card.js';", 'function updateLocationCard() {} function refreshLocationCardActions() {}')
    .replace("import { showToast } from '../flash_toast.js';", 'function showToast(message) { globalThis.toast = message; }')
    .replace('export default class WaybillFormController extends Controller', 'class WaybillFormController extends Controller');
const browserGlobals = { window: {} };
const WaybillFormController = vm.runInNewContext(`${source}\nWaybillFormController;`, browserGlobals);

test('сохранённая точка обновляет неизменённые поездки, сохраняя незавершённый ввод', () => {
    const controller = new WaybillFormController();
    const screen = {};
    const applied = [];
    const makeRow = (city) => {
        const host = {};
        const label = { textContent: 'Старый адрес' };
        const fields = { read: () => ({ city, cityType: 'city' }), seenAddressInput: () => ({ value: '|Москва|city||||' }), applyLocation: location => applied.push(location.id) };
        return { host, label, fields, row: { dataset: { tripLocationId: 'point' }, querySelector(selector) {
            if (selector === '[data-controller~="location-fields"]') return host;
            if (selector === '[data-role="destination"]') return label;
            return null;
        } } };
    };
    const unchanged = makeRow('Москва');
    const pending = makeRow('Незавершённый адрес');
    const receipt = { value: 'old' };
    controller.element = {
        closest: () => screen,
        querySelectorAll: selector => selector === '[data-trip-location-id]' ? [unchanged.row, pending.row] : [],
        querySelector: () => receipt,
    };
    controller.initialLocationValue = { id: 'point', city: 'Москва' };
    controller.application = { getControllerForElementAndIdentifier: (element, name) => name === 'location-edit'
        ? { hasProofTarget: true, proofTarget: { value: 'old' } }
        : element === unchanged.host ? unchanged.fields : pending.fields };
    controller.refreshTrips = () => {};
    browserGlobals.CSS = { escape: value => value };

    controller.locationSaved({ target: screen, detail: { location: { id: 'point', city: 'Казань', title: 'Название', address: 'Новый адрес', receipt: 'new' } } });

    assert.equal(controller.initialLocationValue.city, 'Казань');
    assert.deepEqual(applied, ['point']);
    assert.equal(unchanged.label.textContent, 'Новый адрес');
    assert.equal(pending.label.textContent, 'Старый адрес');
    assert.equal(receipt.value, 'old');
    assert.match(browserGlobals.toast, /незавершённый ввод/);
});

test('редактор точки открывается без receipt листа', () => {
    const controller = new WaybillFormController();
    const screen = {};
    let opened;
    controller.element = { closest: () => screen };
    controller.application = { getControllerForElementAndIdentifier: () => ({ openLocation: data => { opened = data; } }) };
    controller.editLocation({ preventDefault() {}, currentTarget: { dataset: { locationId: 'point' } } });
    assert.equal(opened.locationId, 'point');
    assert.equal('locationReceipt' in opened, false);
});

test('повторные ссылки обновляются, а отвязанный или незавершённый адрес не теряется', () => {
    const controller = new WaybillFormController();
    const screen = {};
    const makeRow = (seen, city, id = 'point', linked = '1') => {
        const host = {};
        const label = { textContent: 'Старый адрес' };
        const fields = {
            hasLocationIdTarget: true, locationIdTarget: { value: id },
            hasLinkedTarget: true, linkedTarget: { value: linked },
            read: () => ({ city, cityType: 'city' }),
            seenAddressInput: () => ({ value: seen }),
            locationProofInput: () => ({ value: 'другой proof' }),
            applyLocation(location) { this.applied = location; },
        };
        const row = { dataset: { tripLocationId: 'point' }, querySelector(selector) {
            if (selector === '[data-controller~="location-fields"]') return host;
            if (selector === '[data-role="destination"]') return label;
            return null;
        } };
        const trigger = { dataset: { locationCity: 'Москва' }, closest: () => row };
        return { row, host, label, fields, trigger };
    };
    const missing = makeRow('', 'Москва');
    const unchanged = makeRow('|Москва|city||||', 'Москва');
    const edited = makeRow('|Москва|city||||', 'Казань');
    const detached = makeRow('', 'Москва', '', '0');
    const rows = [missing, unchanged, edited, detached];
    controller.element = {
        closest: () => screen,
        querySelectorAll: selector => selector === '[data-trip-location-id]' ? rows.map(item => item.row) : rows.map(item => item.trigger),
        querySelector: () => null,
    };
    controller.initialLocationValue = {};
    controller.application = { getControllerForElementAndIdentifier: host => rows.find(item => item.host === host)?.fields };
    controller.refreshTrips = () => {};
    browserGlobals.CSS = { escape: value => value };
    browserGlobals.toast = '';
    const location = { id: 'point', city: 'Казань', title: 'Название', address: 'Новый адрес' };

    controller.locationSaved({ target: screen, detail: { location } });

    for (const item of [missing, unchanged]) {
        assert.equal(item.fields.applied, location);
        assert.equal(item.label.textContent, 'Новый адрес');
        assert.equal(item.trigger.dataset.locationCity, 'Казань');
    }
    for (const item of [edited, detached]) {
        assert.equal(item.fields.applied, undefined);
        assert.equal(item.label.textContent, 'Старый адрес');
        assert.equal(item.trigger.dataset.locationCity, 'Москва');
    }
    assert.match(browserGlobals.toast, /незавершённый ввод/);
});

test('карточка использует серверный адрес и не собирает его из полей', () => {
    const controller = new WaybillFormController();
    const location = { country: 'Россия', city: 'Омск', streetType: 'avenue', street: 'Мира', house: '1', address: 'Россия, г. Омск, просп. Мира, д. 1' };
    assert.equal(controller.locationText(location), location.address);
    assert.equal(controller.locationText({ ...location, address: '' }), 'Адрес введён вручную');
    assert.equal(controller.locationText({ cityType: 'city' }), '');
});

test('JS показывает элементы управления добавленными строками', () => {
    const controller = new WaybillFormController();
    const controls = [{ hidden: true }, { hidden: true }];
    controller.element = { querySelectorAll: () => controls };

    controller.showJsControls();

    assert.deepEqual(controls.map((control) => control.hidden), [false, false]);
});

test('смена отправления применяет выбранную точку к предыдущей строке и проверяет связь', () => {
    const controller = new WaybillFormController();
    const selected = [];
    const picker = { addCreated: (location) => selected.push(location), createUrlValue: '/quick' };
    const search = {};
    const fields = { querySelector: () => search };
    const first = { querySelector: () => fields };
    const second = {};
    let rows = [first, second];
    let requester;
    const modal = { openPicker: (value) => { requester = value; } };
    const modalElement = {};
    browserGlobals.document = { querySelector: () => modalElement, getElementById: () => null };
    controller.tripRows = () => rows;
    controller.application = { getControllerForElementAndIdentifier: (element, name) => name === 'typeahead' ? picker : modal };
    const button = { dataset: { locationSide: 'departure' }, closest: () => second };

    controller.chooseTripLocation({ currentTarget: button });
    assert.equal(requester.createUrlValue, '/quick');
    requester.addCreated({ id: 'one' });
    assert.deepEqual(selected, [{ id: 'one' }]);

    rows = [first, {}, second];
    requester.addCreated({ id: 'two' });
    assert.equal(selected.length, 1);
    assert.match(browserGlobals.toast, /Порядок поездок изменился/);
});

test('первое отправление нельзя сменить, а удалённую поездку нельзя изменить через открытый выбор', () => {
    const controller = new WaybillFormController();
    const selected = [];
    const search = {};
    const row = { querySelector: () => ({ querySelector: () => search }) };
    let rows = [row];
    let requester;
    browserGlobals.document = { querySelector: () => ({}), getElementById: () => null };
    controller.tripRows = () => rows;
    controller.application = { getControllerForElementAndIdentifier: (element, name) => name === 'typeahead'
        ? { createUrlValue: '/quick', addCreated: (location) => selected.push(location) }
        : { openPicker: (value) => { requester = value; } } };

    controller.chooseTripLocation({ currentTarget: { dataset: { locationSide: 'departure' }, closest: () => row } });
    assert.equal(requester, undefined);
    controller.chooseTripLocation({ currentTarget: { dataset: { locationSide: 'destination' }, closest: () => row } });
    rows = [];
    requester.addCreated({ id: 'one' });
    assert.equal(selected.length, 0);
    assert.match(browserGlobals.toast, /Порядок поездок изменился/);
});

function tripControl(value) {
    const classes = new Set();
    return {
        value,
        focused: false,
        attributes: {},
        classes,
        classList: { toggle(name, force) { if (force) classes.add(name); else classes.delete(name); }, contains: (name) => classes.has(name) },
        setAttribute(name, value) { this.attributes[name] = value; },
        removeAttribute(name) { delete this.attributes[name]; },
        focus() { this.focused = true; },
    };
}

function trip(fields) {
    const inputs = Object.fromEntries(Object.entries(fields).map(([key, value]) => [key, tripControl(value)]));
    const summary = Object.fromEntries(['trip-date', 'trip-distance', 'destination', 'trip-date-warning', 'trip-date-warning-text'].map((key) => [key, { textContent: '', hidden: key === 'trip-date-warning' }]));
    const dateError = { id: 'trip-date-error-0', hidden: true, textContent: '' };
    const summaryElement = {
        focused: false,
        focusOptions: null,
        scrollOptions: null,
        focus(options) { this.focused = true; this.focusOptions = options; },
        scrollIntoView(options) { this.scrollOptions = options; },
    };
    const details = { open: false, isConnected: true, querySelector(selector) { return selector === 'summary' ? summaryElement : null; } };
    const typeahead = { value: '', attributes: {}, setAttribute(name, value) { this.attributes[name] = value; } };
    const departures = [{ textContent: '' }, { textContent: '' }];
    const insertion = { hidden: false };
    const classes = new Set();
    const classList = { toggle(name, force) { if (force) classes.add(name); else classes.delete(name); }, contains(name) { return classes.has(name); } };
    return {
        inputs, summary, summaryElement, details, departures, insertion, classList, typeahead, dataset: {},
        querySelector(selector) {
            if (selector === 'summary') return summaryElement;
            if (selector === 'details') return this.details;
            if (selector === '[data-location-fields-target="searchInput"]') return typeahead;
            const field = selector.match(/^\[name\$="\[(.+)\]"\]$/)?.[1];
            if (field) return inputs[field];
            const role = selector.match(/^\[data-role="(.+)"\]$/)?.[1];
            if (role === 'trip-insertion') return insertion;
            if (role === 'trip-date-error') return dateError;
            return summary[role] ?? null;
        },
        querySelectorAll(selector) { return selector === '[data-role="departure"]' ? departures : []; },
    };
}

function routeTrip(distance, fields = {}) {
    return trip({ date: '2026-11-01', distance, locationId: '', country: 'Россия', cityType: 'city', city: '', street: '', house: '', enterprise: '', ...fields });
}

function dateBoundsController(rows, from = '2026-01-01', to = '2026-01-31', predecessor = '') {
    const period = { from: { value: from }, to: { value: to } };
    const controller = new WaybillFormController();
    controller.element = { querySelector(selector) {
        if (selector === '[name="from"]') return period.from;
        if (selector === '[name="to"]') return period.to;
        return null;
    } };
    controller.predecessorDateValue = predecessor;
    controller.tripRows = () => rows;
    return { controller, period };
}

function pickerInput(row) {
    const input = row.inputs.date;
    const picker = { attributes: {}, setAttribute(name, value) { this.attributes[name] = value; } };
    input.closest = (selector) => selector === '[data-controller~="date-picker"]' ? picker : null;
    return { input, picker };
}

function odometerPreview(rows, start = '100', end = '') {
    const controller = new WaybillFormController();
    controller.startValue = start;
    controller.endTarget = { value: end };
    controller.startOdometerTarget = { textContent: '' };
    controller.distanceTarget = { textContent: '' };
    controller.calculatedTarget = { textContent: '' };
    controller.differenceTarget = { textContent: '' };
    controller.hasDifferenceTarget = true;
    controller.hasDifferenceTextTarget = false;
    controller.tripRows = () => rows;
    return controller;
}

function fuelNormElement(value = '—') {
    const classes = new Set();
    return {
        value,
        textContent: '',
        attributes: {},
        classList: {
            add(...names) { names.forEach((name) => classes.add(name)); },
            remove(...names) { names.forEach((name) => classes.delete(name)); },
            contains: (name) => classes.has(name),
        },
        setAttribute(name, value) { this.attributes[name] = value; },
        getAttribute(name) { return this.attributes[name] ?? null; },
    };
}

function fuelNormRow(quantity) {
    const inputs = {
        date: { value: '2026-01-10T12:00' },
        fuelType: { value: 'АИ-95' },
        quantity: { value: quantity },
    };
    const summary = {
        'refueling-date': { textContent: '' },
        'refueling-fuel-type': { textContent: '' },
        'refueling-quantity': { textContent: '' },
    };
    return {
        inputs,
        summary,
        removed: false,
        remove() { this.removed = true; },
        querySelector(selector) {
            const field = selector.match(/^\[name\$="\[(.+)\]"\]$/)?.[1];
            if (field) return this.inputs[field] ?? null;
            const role = selector.match(/^\[data-role="(.+)"\]$/)?.[1];
            return summary[role] ?? null;
        },
        querySelectorAll() { return []; },
    };
}

function refuelingEvent(row) {
    return { currentTarget: { closest(selector) {
        assert.ok(selector.includes('refuelingRow'));
        return row;
    } } };
}

function fuelNormController(options = {}) {
    const controller = new WaybillFormController();
    controller.startValue = options.start ?? '208048';
    controller.consumptionRateValue = options.rate ?? '10';
    controller.initialFuelValue = options.initial ?? '30';
    controller.legacyRefuelingTotalValue = options.legacy ?? '';
    controller.initialLocationValue = {};
    controller.fuelNormValueTarget = fuelNormElement();
    controller.hasFuelNormValueTarget = true;
    controller.odometerNormValueTarget = fuelNormElement();
    controller.hasOdometerNormValueTarget = true;
    controller.odometerNormIndicatorTarget = fuelNormElement();
    controller.hasOdometerNormIndicatorTarget = true;
    controller.fuelRemainingTarget = { value: options.final ?? '20' };
    controller.hasFuelRemainingTarget = true;
    controller.endTarget = { value: options.end ?? '' };
    controller.hasEndTarget = true;
    controller.refuelingRows = () => options.rows ?? [];
    controller.startOdometerTarget = { textContent: '' };
    controller.distanceTarget = { textContent: '' };
    controller.calculatedTarget = { textContent: '' };
    controller.hasDifferenceTarget = false;
    controller.hasDifferenceTextTarget = false;
    controller.hasTargetRangeTarget = false;
    controller.tripRows = () => options.trips ?? [];

    return {
        controller,
        fuelValue: controller.fuelNormValueTarget,
        odometerValue: controller.odometerNormValueTarget,
        indicator: controller.odometerNormIndicatorTarget,
    };
}

function assertOdometerPreview(controller, start, distance, calculated, difference) {
    assert.equal(controller.startOdometerTarget.textContent, start);
    assert.equal(controller.distanceTarget.textContent, distance);
    assert.equal(controller.calculatedTarget.textContent, calculated);
    assert.equal(controller.differenceTarget.textContent, difference);
}

test('summary shows current date, distance and destination, including empty values', () => {
    const controller = new WaybillFormController();
    const row = trip({ date: '2026-11-03', distance: '18' });
    controller.updateTripSummary(row, { address: 'Россия, г. Мытищи, ул. Мира, д. 8' });
    assert.equal(row.summary['trip-date'].textContent, '03.11.2026');
    assert.equal(row.summary['trip-distance'].textContent, '18 км');
    assert.equal(row.summary.destination.textContent, 'Россия, г. Мытищи, ул. Мира, д. 8');

    row.inputs.date.value = '';
    row.inputs.distance.value = '';
    controller.updateTripSummary(row, {});
    assert.equal(row.summary['trip-date'].textContent, '');
    assert.equal(row.summary['trip-distance'].textContent, '');
    assert.equal(row.summary.destination.textContent, 'Новая поездка');
    assert.equal(row.classList.contains('wb-trip--has-content'), false);
    controller.updateTripSummary(row, { city: 'Мытищи' });
    assert.equal(row.summary.destination.textContent, 'Адрес введён вручную');
    assert.equal(row.classList.contains('wb-trip--has-content'), true);
});

test('insert opens the new trip and focuses its summary without focusing an input', async () => {
    const row = trip({ date: '2026-11-03', distance: '18', city: 'Исходная' });
    const inserted = trip({ date: '', distance: '', city: '' });
    row.after = (fragment) => {
        assert.deepEqual(fragment, { cloned: true });
        row.nextElementSibling = inserted;
    };
    const controller = new WaybillFormController();
    controller.tripDetails = () => [row.details, inserted.details];
    controller.template = (kind) => {
        assert.equal(kind, 'trip');
        return { content: { cloneNode(deep) { assert.equal(deep, true); return { cloned: true }; } } };
    };
    let renumbered = false;
    let refreshed = false;
    controller.renumber = (kind) => {
        assert.equal(kind, 'trip');
        renumbered = true;
    };
    controller.refreshTrips = () => { refreshed = true; };
    const event = { currentTarget: { closest(selector) {
        assert.equal(selector, '[data-waybill-form-target~="tripRow"]');
        return row;
    } } };

    await controller.insert(event);

    assert.equal(inserted.inputs.date.value, '2026-11-03');
    assert.equal(renumbered, true);
    assert.equal(refreshed, true);
    assert.equal(inserted.details.open, true);
    assert.equal(inserted.summaryElement.focused, true);
    assert.equal(inserted.summaryElement.focusOptions.preventScroll, true);
    assert.equal(inserted.summaryElement.scrollOptions.behavior, 'smooth');
    assert.equal(inserted.summaryElement.scrollOptions.block, 'nearest');
    assert.equal(inserted.inputs.city.focused, false);
});

test('new form without trips shows zero distance and leaves the target empty', () => {
    const controller = odometerPreview([], '42150');
    controller.initialLocationValue = {};

    controller.connect();

    assert.equal(controller.endTarget.value, '');
    assertOdometerPreview(controller, '42 150 км', '0 км', '42 150 км', 'Расхождение: —');
});

test('connect preserves the returned target and calculates from the returned trips', () => {
    const controller = odometerPreview([routeTrip('84')], '42150', '42234');
    controller.initialLocationValue = {};

    controller.connect();

    assert.equal(controller.endTarget.value, '42234');
    assertOdometerPreview(controller, '42 150 км', '84 км', '42 234 км', 'Расхождение: 0 км');

    controller.endTarget.value = '0';
    controller.recalculate();
    assert.equal(controller.endTarget.value, '0');
    assertOdometerPreview(controller, '42 150 км', '84 км', '0 км', 'Расхождение: -42 234 км');
});

test('changing and clearing the target updates the difference in both directions', () => {
    const controller = odometerPreview([routeTrip('84')], '100', '184');

    controller.recalculate();
    assertOdometerPreview(controller, '100 км', '84 км', '184 км', 'Расхождение: 0 км');

    controller.endTarget.value = '200';
    controller.recalculate();
    assert.equal(controller.endTarget.value, '200');
    assert.equal(controller.calculatedTarget.textContent, '200 км');
    assert.equal(controller.differenceTarget.textContent, 'Расхождение: +16 км');

    controller.endTarget.value = '170';
    controller.recalculate();
    assert.equal(controller.calculatedTarget.textContent, '170 км');
    assert.equal(controller.differenceTarget.textContent, 'Расхождение: -14 км');

    controller.endTarget.value = '';
    controller.recalculate();
    assert.equal(controller.endTarget.value, '');
    assert.equal(controller.calculatedTarget.textContent, '184 км');
    assert.equal(controller.differenceTarget.textContent, 'Расхождение: —');

    controller.endTarget.value = 'not-a-number';
    controller.recalculate();
    assert.equal(controller.calculatedTarget.textContent, '184 км');
    assert.equal(controller.differenceTarget.textContent, 'Расхождение: —');
});

test('adding, inserting, removing and editing trips preserve the target and refresh the preview', () => {
    const rows = [routeTrip('84', { city: 'Первая' })];
    const controller = odometerPreview(rows, '42150', '42234');
    controller.initialLocationValue = { country: 'Россия', city: 'База' };

    controller.refreshTrips();
    assertOdometerPreview(controller, '42 150 км', '84 км', '42 234 км', 'Расхождение: 0 км');

    rows.push(routeTrip('10', { city: 'Вторая' }));
    controller.refreshTrips();
    assert.equal(controller.endTarget.value, '42234');
    assertOdometerPreview(controller, '42 150 км', '94 км', '42 234 км', 'Расхождение: -10 км');

    rows.splice(1, 0, routeTrip('20', { city: 'Вставленная' }));
    controller.refreshTrips();
    assert.equal(controller.endTarget.value, '42234');
    assertOdometerPreview(controller, '42 150 км', '114 км', '42 234 км', 'Расхождение: -30 км');

    rows.splice(0, 1);
    controller.refreshTrips();
    assert.equal(controller.endTarget.value, '42234');
    assertOdometerPreview(controller, '42 150 км', '30 км', '42 234 км', 'Расхождение: +54 км');

    rows[0].inputs.distance.value = '25';
    controller.recalculate();
    assert.equal(controller.endTarget.value, '42234');
    assertOdometerPreview(controller, '42 150 км', '35 км', '42 234 км', 'Расхождение: +49 км');
});

test('an incomplete or invalid distance makes the whole preview neutral instead of showing a partial sum', () => {
    const rows = [routeTrip('20'), routeTrip('30')];
    const controller = odometerPreview(rows, '100', '150');
    controller.recalculate();
    assertOdometerPreview(controller, '100 км', '50 км', '150 км', 'Расхождение: 0 км');

    for (const value of ['', 'not-a-number', '0', '-1', '1.5']) {
        rows[1].inputs.distance.value = value;
        controller.recalculate();
        assert.equal(controller.endTarget.value, '150');
        assertOdometerPreview(controller, '100 км', '—', '150 км', 'Расхождение: —');
    }
});

test('an unfinished date or address does not prevent distance preview', () => {
    const row = routeTrip('84', { date: '', country: '', cityType: '', city: '', street: '', house: '', enterprise: '' });
    const controller = odometerPreview([row], '100', '184');

    controller.recalculate();

    assertOdometerPreview(controller, '100 км', '84 км', '184 км', 'Расхождение: 0 км');
});

test('large integers are calculated and formatted without Number rounding', () => {
    const rows = [routeTrip('9007199254740993'), routeTrip('7')];
    const controller = odometerPreview(rows, '100000000000000000000', '100009007199254741000');

    controller.recalculate();

    assert.equal(controller.endTarget.value, '100009007199254741000');
    assertOdometerPreview(controller, '100 000 000 000 000 000 000 км', '9 007 199 254 741 000 км', '100 009 007 199 254 741 000 км', 'Расхождение: 0 км');
});

test('refresh links departures, updates summaries and hides insertion after the last trip', () => {
    const controller = new WaybillFormController();
    const first = trip({ date: '2026-11-01', distance: '24', locationId: '', country: 'Россия', cityType: 'city', city: 'Химки', street: '', house: '', enterprise: '' });
    const second = trip({ date: '2026-11-02', distance: '24', locationId: '', country: 'Россия', cityType: 'city', city: 'Москва', street: '', house: '', enterprise: '' });
    controller.initialLocationValue = { id: 'base-id', country: 'Россия', city: 'База', address: 'Россия, База' };
    first.dataset.tripAddress = 'Россия, г. Химки';
    second.dataset.tripAddress = 'Россия, г. Москва';
    controller.tripRows = () => [first, second];
    controller.recalculate = () => {};
    controller.refreshTrips();

    assert.equal(first.departures[0].textContent, 'Россия, База');
    assert.equal(first.departures[1].textContent, 'Россия, База');
    assert.equal(second.departures[0].textContent, 'Россия, г. Химки');
    assert.equal(second.departures[1].textContent, 'Россия, г. Химки');
    assert.equal(first.summary.destination.textContent, 'Россия, г. Химки');
    assert.equal(second.summary.destination.textContent, 'Россия, г. Москва');
    assert.equal(first.insertion.hidden, false);
    assert.equal(second.insertion.hidden, true);
    controller.tripRows = () => [first];
    controller.refreshTrips();
    const added = trip({ locationId: '', linked: '', seenAddress: '', country: '', cityType: '', city: '', street: '', house: '', enterprise: '', date: '', distance: '' });
    controller.copyReturnTrip(first, added);
    assert.equal(added.inputs.locationId.value, 'base-id');
    assert.equal(added.dataset.tripAddress, 'Россия, База');
    assert.equal(added.inputs.linked.value, '1');
    assert.equal(added.inputs.seenAddress.value, 'Россия|База|||||');
    assert.equal(added.typeahead.value, 'Россия, База');
    assert.deepEqual(JSON.parse(added.typeahead.attributes['data-typeahead-existing-value']), { id: 'base-id', title: 'Россия, База' });
});

test('доступность смены отправления следует фактическому порядку строк', () => {
    const first = routeTrip('10', { city: 'Первая' });
    const second = routeTrip('20', { city: 'Вторая' });
    const buttons = new Map([[first, {}], [second, {}]]);
    for (const row of [first, second]) {
        const query = row.querySelector.bind(row);
        row.querySelector = (selector) => selector === '[data-location-card="departure"] [data-role="location-replace"]' ? buttons.get(row) : query(selector);
    }
    const rows = [first, second];
    const controller = new WaybillFormController();
    controller.initialLocationValue = { country: 'Россия', city: 'База', address: 'Россия, База' };
    controller.tripRows = () => rows;
    controller.recalculate = () => {};
    controller.refreshTrips();
    assert.equal(buttons.get(first).disabled, true);
    assert.equal(buttons.get(second).disabled, false);
    rows.shift();
    controller.refreshTrips();
    assert.equal(buttons.get(second).disabled, true);
    rows.unshift(first);
    controller.refreshTrips();
    assert.equal(buttons.get(second).disabled, false);
    assert.equal(second.inputs.distance.value, '20');
    assert.equal(second.inputs.date.value, '2026-11-01');
});

test('return trip copies manual departure address without catalog id', () => {
    const controller = new WaybillFormController();
    const first = trip({ date: '2026-11-01', distance: '24', locationId: '', country: 'Россия', cityType: 'city', city: 'Химки', street: '', house: '', enterprise: '' });
    controller.initialLocationValue = { country: 'Россия', city: 'База' };
    controller.tripRows = () => [first];
    controller.recalculate = () => {};
    controller.refreshTrips();
    const added = trip({ locationId: '', linked: '', seenAddress: 'stale', country: '', cityType: '', city: '', street: '', house: '', enterprise: '', date: '', distance: '' });

    controller.copyReturnTrip(first, added);

    assert.equal(added.inputs.locationId.value, '');
    assert.equal(added.inputs.seenAddress.value, '');
    assert.equal(added.typeahead.value, '');
    assert.equal(added.inputs.city.value, 'База');
    assert.equal(controller.locationText(controller.destination(added)), 'Адрес введён вручную');
    assert.equal(added.typeahead.attributes['data-typeahead-existing-value'], undefined);
});

test('обратная поездка сохраняет подпись выбранной точки', () => {
    const controller = new WaybillFormController();
    const first = routeTrip('10', { locationId: 'selected-id', locationProof: 'signed-point', linked: '1', city: 'Клиент' });
    const second = routeTrip('20', { city: 'Другая точка' });
    controller.initialLocationValue = { country: 'Россия', city: 'База' };
    controller.tripRows = () => [first, second];
    controller.recalculate = () => {};
    controller.refreshTrips();
    const added = trip({ locationId: '', locationProof: '', linked: '', seenAddress: '', country: '', cityType: '', city: '', street: '', house: '', enterprise: '', date: '', distance: '' });

    controller.copyReturnTrip(second, added);

    assert.equal(added.inputs.locationId.value, 'selected-id');
    assert.equal(added.inputs.locationProof.value, 'signed-point');
});

test('manual and catalog address changes preserve the entered odometer', () => {
    const row = routeTrip('15', { city: 'Первая' });
    const controller = odometerPreview([row], '100', '760');
    controller.initialLocationValue = { id: 'base-id', country: 'Россия', city: 'База' };
    controller.recalculate();

    row.inputs.city.value = 'Ручной адрес';
    controller.refreshTripLocations();
    assert.equal(controller.endTarget.value, '760');
    assert.equal(row.summary.destination.textContent, 'Адрес введён вручную');

    row.inputs.locationId.value = 'catalog-id';
    row.inputs.city.value = 'Справочный адрес';
    row.dataset.tripAddress = 'Россия, г. Справочный адрес';
    controller.refreshTripLocations();
    assert.equal(controller.endTarget.value, '760');
    assert.equal(row.summary.destination.textContent, 'Россия, г. Справочный адрес');

    controller.refreshTrips();
    assert.equal(controller.endTarget.value, '760');
    assertOdometerPreview(controller, '100 км', '15 км', '760 км', 'Расхождение: +645 км');
});

test('refueling empty state follows dynamic additions and removals', () => {
    const controller = new WaybillFormController();
    const empty = { hidden: false };
    const rows = {
        hasRows: false,
        appendChild() { this.hasRows = true; },
        querySelector(selector) {
            assert.equal(selector, '[data-waybill-form-target~="refuelingRow"]');
            return this.hasRows ? {} : null;
        },
        querySelectorAll(selector) {
            assert.equal(selector, '[data-waybill-form-target~="refuelingRow"]');
            return this.hasRows ? [{}] : [];
        },
    };
    const count = { textContent: '' };
    controller.element = { querySelector(selector) {
        if (selector === '[data-waybill-form-target="refuelingCount"]') return count;
        assert.equal(selector, '[data-waybill-form-target="refuelingEmpty"]');
        return empty;
    } };
    controller.rows = (kind) => {
        assert.equal(kind, 'refueling');
        return rows;
    };
    controller.template = () => ({ content: { cloneNode: () => ({}) } });
    controller.renumber = () => {};
    controller.refreshRefuelings = () => controller.refreshCollectionState('refueling');

    controller.refreshCollectionState('refueling');
    assert.equal(empty.hidden, false);
    assert.equal(count.textContent, '0');
    controller.add({ params: { kind: 'refueling' } });
    assert.equal(empty.hidden, true);
    assert.equal(count.textContent, '1');

    const row = { remove() { rows.hasRows = false; } };
    controller.remove({ params: { kind: 'refueling' }, currentTarget: { closest: () => row } });
    assert.equal(empty.hidden, false);
    assert.equal(count.textContent, '0');
});

test('decimal refueling total preserves fractional precision without binary rounding artifacts', () => {
    const controller = new WaybillFormController();

    assert.equal(controller.decimalTotal([]), '0');
    assert.equal(controller.decimalTotal(['0.1', '0.2']), '0,3');
    assert.equal(controller.decimalTotal(['1.20', '2.30']), '3,5');
    assert.equal(controller.decimalTotal(['1.005', '2.005', '0.00000000000000000001']), '3,01000000000000000001');
    assert.equal(controller.decimalTotal(['1', '-2']), null);
    assert.equal(controller.decimalTotal(['1', 'not-a-number']), null);
});

test('refueling summaries and total follow entered dates, fuel types and quantities', () => {
    const controller = new WaybillFormController();
    const first = trip({ date: '2026-11-03T09:14:00', fuelType: 'АИ-95', quantity: '0.1' });
    const second = trip({ date: '', fuelType: '', quantity: '0.2' });
    for (const row of [first, second]) {
        row.summary['refueling-date'] = { textContent: '' };
        row.summary['refueling-fuel-type'] = { textContent: '' };
        row.summary['refueling-quantity'] = { textContent: '' };
    }
    const total = { textContent: '' };
    controller.element = { querySelector: (selector) => selector === '[data-waybill-form-target="refueledTotal"]' ? total : null };
    controller.refuelingRows = () => [first, second];

    controller.updateRefuelingSummary(first);
    controller.updateRefuelingSummary(second);
    controller.refreshRefueledTotal();

    assert.equal(first.summary['refueling-date'].textContent, '03.11.2026');
    assert.equal(first.summary['refueling-fuel-type'].textContent, 'АИ-95');
    assert.equal(first.summary['refueling-quantity'].textContent, '0.1 л');
    assert.equal(second.summary['refueling-date'].textContent, 'Новая заправка');
    assert.equal(second.summary['refueling-fuel-type'].textContent, 'Вид топлива не выбран');
    assert.equal(total.textContent, '+0,3 л');
});

test('fuel norm odometer repeats the same approximate value in both places', () => {
    const { controller, fuelValue, odometerValue, indicator } = fuelNormController({
        start: '208048', initial: '30', final: '20', rate: '10', rows: [fuelNormRow('180')],
    });

    controller.refreshFuelNorm();

    assert.equal(fuelValue.textContent, '≈ 209 948 км');
    assert.equal(odometerValue.textContent, '≈ 209 948 км');
    assert.equal(indicator.textContent, '');
    assert.equal(fuelValue.classList.contains('wb-norm--ok'), false);
    assert.equal(indicator.classList.contains('wb-norm--ok'), false);
    assert.ok(fuelValue.getAttribute('aria-label').includes('Расчётный одометр по норме: ≈ 209 948 км'));
    assert.ok(indicator.getAttribute('aria-label').includes('По норме топлива: ≈ 209 948 км'));
    assert.ok(fuelValue.getAttribute('aria-label').includes('Расход 190 л: 30 + 180 − 20; норма 10 л/100 км'));
    assert.ok(fuelValue.getAttribute('aria-label').includes('Конечный одометр не задан'));
    assert.ok(fuelValue.getAttribute('title').includes('≈ 209 948 км'));
    assert.ok(indicator.getAttribute('title').includes('≈ 209 948 км'));
});

test('fuel norm odometer keeps fractional fuel and rate until rounding to the nearest kilometre', () => {
    let scenario = fuelNormController({ start: '1000', initial: '9.5', final: '0', rate: '7' });
    scenario.controller.refreshFuelNorm();
    assert.equal(scenario.odometerValue.textContent, '≈ 1 136 км');

    scenario = fuelNormController({ start: '1000', initial: '10', final: '0', rate: '3.5' });
    scenario.controller.refreshFuelNorm();
    assert.equal(scenario.odometerValue.textContent, '≈ 1 286 км');

    scenario = fuelNormController({ start: '1000', initial: '0.1', final: '0.2', rate: '0.3', rows: [fuelNormRow('0.2')] });
    scenario.controller.refreshFuelNorm();
    assert.equal(scenario.odometerValue.textContent, '≈ 1 033 км');
});

test('fuel norm odometer rounds half up and compares the same rounded value', () => {
    const { controller, odometerValue, indicator } = fuelNormController({
        start: '1000', initial: '1', final: '0', rate: '200',
    });

    controller.refreshFuelNorm();
    assert.equal(odometerValue.textContent, '≈ 1 001 км');

    controller.endTarget.value = '1001';
    controller.refreshFuelNorm();
    assert.equal(indicator.classList.contains('wb-norm--ok'), true);
    assert.equal(indicator.classList.contains('wb-norm--over'), false);
    assert.ok(indicator.getAttribute('aria-label').includes('совпадает с расчётным'));

    controller.endTarget.value = '1002';
    controller.refreshFuelNorm();
    assert.equal(indicator.classList.contains('wb-norm--over'), true);
    assert.ok(indicator.getAttribute('aria-label').includes('выше расчётного на 1 км'));
});

test('fuel norm target comparison highlights the readout and explains the state in text', () => {
    const { controller, fuelValue, odometerValue, indicator } = fuelNormController({
        start: '1000', initial: '10', final: '0', rate: '10', end: '1101',
    });

    controller.refreshFuelNorm();
    assert.equal(odometerValue.textContent, '≈ 1 100 км');
    assert.equal(indicator.classList.contains('wb-norm--over'), true);
    assert.ok(indicator.getAttribute('aria-label').includes('выше расчётного на 1 км'));
    assert.equal(fuelValue.classList.contains('wb-norm--over'), true);

    controller.endTarget.value = '1100';
    controller.refreshFuelNorm();
    assert.equal(indicator.classList.contains('wb-norm--ok'), true);
    assert.ok(indicator.getAttribute('aria-label').includes('совпадает с расчётным'));

    controller.endTarget.value = '1099';
    controller.refreshFuelNorm();
    assert.equal(indicator.classList.contains('wb-norm--ok'), true);
    assert.ok(indicator.getAttribute('aria-label').includes('ниже расчётного на 1 км'));

    controller.endTarget.value = '';
    controller.refreshFuelNorm();
    assert.equal(odometerValue.textContent, '≈ 1 100 км');
    assert.equal(indicator.classList.contains('wb-norm--ok'), false);
    assert.equal(indicator.classList.contains('wb-norm--over'), false);
    assert.ok(indicator.getAttribute('aria-label').includes('Конечный одометр не задан'));

    controller.endTarget.value = 'not-a-number';
    controller.refreshFuelNorm();
    assert.equal(indicator.classList.contains('wb-norm--ok'), false);
    assert.equal(indicator.classList.contains('wb-norm--over'), false);
    assert.ok(indicator.getAttribute('aria-label').includes('Конечный одометр указан некорректно'));
});

test('fuel norm odometer stays neutral for missing, zero, invalid and negative inputs', () => {
    const cases = [
        [{ rate: '' }, 'Не указана норма расхода автомобиля'],
        [{ rate: '0' }, 'должна быть положительной'],
        [{ rate: 'abc' }, 'Некорректная норма'],
        [{ rate: '1e1000' }, 'Некорректная норма'],
        [{ start: 'abc' }, 'Некорректный начальный одометр'],
        [{ initial: '' }, 'Укажите начальный остаток'],
        [{ initial: 'abc' }, 'Некорректный начальный остаток'],
        [{ final: '' }, 'Укажите конечный остаток'],
        [{ final: 'abc' }, 'Некорректный конечный остаток'],
        [{ rows: [fuelNormRow('abc')] }, 'Количество заправки должно быть положительным'],
        [{ rows: [fuelNormRow('0')] }, 'Количество заправки должно быть положительным'],
        [{ rows: [fuelNormRow('0.000')] }, 'Количество заправки должно быть положительным'],
        [{ rows: [fuelNormRow('')] }, 'Заполните количество'],
        [{ initial: '5', final: '10', rows: [] }, 'отрицательным'],
        [{ start: '9007199254740993', initial: '1', final: '0', rate: '1' }, 'допустимый диапазон'],
    ];

    for (const [options, reason] of cases) {
        const { controller, fuelValue, odometerValue, indicator } = fuelNormController(options);
        controller.refreshFuelNorm();
        const label = JSON.stringify(options);
        assert.equal(fuelValue.textContent, '—', label);
        assert.equal(odometerValue.textContent, '—', label);
        assert.equal(indicator.classList.contains('wb-norm--ok'), false, label);
        assert.equal(indicator.classList.contains('wb-norm--over'), false, label);
        assert.ok(indicator.getAttribute('aria-label').includes(reason), `${label}: ${indicator.getAttribute('aria-label')}`);
        assert.ok(fuelValue.getAttribute('aria-label').includes(reason), label);
    }
});

test('fuel norm handles scientific notation and leading fractional decimal values exactly', () => {
    let scenario = fuelNormController({ start: '1000', initial: '.5', final: '1e-1', rate: '1.0E-1', rows: [fuelNormRow('1e-1')] });
    scenario.controller.refreshFuelNorm();
    assert.equal(scenario.odometerValue.textContent, '≈ 1 500 км');

    scenario = fuelNormController({ start: '1000', initial: '0.00001', final: '0', rate: '1.0E-5' });
    scenario.controller.refreshFuelNorm();
    assert.equal(scenario.odometerValue.textContent, '≈ 1 100 км');
    assert.equal(scenario.controller.decimalTotal(['1e1', '.5']), '10,5');
});

test('fuel norm uses the trusted start independently of the submitted start', () => {
    const { controller, odometerValue } = fuelNormController({ start: '9999', initial: '30', final: '20', rate: '10' });
    controller.hasNormStartValue = true;
    controller.normStartValue = '1000';

    controller.refreshFuelNorm();

    assert.equal(odometerValue.textContent, '≈ 1 100 км');
    assert.equal(controller.startValue, '9999');
});

test('fuel norm odometer treats missing refuelings as zero and prefers operations over the historical total', () => {
    let scenario = fuelNormController({ start: '1000', initial: '30', final: '20', rate: '10', rows: [], legacy: '' });
    scenario.controller.refreshFuelNorm();
    assert.equal(scenario.odometerValue.textContent, '≈ 1 100 км');

    scenario = fuelNormController({ start: '1000', initial: '30', final: '20', rate: '10', rows: [], legacy: '180' });
    scenario.controller.refreshFuelNorm();
    assert.equal(scenario.odometerValue.textContent, '≈ 2 900 км');

    scenario = fuelNormController({ start: '1000', initial: '30', final: '20', rate: '10', legacy: '180', rows: [fuelNormRow('12')] });
    scenario.controller.refreshFuelNorm();
    assert.equal(scenario.odometerValue.textContent, '≈ 1 220 км');

    scenario = fuelNormController({ start: '1000', initial: '30', final: '30', rate: '10', rows: [], legacy: '' });
    scenario.controller.refreshFuelNorm();
    assert.equal(scenario.odometerValue.textContent, '≈ 1 000 км');

    scenario = fuelNormController({ start: '1000', initial: '30', final: '20', rate: '10', legacy: '180', rows: [fuelNormRow('')] });
    scenario.controller.refreshFuelNorm();
    assert.equal(scenario.odometerValue.textContent, '—');
    assert.ok(scenario.indicator.getAttribute('aria-label').includes('Заполните количество'));
});

test('adding, editing and removing a refueling row recalculates the fuel norm odometer', () => {
    const rows = [];
    const { controller, odometerValue } = fuelNormController({
        start: '1000', initial: '30', final: '20', rate: '10', legacy: '180', rows,
    });
    const empty = { hidden: false };
    const count = { textContent: '' };
    const total = { textContent: '' };
    const container = {
        appendChild() { rows.push(fuelNormRow('')); },
        querySelector() { return rows.length ? rows[0] : null; },
        querySelectorAll() { return rows; },
    };
    controller.element = {
        querySelector(selector) {
            if (selector === '[data-waybill-form-target="refuelingRows"]') return container;
            if (selector === '[data-waybill-form-target="refuelingEmpty"]') return empty;
            if (selector === '[data-waybill-form-target="refuelingCount"]') return count;
            if (selector === '[data-waybill-form-target="refueledTotal"]') return total;
            if (selector === 'template[data-waybill-form-target="refuelingTemplate"]') return { content: { cloneNode() { return {}; } } };
            return null;
        },
        querySelectorAll() { return []; },
    };

    controller.refreshFuelNorm();
    assert.equal(odometerValue.textContent, '≈ 2 900 км');

    controller.add({ params: { kind: 'refueling' } });
    assert.equal(odometerValue.textContent, '—');

    rows[0].inputs.quantity.value = '10';
    controller.refreshRefuelingSummary(refuelingEvent(rows[0]));
    assert.equal(odometerValue.textContent, '≈ 1 200 км');

    rows[0].inputs.quantity.value = '20';
    controller.refreshRefuelingSummary(refuelingEvent(rows[0]));
    assert.equal(odometerValue.textContent, '≈ 1 300 км');

    rows[0].remove = () => rows.splice(rows.indexOf(rows[0]), 1);
    controller.remove({ params: { kind: 'refueling' }, currentTarget: { closest: () => rows[0] } });
    assert.equal(odometerValue.textContent, '≈ 2 900 км');
});

test('fuel norm odometer recalculates before invalid trips return early and follows target changes', () => {
    const { controller, odometerValue, indicator } = fuelNormController({
        start: '1000', initial: '30', final: '20', rate: '10', trips: [routeTrip('not-a-number')],
    });

    controller.recalculate();
    assert.equal(odometerValue.textContent, '≈ 1 100 км');
    assert.equal(controller.distanceTarget.textContent, '—');
    assert.equal(indicator.classList.contains('wb-norm--ok'), false);

    controller.fuelRemainingTarget.value = '10';
    controller.endTarget.value = '1200';
    controller.recalculate();
    assert.equal(odometerValue.textContent, '≈ 1 200 км');
    assert.equal(indicator.classList.contains('wb-norm--ok'), true);
});

test('connect fills the fuel norm odometer from the initial readings', () => {
    const { controller, odometerValue } = fuelNormController({ start: '1000', initial: '30', final: '20', rate: '10' });

    controller.connect();

    assert.equal(odometerValue.textContent, '≈ 1 100 км');
});

test('fuel norm tooltips reuse the shared instance and update content through setContent', () => {
    const { controller, indicator } = fuelNormController({
        start: '208048', initial: '30', final: '20', rate: '10', rows: [fuelNormRow('180')],
    });
    const updates = [];
    const requested = [];
    const instance = { setContent(content) { updates.push(content); } };
    const previousWindow = browserGlobals.window;
    browserGlobals.window = {
        bootstrap: {
            Tooltip: {
                getInstance(element) {
                    requested.push(element);
                    return element === indicator ? instance : null;
                },
            },
        },
    };
    try {
        controller.refreshFuelNorm();
        assert.ok(requested.includes(indicator));
        assert.equal(updates.length, 1);
        assert.ok(updates[0]['.tooltip-inner'].includes('По норме топлива: ≈ 209 948 км'));
        assert.ok(indicator.getAttribute('aria-label').includes('По норме топлива: ≈ 209 948 км'));
        assert.ok(indicator.getAttribute('data-bs-title').includes('≈ 209 948 км'));

        controller.endTarget.value = '210000';
        controller.refreshFuelNorm();
        assert.equal(updates.length, 2);
        assert.ok(updates[1]['.tooltip-inner'].includes('выше расчётного на 52 км'));
        assert.ok(indicator.getAttribute('aria-label').includes('выше расчётного на 52 км'));
    } finally {
        browserGlobals.window = previousWindow;
    }
});

test('difference badge has ok, bad and neutral presentation', () => {
    const controller = odometerPreview([routeTrip('84')], '100', '184');
    const icon = { className: '' };
    const classes = new Set(['wb-diff--neutral']);
    controller.differenceTarget.classList = {
        remove: (...names) => names.forEach((name) => classes.delete(name)),
        add: (name) => classes.add(name),
    };
    controller.differenceTarget.querySelector = () => icon;
    controller.differenceTextTarget = { textContent: '' };
    controller.hasDifferenceTarget = true;
    controller.hasDifferenceTextTarget = true;

    controller.recalculate();
    assert.equal(controller.differenceTextTarget.textContent, 'Расхождение: 0 км');
    assert.equal(classes.has('wb-diff--ok'), true);
    assert.equal(icon.className, 'bi bi-check-circle-fill');

    controller.endTarget.value = '200';
    controller.recalculate();
    assert.equal(classes.has('wb-diff--bad'), true);
    assert.equal(icon.className, 'bi bi-exclamation-circle-fill');

    controller.endTarget.value = '';
    controller.recalculate();
    assert.equal(controller.differenceTextTarget.textContent, 'Расхождение: —');
    assert.equal(classes.has('wb-diff--neutral'), true);
    assert.equal(icon.className, 'bi bi-dash-circle');
});

test('recalculate does not touch missing difference targets (real markup has no difference badge)', () => {
    const controller = new WaybillFormController();
    controller.startValue = '100';
    controller.endTarget = { value: '184' };
    controller.startOdometerTarget = { textContent: '' };
    controller.distanceTarget = { textContent: '' };
    controller.calculatedTarget = { textContent: '' };
    // В актуальной разметке целей difference/differenceText нет: has…Target=false.
    controller.hasDifferenceTarget = false;
    controller.hasDifferenceTextTarget = false;
    controller.tripRows = () => [routeTrip('84')];

    assert.doesNotThrow(() => controller.recalculate());
    assert.equal(controller.distanceTarget.textContent, '84 км');
    assert.equal(controller.calculatedTarget.textContent, '184 км');
});

test('trip count follows the current rows and refreshes the empty state', () => {
    const controller = new WaybillFormController();
    const count = { textContent: '' };
    let refreshedKind = null;
    controller.element = { querySelector: (selector) => selector === '[data-waybill-form-target="tripCount"]' ? count : null };
    controller.tripRows = () => [{}, {}];
    controller.refreshCollectionState = (kind) => { refreshedKind = kind; };

    controller.refreshTripCollectionState();

    assert.equal(count.textContent, '2');
    assert.equal(refreshedKind, 'trip');
});

test('renumber updates date picker ids and ARIA references together with field names', () => {
    const controller = new WaybillFormController();
    const name = { name: 'trips[__i__][date]' };
    const attributes = (values) => ({
        id: values.id || null,
        htmlFor: values.for || '',
        values,
        getAttribute(key) { return this.values[key] || null; },
        setAttribute(key, value) { this.values[key] = value; if (key === 'for') this.htmlFor = value; },
    });
    const original = attributes({ id: 'trip-date-__i__' });
    const display = attributes({ id: 'trip-date-display-__i__', 'aria-controls': 'trip-date-calendar-__i__' });
    const label = attributes({ for: 'trip-date-__i__' });
    const title = { textContent: '' };
    const row = {
        dataset: { rowLabel: 'Поездка' },
        querySelectorAll(selector) {
            if (selector === '[name]') return [name];
            if (selector === '[data-typeahead-hidden-name-value]') return [];
            if (selector === '[id], [for], [aria-controls], [aria-labelledby], [aria-describedby]') return [original, display, label];
            return [];
        },
        querySelector: (selector) => selector === '[data-role="row-title"]' ? title : null,
    };
    controller.rows = () => ({ querySelectorAll: () => [row] });

    controller.renumber('trip');

    assert.equal(name.name, 'trips[0][date]');
    assert.equal(original.id, 'trip-date-0');
    assert.equal(display.id, 'trip-date-display-0');
    assert.equal(display.values['aria-controls'], 'trip-date-calendar-0');
    assert.equal(label.htmlFor, 'trip-date-0');
    assert.equal(title.textContent, 'Поездка 1');
});

test('trip date bounds include the predecessor, neighbours and equal boundary days', () => {
    const rows = [routeTrip('10', { date: '2026-01-10' }), routeTrip('10', { date: '2026-01-20' }), routeTrip('10', { date: '2026-01-20' }), routeTrip('10', { date: '' })];
    const pickers = rows.map(pickerInput);
    const { controller } = dateBoundsController(rows, '2026-01-01', '2026-01-31', '2026-01-05');

    controller.refreshTripDateBounds();

    assert.deepEqual([pickers[0].input.min, pickers[0].input.max], ['2026-01-05', '2026-01-20']);
    assert.deepEqual([pickers[1].input.min, pickers[1].input.max], ['2026-01-10', '2026-01-20']);
    assert.deepEqual([pickers[2].input.min, pickers[2].input.max], ['2026-01-20', '2026-01-31']);
    assert.deepEqual([pickers[3].input.min, pickers[3].input.max], ['2026-01-20', '2026-01-31']);
    assert.equal(pickers[1].picker.attributes['data-date-picker-min-date-value'], '2026-01-10');
    assert.equal(pickers[1].picker.attributes['data-date-picker-max-date-value'], '2026-01-20');
});

test('date bounds follow period and neighbour changes without clearing entered dates', () => {
    const rows = [routeTrip('10', { date: '2026-01-10' }), routeTrip('10', { date: '2026-01-20' }), routeTrip('10', { date: '' })];
    const { controller, period } = dateBoundsController(rows, '2026-01-01', '2026-01-31', '2026-01-05');
    controller.refreshTripDateBounds();
    period.from.value = '2026-01-15';
    period.to.value = '2026-01-25';
    controller.refreshDateBounds({ target: { name: 'from', matches: () => false } });
    controller.refreshDateBounds({ target: { name: 'to', matches: () => false } });

    assert.deepEqual([rows[0].inputs.date.min, rows[0].inputs.date.max], ['2026-01-15', '2026-01-20']);
    assert.deepEqual([rows[1].inputs.date.min, rows[1].inputs.date.max], ['2026-01-15', '2026-01-25']);
    assert.equal(rows[0].inputs.date.value, '2026-01-10');

    rows[2].inputs.date.value = '2026-01-18';
    controller.refreshDateBounds({ target: { name: 'trips[2][date]', matches: (selector) => selector === '[name$="[date]"]', closest: () => rows[2] } });
    assert.equal(rows[1].inputs.date.max, '2026-01-18');
    assert.equal(rows[2].inputs.date.min, '2026-01-20');

    rows[1].inputs.date.value = '';
    controller.refreshTripDateBounds();
    assert.equal(rows[2].inputs.date.min, '2026-01-15');
    assert.equal(rows[2].inputs.date.value, '2026-01-18');
});

test('contradictory date bounds and out-of-range values are preserved for server validation', () => {
    const rows = [routeTrip('10', { date: '2026-01-10' }), routeTrip('10', { date: '2026-01-20' })];
    const { controller } = dateBoundsController(rows, '2026-01-01', '2026-01-31', '2026-01-25');

    controller.refreshTripDateBounds();

    assert.deepEqual([rows[0].inputs.date.min, rows[0].inputs.date.max], ['2026-01-25', '2026-01-20']);
    assert.equal(rows[0].inputs.date.value, '2026-01-10');
    assert.equal(rows[1].inputs.date.value, '2026-01-20');

    assert.equal(rows[0].inputs.date.attributes['aria-invalid'], 'true');
    assert.equal(rows[0].inputs.date.attributes['aria-describedby'], 'trip-date-error-0');
    assert.equal(rows[0].inputs.date.classes.has('is-invalid'), true);
    assert.equal(rows[0].classList.contains('wb-trip--invalid'), true);
    assert.equal(rows[0].summary['trip-date-warning'].hidden, false);
    assert.equal(rows[0].summary['trip-date-warning-text'].textContent, 'Проверьте дату');
    assert.equal(rows[0].querySelector('[data-role="trip-date-error"]').textContent.includes('25.01.2026'), true);
    assert.equal(rows[1].summary['trip-date-warning'].hidden, true);
});

test('out-of-range trip date shows the available range and keeps the entered value', () => {
    const rows = [routeTrip('10', { date: '2026-01-10' }), routeTrip('10', { date: '2026-01-20' })];
    const { controller } = dateBoundsController(rows, '2026-01-01', '2026-01-31', '2026-01-05');

    rows[0].inputs.date.value = '2026-01-21';
    controller.refreshTripDateBounds();

    assert.equal(rows[0].inputs.date.value, '2026-01-21');
    assert.equal(rows[0].inputs.date.attributes['aria-invalid'], 'true');
    assert.equal(rows[0].summary['trip-date-warning'].hidden, false);
    assert.equal(rows[0].querySelector('[data-role="trip-date-error"]').textContent, 'Доступны даты с 05.01.2026 по 20.01.2026.');
});

function animatedTrip({ open = false, reducedMotion = false, waapi = true } = {}) {
    const row = routeTrip('10');
    const content = {
        style: {},
        inert: !open,
        scrollHeight: 240,
        currentHeight: open ? 240 : 0,
        animations: [],
        currentAnimation: null,
        contains: () => false,
        getBoundingClientRect() { return { height: this.currentHeight }; },
    };
    if (waapi) {
        content.animate = function (keyframes, options) {
            const animation = {
                keyframes,
                options,
                cancelled: false,
                cancel() {
                    this.cancelled = true;
                    this.oncancel?.();
                },
                finish: () => {
                    content.currentHeight = Number.parseFloat(keyframes.at(-1).height);
                    animation.onfinish?.();
                },
            };
            this.animations.push(animation);
            this.currentAnimation = animation;
            return animation;
        };
    }
    const details = {
        open,
        isConnected: true,
        ownerDocument: { activeElement: null, defaultView: { matchMedia: () => ({ matches: reducedMotion }) } },
        querySelector(selector) {
            if (selector === '.waybill-trip-content') return content;
            if (selector === 'summary') return row.summaryElement;
            return null;
        },
    };
    row.details = details;
    row.content = content;
    row.remove = () => { details.isConnected = false; };
    return row;
}

function accordion(rows) {
    const controller = new WaybillFormController();
    controller.tripStates = new WeakMap();
    controller.tripRows = () => rows;
    rows.forEach((row) => controller.prepareTrip(row.details));
    return controller;
}

function additionController(rows, added) {
    const controller = accordion(rows);
    const container = {
        get lastElementChild() { return rows.at(-1) || null; },
        appendChild(fragment) {
            assert.deepEqual(fragment, { cloned: true });
            rows.push(added);
        },
    };
    controller.rows = (kind) => {
        assert.equal(kind, 'trip');
        return container;
    };
    controller.template = () => ({ content: { cloneNode: () => ({ cloned: true }) } });
    controller.renumber = () => {};
    controller.refreshTrips = () => {};
    controller.copyReturnTrip = () => {};
    return controller;
}

function animationHeights(animation) {
    return Array.from(animation.keyframes, (frame) => frame.height);
}

test('adding the first trip opens it without animation or input focus under reduced motion', async () => {
    const rows = [];
    const added = animatedTrip({ reducedMotion: true });
    const controller = additionController(rows, added);

    await controller.add({ params: { kind: 'trip' } });

    assert.equal(added.details.open, true);
    assert.equal(added.content.animations.length, 0);
    assert.equal(added.summaryElement.focused, true);
    assert.equal(added.summaryElement.focusOptions.preventScroll, true);
    assert.equal(added.summaryElement.scrollOptions.behavior, 'auto');
    assert.equal(added.summaryElement.scrollOptions.block, 'nearest');
    assert.equal(added.inputs.city.focused, false);
});

test('adding to a long journal closes the open trip before revealing the new one', async () => {
    const first = animatedTrip({ open: true });
    const added = animatedTrip();
    const controller = additionController([first], added);

    const addition = controller.add({ params: { kind: 'trip' } });
    assert.equal(first.details.open, true);
    assert.equal(added.details.open, false);
    first.content.currentAnimation.finish();
    await Promise.resolve();
    await Promise.resolve();
    assert.equal(first.details.open, false);
    assert.equal(added.details.open, true);
    added.content.currentAnimation.finish();
    await addition;

    assert.equal(added.summaryElement.focused, true);
    assert.equal(added.summaryElement.focusOptions.preventScroll, true);
    assert.equal(added.summaryElement.scrollOptions.behavior, 'smooth');
    assert.equal(added.inputs.city.focused, false);
});

test('rapid reveal requests focus only the latest trip', async () => {
    const first = animatedTrip();
    const second = animatedTrip();
    const controller = accordion([first, second]);

    const firstReveal = controller.revealTrip(first);
    const secondReveal = controller.revealTrip(second);
    await Promise.resolve();
    await Promise.resolve();
    second.content.currentAnimation.finish();

    assert.equal(await firstReveal, false);
    assert.equal(await secondReveal, true);
    assert.equal(first.summaryElement.focused, false);
    assert.equal(second.summaryElement.focused, true);
});

test('removing a trip before its reveal finishes prevents focus and scrolling', async () => {
    const row = animatedTrip();
    const controller = accordion([row]);
    controller.renumber = () => {};
    controller.refreshTrips = () => {};

    const reveal = controller.revealTrip(row);
    controller.remove({ params: { kind: 'trip' }, currentTarget: { closest: () => row } });

    assert.equal(await reveal, false);
    assert.equal(row.summaryElement.focused, false);
    assert.equal(row.summaryElement.scrollOptions, null);
});

test('trip opening and closing animate through real intermediate content heights', async () => {
    const row = animatedTrip();
    const controller = accordion([row]);
    const opening = controller.requestTrip(row.details, true);

    assert.equal(row.details.open, true);
    assert.equal(row.content.inert, false);
    assert.deepEqual(animationHeights(row.content.currentAnimation), ['0px', '240px']);
    assert.equal(row.content.currentAnimation.options.duration, 200);
    row.content.currentHeight = 117;
    assert.equal(row.content.getBoundingClientRect().height, 117);
    row.content.currentAnimation.finish();
    await opening;
    assert.equal(row.details.open, true);
    assert.equal(row.content.style.height, '');
    assert.equal(row.content.style.overflow, '');

    const closing = controller.requestTrip(row.details, false);
    assert.equal(row.details.open, true);
    assert.equal(row.content.inert, true);
    assert.deepEqual(animationHeights(row.content.currentAnimation), ['240px', '0px']);
    row.content.currentHeight = 83;
    assert.equal(row.content.getBoundingClientRect().height, 83);
    row.content.currentAnimation.finish();
    await closing;
    assert.equal(row.details.open, false);
    assert.equal(row.content.inert, true);
    assert.equal(row.content.style.height, '');
});

test('switching trips closes the old card before the new one starts opening', async () => {
    const first = animatedTrip({ open: true });
    const second = animatedTrip();
    const controller = accordion([first, second]);
    const switching = controller.requestTrip(second.details, true);

    assert.equal(first.details.open, true);
    assert.equal(second.details.open, false);
    assert.deepEqual(animationHeights(first.content.currentAnimation), ['240px', '0px']);
    assert.equal(second.content.animations.length, 0);
    first.content.currentAnimation.finish();
    await Promise.resolve();
    await Promise.resolve();

    assert.equal(first.details.open, false);
    assert.equal(second.details.open, true);
    assert.deepEqual(animationHeights(second.content.currentAnimation), ['0px', '240px']);
    second.content.currentAnimation.finish();
    await switching;
    assert.equal(first.details.open, false);
    assert.equal(second.details.open, true);
    assert.equal(second.content.style.height, '');
});

test('rapid reversal cancels the previous animation and continues from its current height', async () => {
    const row = animatedTrip();
    const controller = accordion([row]);
    const opening = controller.requestTrip(row.details, true);
    row.content.currentHeight = 70;

    const closing = controller.requestTrip(row.details, false);
    assert.equal(row.content.animations[0].cancelled, true);
    assert.deepEqual(animationHeights(row.content.currentAnimation), ['70px', '0px']);
    row.content.currentHeight = 40;
    const reopening = controller.requestTrip(row.details, true);
    assert.equal(row.content.animations[1].cancelled, true);
    assert.deepEqual(animationHeights(row.content.currentAnimation), ['40px', '240px']);
    assert.equal(row.details.open, true);

    row.content.currentAnimation.finish();
    await Promise.all([opening, closing, reopening]);
    assert.equal(row.details.open, true);
    assert.equal(row.content.inert, false);
    assert.equal(row.content.style.height, '');
});

test('reduced motion and missing Web Animations API settle instantly', async () => {
    for (const row of [animatedTrip({ reducedMotion: true }), animatedTrip({ waapi: false })]) {
        const controller = accordion([row]);
        await controller.requestTrip(row.details, true);
        assert.equal(row.details.open, true);
        assert.equal(row.content.animations.length, 0);
        assert.equal(row.content.inert, false);
        await controller.requestTrip(row.details, false);
        assert.equal(row.details.open, false);
        assert.equal(row.content.inert, true);
        assert.equal(row.content.style.height, '');
    }
});

test('removing an animated trip and disconnecting leave no fixed height or stale opening request', async () => {
    const first = animatedTrip({ open: true });
    const second = animatedTrip();
    const rows = [first, second];
    const controller = accordion(rows);
    controller.renumber = () => {};
    controller.refreshTrips = () => {};
    const switching = controller.requestTrip(second.details, true);
    controller.remove({ params: { kind: 'trip' }, currentTarget: { closest: () => second } });
    first.content.currentAnimation?.finish();
    await switching;

    assert.equal(second.details.isConnected, false);
    assert.equal(second.details.open, false);
    assert.equal(second.content.style.height, '');
    assert.equal(first.details.open, false);

    const third = animatedTrip();
    rows.push(third);
    controller.prepareTrip(third.details);
    controller.requestTrip(third.details, true);
    third.content.currentHeight = 90;
    controller.disconnect();
    assert.equal(third.details.open, true);
    assert.equal(third.content.inert, false);
    assert.equal(third.content.style.height, '');
    assert.equal(third.content.style.overflow, '');
    assert.equal(third.content.currentAnimation.cancelled, true);
});


test('timeline uses inclusive calendar days without UTC-sensitive date substitution', () => {
    assert.equal(WaybillFormController.timelineFraction('2026-01-01', '2026-01-01', '2026-01-01'), 0);
    assert.equal(WaybillFormController.timelineFraction('2028-02-29', '2028-02-28', '2028-03-01'), 0.5);
    assert.equal(WaybillFormController.timelineFraction('2027-01-01', '2026-12-31', '2027-01-02'), 0.5);
    assert.equal(WaybillFormController.timelineFraction('2026-01-31', '2026-01-01', '2026-01-31'), 1);
    assert.equal(WaybillFormController.timelineFraction('2026-02-29', '2026-02-01', '2026-03-01'), null);
    assert.equal(WaybillFormController.timelineFraction('2026-02-30', '2026-02-01', '2026-03-01'), null);
    assert.equal(WaybillFormController.timelineFraction('2026-01-02', '2026-01-01', '2026-01-03'), 0.5);
    assert.equal(WaybillFormController.timelineFraction('2026-01-04', '2026-01-01', '2026-01-03'), null);
});

test('autopick progress reports exact kilometres, neutral states and overflow', () => {
    const controller = new WaybillFormController();
    const attributes = {};
    controller.autopickRemainingTarget = { textContent: '' };
    controller.hasAutopickRemainingTarget = true;
    controller.autopickStateTarget = { textContent: '' };
    controller.hasAutopickStateTarget = true;
    controller.autopickBarFillTarget = { style: {} };
    controller.hasAutopickBarFillTarget = true;
    controller.autopickBarTarget = { setAttribute(name, value) { attributes[name] = value; } };
    controller.hasAutopickBarTarget = true;

    controller.updateAutopick(40n, 100n);
    assert.equal(controller.autopickRemainingTarget.textContent, '60 км');
    assert.equal(controller.autopickStateTarget.textContent, 'Осталось распределить');
    assert.equal(controller.autopickBarFillTarget.style.width, '40%');
    assert.equal(attributes['aria-label'], 'Поездки: 40 км из 100 км. Осталось 60 км');

    controller.updateAutopick(120n, 100n);
    assert.equal(controller.autopickRemainingTarget.textContent, '+20 км');
    assert.equal(controller.autopickStateTarget.textContent, 'Превышение пробега');
    assert.equal(controller.autopickBarFillTarget.style.width, '100%');
    assert.equal(attributes['aria-label'], 'Поездки: 120 км из 100 км. Превышение 20 км');

    controller.updateAutopick(null, null);
    assert.equal(controller.autopickRemainingTarget.textContent, '—');
    assert.equal(controller.autopickStateTarget.textContent, 'Проверьте расстояния поездок');
    assert.equal(controller.autopickBarFillTarget.style.width, '0%');
    controller.updateAutopick(0n, null);
    assert.equal(controller.autopickStateTarget.textContent, 'Укажите конечную цель');
    controller.updateAutopick(0n, 0n);
    assert.equal(controller.autopickStateTarget.textContent, 'Проверьте диапазон пробега');

    controller.updateAutopick(9007199254740993n, 100000000000000000000n);
    assert.equal(controller.autopickRemainingTarget.textContent, '99 990 992 800 745 259 007 км');
});

test('journal day labels preserve invalid input instead of normalizing it to another day', () => {
    const controller = new WaybillFormController();

    assert.equal(controller.journalDayLabel('2028-02-29'), '29 февраля');
    assert.equal(controller.journalDayLabel('2026-02-30'), 'Некорректная дата: 2026-02-30');
    assert.equal(controller.journalDayLabel(''), 'Без даты');
});

function closeTo(actual, expected, message) {
    assert.ok(Math.abs(actual - expected) < 1e-9, `${message}: ${actual} != ${expected}`);
}

function absenceRow(from, to) {
    const inputs = { from: { value: from }, to: { value: to } };

    return { querySelector: (selector) => inputs[/^\[name\$="\[(.+)\]"\]$/.exec(selector)?.[1]] ?? null };
}

test('absence intervals cover whole days from midpoint to midpoint without a UTC shift', () => {
    const first = WaybillFormController.timelineSpan('2026-01-01', '2026-01-01', '2026-01-01', '2026-01-31');
    assert.equal(first.clippedStart, false);
    assert.equal(first.clippedEnd, false);
    closeTo(first.left, 0, 'first day left');
    closeTo(first.right, 1 / 60, 'first day right');

    const last = WaybillFormController.timelineSpan('2026-01-31', '2026-01-31', '2026-01-01', '2026-01-31');
    closeTo(last.left, 59 / 60, 'last day left');
    closeTo(last.right, 1, 'last day right');

    const middle = WaybillFormController.timelineSpan('2026-01-10', '2026-01-12', '2026-01-01', '2026-01-31');
    closeTo(middle.left, 0.3 - 1 / 60, 'middle left');
    closeTo(middle.right, 11 / 30 + 1 / 60, 'middle right');

    const year = WaybillFormController.timelineSpan('2025-12-31', '2026-01-01', '2025-12-30', '2026-01-02');
    closeTo(year.left, 1 / 6, 'year change left');
    closeTo(year.right, 5 / 6, 'year change right');

    const leap = WaybillFormController.timelineSpan('2028-02-29', '2028-02-29', '2028-02-28', '2028-03-01');
    closeTo(leap.left, 0.25, 'leap day left');
    closeTo(leap.right, 0.75, 'leap day right');

    const single = WaybillFormController.timelineSpan('2026-01-01', '2026-01-01', '2026-01-01', '2026-01-01');
    assert.deepEqual([single.left, single.right], [0, 1]);

    assert.equal(WaybillFormController.timelineSpan('2026-01-01', '2026-01-03', '2026-01-05', '2026-01-10'), null);
    assert.equal(WaybillFormController.timelineSpan('2026-02-30', '2026-03-01', '2026-02-01', '2026-03-01'), null);
    assert.equal(WaybillFormController.timelineSpan('2026-01-03', '2026-01-01', '2026-01-01', '2026-01-31'), null);
    assert.equal(WaybillFormController.timelineSpan('2026-01-01', '2026-01-01', '2026-01-31', '2026-01-01'), null);
});

test('absence intervals outside the sheet are clipped and marked with the visible bounds', () => {
    const clipped = WaybillFormController.timelineSpan('2026-01-01', '2026-01-07', '2026-01-05', '2026-01-10');

    assert.equal(clipped.clippedStart, true);
    assert.equal(clipped.clippedEnd, false);
    assert.deepEqual([clipped.first, clipped.last], ['2026-01-05', '2026-01-07']);
    closeTo(clipped.left, 0, 'clipped left');
    closeTo(clipped.right, 0.5, 'clipped right');

    const singleDaySheet = WaybillFormController.timelineSpan('2025-12-30', '2026-01-03', '2026-01-01', '2026-01-01');
    assert.equal(singleDaySheet.clippedStart, true);
    assert.equal(singleDaySheet.clippedEnd, true);
    assert.deepEqual([singleDaySheet.left, singleDaySheet.right], [0, 1]);

    assert.equal(WaybillFormController.timelineDays('2026-01-01', '2026-01-31'), 31);
    assert.equal(WaybillFormController.timelineDays('2028-02-28', '2028-03-01'), 3);
    assert.equal(WaybillFormController.timelineDays('2026-01-31', '2026-01-01'), 0);
});

test('exact calendar ranges are formatted for captions and screen readers', () => {
    assert.equal(WaybillFormController.formatCalendarRange('2026-01-10', '2026-01-12'), '10.01.2026–12.01.2026');
    assert.equal(WaybillFormController.formatCalendarRange('2026-01-10', '2026-01-10'), '10.01.2026');
    assert.equal(WaybillFormController.formatCalendarRange('', ''), '—');
});

test('absence state and caption keep visible periods, conflicts and unrepresented input', () => {
    const controller = new WaybillFormController();
    const days = new Map([
        ['2026-01-11', { fraction: 10 / 30, auto: 2, manual: 0 }],
        ['2026-01-20', { fraction: 19 / 30, auto: 0, manual: 1 }],
    ]);
    controller.absenceRows = () => [
        absenceRow('2026-01-10', '2026-01-12'),
        absenceRow('', '2026-01-12'),
        absenceRow('2026-01-12', '2026-01-10'),
        absenceRow('2025-12-01', '2025-12-05'),
    ];
    controller.hasTimelineAbsencesTarget = true;
    controller.timelineAbsencesTarget = { textContent: '' };

    const state = controller.timelineAbsenceState('2026-01-01', '2026-01-31', days);
    assert.equal(state.total, 4);
    assert.equal(state.invalid, 2);
    assert.equal(state.outside, 1);
    assert.equal(state.visible.length, 1);
    assert.equal(state.visible[0].conflictDays.join(','), '2026-01-11');

    const entry = state.visible[0];
    assert.equal(
        controller.timelineAbsenceLabel(entry),
        'Период без поездок: 10.01.2026–12.01.2026 · пересечение с поездкой: 11.01.2026',
    );

    controller.updateTimelineAbsences(state);
    assert.equal(
        controller.timelineAbsencesTarget.textContent,
        'Без поездок: 10.01.2026–12.01.2026 — пересечение с поездкой. Не показаны: 2 периода с неполными или обратными датами, 1 период вне границ листа.',
    );
});

test('clipped absence is described with the original and visible dates', () => {
    const controller = new WaybillFormController();
    const entry = { ...WaybillFormController.timelineSpan('2025-12-28', '2026-01-03', '2026-01-01', '2026-01-31'), conflictDays: [] };

    assert.equal(
        controller.timelineAbsenceLabel(entry),
        'Период без поездок: 28.12.2025–03.01.2026 · в границах листа: 01.01.2026–03.01.2026',
    );
});

test('an invalid sheet period reports that absence periods are not shown', () => {
    const controller = new WaybillFormController();
    controller.absenceRows = () => [absenceRow('2026-01-10', '2026-01-12')];
    controller.hasTimelineAbsencesTarget = true;
    controller.timelineAbsencesTarget = { textContent: '' };

    const state = controller.timelineAbsenceState('', '', new Map());
    assert.equal(state.period, false);
    assert.equal(state.visible.length, 0);
    controller.updateTimelineAbsences(state);

    assert.equal(controller.timelineAbsencesTarget.textContent, 'Периоды без поездок не показаны: проверьте период путевого листа.');
});

test('absence rows are read from the current form fields, including unsaved input', () => {
    const controller = new WaybillFormController();
    const rows = [absenceRow('2026-01-10', '2026-01-12')];
    controller.element = {
        querySelector: (selector) => selector === '[data-waybill-form-target="absenceRows"]' ? { querySelectorAll: () => rows } : null,
    };

    const read = controller.absenceRows();
    assert.equal(read.length, 1);
    assert.equal(read[0], rows[0]);
    assert.equal(controller.input(rows[0], 'from').value, '2026-01-10');
});

test('absence edits redraw the timeline without touching trip date bounds or form values', () => {
    const controller = new WaybillFormController();
    let bounds = 0;
    let groups = 0;
    let renders = 0;
    controller.refreshTripDateBounds = () => { bounds += 1; };
    controller.refreshTripDayGroups = () => { groups += 1; };
    controller.renderTimeline = () => { renders += 1; };

    controller.refreshDateBounds({ target: {
        name: 'absences[0][from]',
        matches: (selector) => selector === '[name$="[from]"], [name$="[to]"]',
        closest: () => ({}),
    } });
    assert.deepEqual([bounds, groups, renders], [0, 0, 1]);

    controller.refreshDateBounds({ target: { name: 'from', matches: () => false } });
    assert.deepEqual([bounds, groups, renders], [1, 0, 2]);

    controller.refreshDateBounds({ target: { name: 'number', matches: () => false } });
    assert.deepEqual([bounds, groups, renders], [1, 0, 2]);
});

test('adjacent and overlapping absence ranges share one visual band without changing the input dates', () => {
    const controller = new WaybillFormController();
    const days = new Map([['2026-01-10', { fraction: 0.3, auto: 1, manual: 0 }]]);
    controller.absenceRows = () => [
        absenceRow('2026-01-05', '2026-01-07'),
        absenceRow('2026-01-08', '2026-01-09'),
        absenceRow('2026-01-09', '2026-01-10'),
        absenceRow('2026-01-15', '2026-01-16'),
    ];
    controller.hasTimelineAbsencesTarget = true;
    controller.timelineAbsencesTarget = { textContent: '' };

    const state = controller.timelineAbsenceState('2026-01-01', '2026-01-31', days);
    assert.equal(state.visible.length, 4);
    const bands = controller.timelineAbsenceBands(state, days);

    assert.equal(bands.length, 2);
    assert.deepEqual([bands[0].first, bands[0].last], ['2026-01-05', '2026-01-10']);
    assert.equal(bands[0].members.length, 3);
    assert.deepEqual(bands[0].conflictDays.join(','), '2026-01-10');
    closeTo(bands[0].left, 4 / 30 - 1 / 60, 'merged left');
    closeTo(bands[0].right, 9 / 30 + 1 / 60, 'merged right');
    assert.deepEqual([bands[1].first, bands[1].last], ['2026-01-15', '2026-01-16']);
    assert.equal(
        controller.timelineAbsenceLabel(bands[0]),
        'Периоды без поездок: 05.01.2026–07.01.2026, 08.01.2026–09.01.2026, 09.01.2026–10.01.2026 · пересечение с поездкой: 10.01.2026',
    );

    controller.updateTimelineAbsences(state);
    assert.equal(
        controller.timelineAbsencesTarget.textContent,
        'Без поездок: 05.01.2026–07.01.2026, 08.01.2026–09.01.2026, 09.01.2026–10.01.2026 — пересечение с поездкой, 15.01.2026–16.01.2026.',
    );
});

test('a gap day between absence ranges keeps them apart on the scale', () => {
    const controller = new WaybillFormController();
    controller.absenceRows = () => [absenceRow('2026-01-05', '2026-01-06'), absenceRow('2026-01-08', '2026-01-09')];
    controller.hasTimelineAbsencesTarget = true;
    controller.timelineAbsencesTarget = { textContent: '' };

    const state = controller.timelineAbsenceState('2026-01-01', '2026-01-31', new Map());
    const bands = controller.timelineAbsenceBands(state, new Map());

    assert.equal(bands.length, 2);
    assert.equal(bands.map((band) => `${band.first}..${band.last}`).join('|'), '2026-01-05..2026-01-06|2026-01-08..2026-01-09');
    closeTo(bands[0].right, 5 / 30 + 1 / 60, 'first band right');
    closeTo(bands[1].left, 7 / 30 - 1 / 60, 'second band left');
    assert.ok(bands[1].left - bands[0].right > 0.01, 'свободный день остаётся видимым');
});

test('a very short absence band stays visible, inside the scale and centred on its day', () => {
    const controller = new WaybillFormController();
    controller.timelineTrackTarget = { getBoundingClientRect: () => ({ width: 300 }) };

    const narrow = controller.timelineBandGeometry({ left: 0.5, right: 0.50025 });
    closeTo(narrow.width, 1, 'minimum width in percents for a 300px track');
    closeTo(narrow.left, (50 + 50.025) / 2 - 0.5, 'kept centred on its day');
    assert.ok(narrow.left + narrow.width <= 100 + 1e-9);

    const start = controller.timelineBandGeometry({ left: 0, right: 0.00025 });
    assert.equal(start.left, 0);
    const end = controller.timelineBandGeometry({ left: 0.99975, right: 1 });
    assert.ok(end.left + end.width <= 100 + 1e-9);
    closeTo(end.left + end.width, 100, 'pinned to the right edge without overflow');

    const wide = controller.timelineBandGeometry({ left: 0.25, right: 0.75 });
    assert.deepEqual([wide.left, wide.width], [25, 50]);

    controller.timelineTrackTarget = { getBoundingClientRect: () => ({ width: 0 }) };
    const unmeasured = controller.timelineBandGeometry({ left: 0.25, right: 0.2501 });
    closeTo(unmeasured.left, 25, 'exact geometry while the track is not laid out');
});
