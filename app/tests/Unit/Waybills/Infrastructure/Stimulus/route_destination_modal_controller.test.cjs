const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const addressFields = require('./location_fields_fixture.cjs');

const source = fs.readFileSync(path.resolve(__dirname, '../../../../../assets/controllers/route_destination_modal_controller.js'), 'utf8')
    .replace("import { Controller } from '@hotwired/stimulus';", 'class Controller {}')
    .replace("import { conflictValues } from '../location_conflict.js';", fs.readFileSync(path.resolve(__dirname, '../../../../../assets/location_conflict.js'), 'utf8').replaceAll('export ', ''))
    .replace("import { withPending } from '../pending';", 'async function withPending(_element, action) { return action(); }')
    .replace(/import \{[^}]+\} from '\.\.\/location_address\.js';/, fs.readFileSync(path.resolve(__dirname, '../../../../../assets/location_address.js'), 'utf8').replaceAll('export ', ''))
    .replace("import { showToast } from '../flash_toast.js';", 'function showToast(message, type) { toasts.push({ message, type }); }')
    .replace("import { updateLocationRouteState } from '../location_card.js';", fs.readFileSync(path.resolve(__dirname, '../../../../../assets/location_card.js'), 'utf8').replaceAll('export function ', 'function '))
    .replace('export default class extends Controller', 'class RouteDestinationModalController extends Controller');

const shown = [];
const hidden = [];
const toasts = [];
const context = {
    Event,
    URLSearchParams,
    toasts,
    window: { bootstrap: { Modal: { getOrCreateInstance: (element) => ({ show: () => shown.push(element), hide: () => hidden.push(element) }) } } },
};
const RouteDestinationModalController = vm.runInNewContext(`${source}\nRouteDestinationModalController;`, context);

const fields = ['country', 'cityType', 'city', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude', 'distance', 'index'];

test('карточки базы и направления показывают тип улицы после обновления', () => {
    const controller = modal();
    const values = { country: 'Россия', city: 'Омск', streetType: 'avenue', street: 'Мира', house: '1', distance: '5' };
    const address = { textContent: '' };
    const title = { textContent: '' };
    const distance = { textContent: '' };
    const card = { dataset: {}, querySelector: (selector) => ({ '.address-card__title': title, '.address-card__address': address, '.wb-route-km': distance })[selector] };
    const row = { dataset: {}, hidden: false };
    controller.draftInput = (_, field) => ({ value: values[field] || '', name: 'destinations[0][distance]' });
    controller.hasBaseCardTarget = controller.hasBaseFieldsTarget = controller.hasDraftCardsTarget = true;
    controller.baseCardTarget = card;
    controller.baseFieldsTarget = row;
    controller.renderBaseCard();
    assert.equal(address.textContent, 'Россия, Омск, просп. Мира, 1');
    controller.draftFieldsTargets = [row];
    controller.draftCardTemplateTarget = { content: { firstElementChild: { cloneNode: () => card } } };
    controller.draftCardsTarget = { replaceChildren() {}, append() {} };
    controller.element = { querySelector: () => null };
    values.street = 'просп. Мира';
    controller.renderDraftCards();
    assert.equal(address.textContent, 'Россия, Омск, просп. Мира, 1');
    values.streetType = '';
    values.street = 'Мира';
    controller.renderDraftCards();
    assert.equal(address.textContent, 'Россия, Омск, Мира, 1');
});

test('сохранение общей точки обновляет ссылки профиля, не трогая расстояния и другой ввод', () => {
    const controller = modal();
    const applied = [];
    const base = { id: 'same', distance: '18' };
    const destination = { id: 'same', distance: '31' };
    const other = { id: 'other', distance: '50' };
    for (const row of [base, destination, other]) row.querySelector = () => row;
    controller.draftValue = true;
    controller.baseFieldsTarget = base;
    controller.draftFieldsTargets = [destination, other];
    controller.draftInput = (row, field) => ({ value: row[field] });
    controller.element = { querySelector: () => null };
    controller.application = { getControllerForElementAndIdentifier: row => ({ applyLocation: location => applied.push([row, location.id]) }) };
    controller.renderBaseCard = () => {};
    controller.renderDraftCards = () => {};
    controller.locationSaved({ detail: { location: { id: 'same' } } });
    assert.equal(applied.length, 2);
    assert.equal(base.distance, '18');
    assert.equal(destination.distance, '31');
    assert.equal(other.distance, '50');
});

test('кнопки правки базы и направлений учитывают серверные права, а не только ID', () => {
    const controller = modal();
    controller.element = { dataset: { locationPermissions: JSON.stringify({ allowed: true, denied: false }) }, querySelector: () => null };
    const point = { hidden: true };
    const card = { dataset: {}, querySelector: selector => selector.includes('point') ? point : { textContent: '' } };
    const row = { dataset: {} };
    let id = 'allowed';
    controller.draftInput = (_, field) => ({ value: field === 'id' ? id : '', name: 'destinations[0][distance]' });
    controller.hasBaseCardTarget = controller.hasBaseFieldsTarget = controller.hasDraftCardsTarget = true;
    controller.baseCardTarget = card;
    controller.baseFieldsTarget = row;
    controller.draftFieldsTargets = [row];
    controller.draftCardTemplateTarget = { content: { firstElementChild: { cloneNode: () => card } } };
    controller.draftCardsTarget = { replaceChildren() {}, append() {} };
    for (const [selected, hidden] of [['allowed', false], ['denied', true], ['unknown', true], ['', true]]) {
        id = selected;
        controller.renderBaseCard();
        assert.equal(point.hidden, hidden);
        controller.renderDraftCards();
        assert.equal(point.hidden, hidden);
    }
    controller.rememberProfilePermission({ id: 'unknown', canEdit: true });
    id = 'unknown';
    controller.renderDraftCards();
    assert.equal(point.hidden, false);
    controller.element.dataset.locationPermissions = '[]';
    controller.rememberProfilePermission({ id: 'new', canEdit: true });
    assert.equal(controller.canEditProfileLocation('new'), true);
});

test('профиль отделяет выбор и расстояние от адреса сохранённой точки и сохраняет ручной ввод новой', () => {
    const controller = modal();
    const search = { hidden: false }, hint = { hidden: false }, fields = { hidden: false }, coordinates = { hidden: false };
    const id = { value: 'existing' };
    const row = { dataset: { draftKey: '1' } };
    controller.element = { dataset: { locationPermissions: '{}' } };
    controller.draftValue = true;
    controller.modalTarget.querySelectorAll = selector => selector.startsWith('.row') ? [fields, coordinates] : [search, hint, fields, coordinates];
    controller.modalTarget.querySelector = selector => selector.startsWith('.row') ? fields : null;
    controller.modalTarget.contains = () => true;
    controller.draftFieldsTargets = [row];
    controller.baseFieldsTarget = row;
    controller.draftInput = (_, field) => field === 'id' ? id : { value: field === 'distance' ? '12' : 'Ввод' };
    const card = { dataset: { draftKey: '1' }, classList: { contains: () => false } };
    controller.editDraft({ target: { closest: () => null }, currentTarget: { closest: () => card } });
    assert.equal(fields.hidden, true);
    assert.equal(coordinates.hidden, true);
    assert.equal(search.hidden, false);
    assert.equal(controller.distanceTarget.value, '12');
    controller.editBase({ type: 'click' });
    assert.equal(fields.hidden, true);
    controller.profileSelection({ target: {}, detail: { id: 'chosen', canEdit: false } });
    assert.equal(fields.hidden, true);
    assert.equal(controller.canEditProfileLocation('chosen'), false);
    controller.profileSelection({ target: {}, detail: { source: 'dadata' } });
    assert.equal(fields.hidden, false);
    assert.equal(coordinates.hidden, false);
    id.value = '';
    controller.editDraft({ target: { closest: () => null }, currentTarget: { closest: () => card } });
    assert.equal(fields.hidden, false);
    assert.equal(controller.cityTarget.value, 'Ввод');
});

test('база редактируется в общей модалке без расстояния и сохраняется в черновик с подписью', async () => {
    const controller = modal();
    const values = Object.fromEntries(['country', 'cityType', 'city', 'street', 'house', 'enterprise', 'id', 'locationProof'].map((field) => [field, { value: '' }]));
    values.country.value = 'Россия';
    values.city.value = 'Старая база';
    values.id.value = 'old-id';
    values.locationProof.value = 'old-proof';
    controller.baseFieldsTarget = {};
    controller.draftInput = (row, field) => values[field];
    controller.distanceFieldTarget = { hidden: false };
    controller.hasDistanceFieldTarget = true;
    controller.locationProofTarget = { value: '' };
    controller.hasLocationProofTarget = true;
    const catalogId = { value: '' };
    controller.modalTarget.querySelector = () => catalogId;
    controller.draftValue = true;
    controller.renderBaseCard = () => {};
    controller.send = () => { throw new Error('база не должна сохраняться на сервер до отправки профиля'); };

    controller.editBase({ type: 'click' });
    assert.equal(controller.cityTarget.value, 'Старая база');
    assert.equal(catalogId.value, 'old-id');
    assert.equal(controller.locationProofTarget.value, 'old-proof');
    assert.equal(controller.distanceFieldTarget.hidden, true);
    assert.equal(controller.distanceTarget.required, false);

    catalogId.value = 'new-id';
    selectLocation(controller, { id: 'new-id', country: 'Россия', city: 'Новая база', approvalProof: 'new-proof' });
    await controller.submit({ preventDefault() {} });
    assert.equal(values.city.value, 'Новая база');
    assert.equal(values.id.value, 'new-id');
    assert.equal(values.locationProof.value, 'new-proof');
    assert.equal(hidden.at(-1), controller.modalTarget);

    controller.create();
    assert.equal(controller.distanceFieldTarget.hidden, false);
    assert.equal(controller.distanceTarget.required, true);
});

test('добавление направления в профиль сохраняет черновик без запроса', async () => {
    const controller = modal({ country: 'Россия', city: 'Курган', distance: '25' });
    const saved = {};
    controller.draftValue = true;
    controller.draftRow = {};
    controller.draftInput = (row, field) => saved[field] ??= { value: '' };
    controller.locationProofTarget = { value: 'signed-proof' };
    controller.modalTarget = { querySelector: () => ({ value: 'location-id' }) };
    controller.renderDraftCards = () => {};
    controller.send = () => { throw new Error('черновик не должен сохраняться в профиль'); };
    let prevented = false;
    await controller.submit({ preventDefault() { prevented = true; } });
    assert.equal(prevented, true);
    assert.equal(saved.city.value, 'Курган');
    assert.equal(saved.distance.value, '25');
    assert.equal(saved.id.value, 'location-id');
    assert.equal(saved.locationProof.value, 'signed-proof');
    assert.equal(hidden.at(-1), controller.modalTarget);
});

test('без Bootstrap добавление направления остаётся серверным', () => {
    const controller = new RouteDestinationModalController();
    controller.draftValue = false;
    let prevented = false;
    controller.openDraft({ preventDefault() { prevented = true; } });
    assert.equal(prevented, false);
});

test('направление в профиле удаляется только после подтверждения общей модалки', async () => {
    const controller = new RouteDestinationModalController();
    controller.draftValue = true;
    const listeners = {};
    const hint = { textContent: 'Действие необратимо.' };
    const deleteForm = { addEventListener(name, callback) { listeners.submit = callback; } };
    const deleteModal = { querySelector: () => hint, addEventListener(name, callback) { listeners.open = callback; } };
    controller.element = { querySelector: (selector) => selector.includes('form') ? deleteForm : deleteModal };
    controller.renderDraftCards = () => {};
    let removed = false;
    controller.draftFieldsTargets = [{ dataset: { draftKey: '2' }, remove() { removed = true; } }];
    controller.send = () => { throw new Error('черновик не должен удаляться на сервере'); };
    controller.connect();
    const card = { dataset: { draftKey: '2' } };
    const trigger = { dataset: {}, isConnected: true, closest: () => card, hasAttribute: (name) => name === 'data-draft-destination-delete' };
    listeners.open({ relatedTarget: trigger });
    assert.equal(removed, false);
    assert.match(hint.textContent, /сохранении профиля/);
    await controller.remove({ preventDefault() {} });
    assert.equal(removed, true);
    assert.equal(hidden.at(-1), deleteModal);
});

test('общая модалка подтверждает удаление поездки из формы, не вызывая удаление маршрута', async () => {
    const controller = new RouteDestinationModalController();
    const listeners = {};
    const hint = { textContent: 'Действие необратимо.' };
    const deleteForm = { addEventListener(name, callback) { listeners.submit = callback; } };
    const deleteModal = { querySelector: () => hint, addEventListener(name, callback) { listeners.open = callback; } };
    controller.element = { querySelector: (selector) => selector.includes('form') ? deleteForm : deleteModal };
    const form = {};
    const trigger = { dataset: {}, isConnected: true, hasAttribute: () => true, closest: () => form };
    let removed;
    controller.application = { getControllerForElementAndIdentifier: () => ({ remove: (event) => { removed = event; } }) };
    controller.send = () => { throw new Error('нельзя отправлять удаление маршрута'); };
    controller.connect();
    listeners.open({ relatedTarget: trigger });
    assert.match(hint.textContent, /сохранении черновика/);
    assert.equal(removed, undefined);
    let prevented = false;
    await controller.remove({ preventDefault() { prevented = true; }, currentTarget: deleteForm });
    assert.equal(prevented, true);
    assert.equal(removed.currentTarget, trigger);
    assert.equal(removed.params.kind, 'trip');
    assert.equal(hidden.at(-1), deleteModal);

    listeners.open({ relatedTarget: { dataset: { bsLocationId: 'location' }, hasAttribute: () => false } });
    assert.equal(hint.textContent, 'Действие необратимо.');
    assert.equal(controller.deleteTripTrigger, null);
    assert.equal(controller.deleteLocationId, 'location');
});

test('удалённая до подтверждения строка не меняет форму', async () => {
    const controller = new RouteDestinationModalController();
    controller.deleteTripTrigger = { isConnected: false };
    controller.deleteModal = {};
    controller.application = { getControllerForElementAndIdentifier: () => { throw new Error('строка уже удалена'); } };
    controller.send = () => { throw new Error('нельзя отправлять удаление маршрута'); };
    await controller.remove({ preventDefault() {} });
    assert.equal(controller.deleteTripTrigger, null);
});

function modal(values = {}) {
    shown.length = 0;
    const controller = new RouteDestinationModalController();
    controller.modalTarget = {};
    const shared = addressFields(controller);
    controller.addressFields = () => shared;
    shared.element = { closest: () => null };
    shared.locationIdTarget = { value: '', dispatchEvent() {} };
    shared.hasLocationIdTarget = true;
    Object.defineProperty(shared, 'locationProofTarget', { get: () => controller.locationProofTarget });
    Object.defineProperty(shared, 'hasLocationProofTarget', { get: () => !!controller.locationProofTarget });
    Object.defineProperty(shared, 'selectedIndicatorTarget', { get: () => controller.selectedTarget });
    shared.hasSelectedIndicatorTarget = true;
    controller.hasModalTarget = true;
    for (const field of fields) {
        controller[`${field}Target`] = { value: values[field] ?? '', dispatchEvent(event) { shared.refresh({ target: this }); } };
        controller[`has${field.charAt(0).toUpperCase() + field.slice(1)}Target`] = true;
    }
    controller.cityTypeTarget.dataset = { defaultCityType: 'city' };
    controller.titleTarget = { textContent: 'Новый адрес' };
    controller.hasTitleTarget = true;
    controller.submitTarget = { textContent: 'Добавить точку' };
    controller.hasSubmitTarget = true;
    controller.selectedTarget = { hidden: false };
    controller.hasSelectedTarget = true;

    return controller;
}

function selectLocation(controller, location) {
    controller.addressFields().locationIdTarget.value = location.id ?? '';
    controller.addressFields().select({ detail: location });
}

test('создание: поля сбрасываются, заголовок и кнопка — как у новой точки', () => {
    const controller = modal({ city: 'Курган', distance: '25', index: '3' });

    controller.create();

    assert.equal(controller.countryTarget.value, 'Россия');
    assert.equal(controller.cityTypeTarget.value, 'city');
    assert.equal(controller.cityTarget.value, '');
    assert.equal(controller.distanceTarget.value, '');
    assert.equal(controller.indexTarget.value, '');
    assert.equal(controller.titleTarget.textContent, 'Новый адрес');
    assert.equal(controller.submitTarget.textContent, 'Добавить точку');
    assert.equal(controller.selectedTarget.hidden, true);
    assert.deepEqual(shown, [controller.modalTarget]);
});

test('новый адрес проверяет координаты до сохранения и блокирует повторную отправку', async () => {
    const controller = modal();
    let finish;
    let checks = 0;
    let sends = 0;
    controller.modalTarget.querySelector = () => null;
    controller.addressFields().ensureCoordinates = () => { checks++; return new Promise(resolve => { finish = resolve; }); };
    controller.send = async () => { sends++; };
    const event = { preventDefault() {}, currentTarget: {} };
    const first = controller.submit(event);
    await controller.submit(event);
    let hidePrevented = false;
    controller.preventBusyHide({ target: controller.modalTarget, preventDefault() { hidePrevented = true; } });
    assert.equal(checks, 1);
    assert.equal(sends, 0);
    assert.equal(hidePrevented, true);
    finish(true);
    await first;
    assert.equal(sends, 1);
    assert.equal(controller.checkingCoordinates, false);
});

test('ошибка координат не отправляет адрес, а существующая точка сохраняет расстояние без поиска', async () => {
    const controller = modal();
    let id = '';
    let checks = 0;
    let sends = 0;
    controller.modalTarget.querySelector = (selector) => selector === 'input[name="id"]' ? { value: id } : null;
    controller.addressFields().ensureCoordinates = async () => { checks++; return false; };
    controller.send = async () => { sends++; };
    const event = { preventDefault() {}, currentTarget: {} };
    await controller.submit(event);
    assert.equal(checks, 1);
    assert.equal(sends, 0);
    assert.equal(controller.checkingCoordinates, false);
    id = 'existing';
    await controller.submit(event);
    assert.equal(checks, 1);
    assert.equal(sends, 1);
});

test('редактирование сохраняет отсутствие типа населённого пункта', () => {
    const controller = modal();
    controller.edit({ currentTarget: { dataset: { routeCity: 'Курган', routeCityType: '' } } });
    assert.equal(controller.cityTypeTarget.value, '');
});

test('редактирование: поля заполнены адресом, индекс и расстояние из плашки', () => {
    const controller = modal();

    controller.edit({ currentTarget: { dataset: {
        routeIndex: '2', routeCountry: 'Россия', routeCityType: 'city', routeCity: 'Курган',
        routeStreet: 'Пичугина', routeHouse: '6', routeEnterprise: 'Склад',
        routeLatitude: '55.44', routeLongitude: '65.34', routeDistance: '45',
    } } });

    assert.equal(controller.indexTarget.value, '2');
    assert.equal(controller.countryTarget.value, 'Россия');
    assert.equal(controller.cityTypeTarget.value, 'city');
    assert.equal(controller.cityTarget.value, 'Курган');
    assert.equal(controller.streetTarget.value, 'Пичугина');
    assert.equal(controller.houseTarget.value, '6');
    assert.equal(controller.enterpriseTarget.value, 'Склад');
    assert.equal(controller.latitudeTarget.value, '55.44');
    assert.equal(controller.longitudeTarget.value, '65.34');
    assert.equal(controller.distanceTarget.value, '45');
    assert.equal(controller.titleTarget.textContent, 'Редактирование точки');
    assert.equal(controller.submitTarget.textContent, 'Сохранить');
    assert.deepEqual(shown, [controller.modalTarget]);
});

test('выбор из справочника заполняет адрес и показывает пометку', () => {
    const controller = modal();

    selectLocation(controller, { id: 'catalog-id', country: 'Россия', cityType: 'city', city: 'Курган', street: 'Пичугина', house: '6', enterprise: 'Склад', latitude: 55.44, longitude: 65.34 });

    assert.equal(controller.cityTarget.value, 'Курган');
    assert.equal(controller.latitudeTarget.value, 55.44);
    assert.equal(controller.selectedTarget.hidden, false);
    assert.equal(controller.submitTarget.textContent, 'Добавить точку');
});

test('подсказка DaData сохраняет предприятие и не считается точкой справочника', () => {
    const controller = modal();
    controller.enterpriseTarget.value = 'Склад';
    controller.addressFields().locationIdTarget.value = 'old';
    selectLocation(controller, { source: 'dadata', country: 'Россия', city: 'Курган', cityType: '', streetType: 'street', street: 'Пичугина', house: '', latitude: 0, longitude: 0 });
    assert.equal(controller.addressFields().locationIdTarget.value, '');
    assert.equal(controller.enterpriseTarget.value, 'Склад');
    assert.equal(controller.cityTypeTarget.value, '');
    assert.equal(controller.latitudeTarget.value, 0);
    assert.equal(controller.longitudeTarget.value, 0);
    assert.equal(controller.selectedTarget.hidden, true);
});

test('общий адрес направления отвязывает точку при ручной правке и не меняет соседний адрес', () => {
    const controller = modal({ distance: '45' });
    const other = modal({ city: 'Казань', latitude: '55', longitude: '49' });
    controller.locationProofTarget = { value: '' };
    selectLocation(controller, { id: 'catalog', approvalProof: 'signed', city: 'Курган', streetType: 'street', street: 'Лесная', enterprise: 'Склад', latitude: '55', longitude: '65' });
    assert.equal(controller.addressFields().locationIdTarget.value, 'catalog');
    assert.equal(controller.locationProofTarget.value, 'signed');
    assert.equal(controller.selectedTarget.hidden, false);

    controller.streetTypeTarget.value = 'lane';
    controller.addressFields().refresh({ target: controller.streetTypeTarget });
    assert.equal(controller.addressFields().locationIdTarget.value, '');
    assert.equal(controller.locationProofTarget.value, '');
    assert.equal(controller.selectedTarget.hidden, true);
    assert.equal(controller.latitudeTarget.value, '');
    assert.equal(controller.longitudeTarget.value, '');
    assert.equal(controller.distanceTarget.value, '45');
    assert.equal(other.cityTarget.value, 'Казань');
    assert.equal(other.latitudeTarget.value, '55');
});

test('выбор неполной подсказки очищает привязку, сохраняет предприятие, расстояние и нулевые координаты', () => {
    const controller = modal({ distance: '45' });
    controller.locationProofTarget = { value: '' };
    selectLocation(controller, { id: 'catalog', approvalProof: 'signed', enterprise: 'Склад', city: 'Курган' });
    selectLocation(controller, { source: 'dadata', city: 'Москва', streetType: 'street', street: 'Лесная', house: '', latitude: 0, longitude: 0 });
    assert.equal(controller.addressFields().locationIdTarget.value, '');
    assert.equal(controller.locationProofTarget.value, '');
    assert.equal(controller.selectedTarget.hidden, true);
    assert.equal(controller.enterpriseTarget.value, 'Склад');
    assert.equal(controller.houseTarget.value, '');
    assert.equal(controller.latitudeTarget.value, 0);
    assert.equal(controller.longitudeTarget.value, 0);
    assert.equal(controller.distanceTarget.value, '45');
    controller.houseTarget.value = '2';
    controller.addressFields().refresh({ target: controller.houseTarget });
    assert.equal(controller.latitudeTarget.value, '');
    assert.equal(controller.longitudeTarget.value, '');
});

test('изменение предприятия отвязывает выбранную точку, но сохраняет координаты', () => {
    const controller = modal();
    controller.locationProofTarget = { value: '' };
    selectLocation(controller, { id: 'catalog', approvalProof: 'signed', city: 'Курган', enterprise: 'Склад', latitude: '55', longitude: '65' });
    controller.enterpriseTarget.value = 'Другой склад';
    controller.addressFields().refresh({ target: controller.enterpriseTarget });
    assert.equal(controller.addressFields().locationIdTarget.value, '');
    assert.equal(controller.locationProofTarget.value, '');
    assert.equal(controller.latitudeTarget.value, '55');
    assert.equal(controller.longitudeTarget.value, '65');
});

test('координаты сохраняются при переименовании и очищаются при изменении адреса', () => {
    context.FormData = class {
        constructor(form) { this.values = new Map(Object.entries(form)); }
        has(name) { return this.values.has(name); }
        set(name, value) { this.values.set(name, value); }
        get(name) { return this.values.get(name); }
        append() {}
        delete(name) { this.values.delete(name); }
    };
    const controller = modal();
    controller.appliedSelection = () => [];
    controller.edit({ currentTarget: { dataset: {
        routeCountry: 'Россия', routeCity: 'Курган', routeStreet: 'Пичугина',
        routeHouse: '6', routeEnterprise: 'Склад', routeLatitude: '55.44', routeLongitude: '65.34',
    } } });
    const form = { latitude: '55.44', longitude: '65.34' };

    controller.enterpriseTarget.value = 'Новое название';
    assert.equal(controller.formData(form).get('latitude'), '55.44');
    assert.equal(controller.formData(form).get('longitude'), '65.34');

    controller.streetTarget.value = 'Другая улица';
    controller.addressFields().refresh({ target: controller.streetTarget });
    assert.equal(controller.latitudeTarget.value, '');
    assert.equal(controller.longitudeTarget.value, '');
});

test('клик по строке не открывает редактирование из меню действий', () => {
    const controller = modal();

    controller.rowEdit({ target: { closest: (selector) => (selector === '.dropdown' ? {} : null) }, currentTarget: { dataset: {} } });

    assert.deepEqual(shown, []);
});

test('клик по самой строке открывает редактирование', () => {
    const controller = modal();
    let opened;
    controller.element = { dataset: { locationUpdateUrlTemplate: '/locations/00000000-0000-0000-0000-000000000000' } };
    controller.application = { getControllerForElementAndIdentifier: () => ({ openLocation: values => { opened = values; } }) };
    const row = { dataset: { routeId: 'point-id', routeProof: 'proof', routeCountry: 'Россия', routeCity: 'Курган', routeDistance: '15' } };
    row.closest = () => row;
    controller.rowEdit({ target: { closest: () => null }, currentTarget: row });

    assert.equal(opened.locationId, 'point-id');
    assert.equal(opened.locationCity, 'Курган');
    assert.equal(opened.locationProof, 'proof');
    assert.equal(opened.updateUrl, '/locations/point-id');
    assert.equal(opened.distance, undefined);
});

test('location-edit:saved обновляет карточки направления, сохраняя выбор и расстояние', () => {
    const controller = modal();
    const makeRow = (id) => {
        const title = { textContent: 'old' }, address = { textContent: 'old' };
        const button = { dataset: { routeId: id, routeDistance: '31' } };
        return { dataset: { routeId: id, routeDistance: '31' }, title, address, button,
            querySelectorAll: () => [button],
            querySelector: (selector) => selector === '.address-card__title' ? title : selector === '.address-card__address' ? address : null };
    };
    const row = makeRow('same'), other = makeRow('other');
    const box = { checked: true, setAttribute(name, value) { this[name] = value; } };
    const title = { textContent: 'old' }, description = { textContent: 'old' };
    const selection = { dataset: { destinationId: 'same' }, querySelector: (selector) => ({ strong: title, small: description, 'input[type="checkbox"]': box, '.wb-select-km': { textContent: '31 км' } })[selector] };
    controller.hasListTarget = true;
    controller.listTarget = { querySelectorAll: () => [row, other] };
    controller.element = { querySelector: () => ({ querySelectorAll: () => [selection] }) };
    controller.locationSaved({ detail: { location: { id: 'same', title: 'Омск', address: 'Россия, г. Омск, просп. Мира, д. 1', country: 'Россия', city: 'Омск', street: 'Мира', streetType: 'avenue', house: '1', latitude: 0, approvalProof: 'new-proof' } } });
    assert.equal(row.title.textContent, 'Омск');
    assert.equal(row.address.textContent, 'Россия, г. Омск, просп. Мира, д. 1');
    assert.equal(row.dataset.routeLatitude, 0);
    assert.equal(row.button.dataset.routeProof, 'new-proof');
    assert.equal(row.button.dataset.routeDistance, '31');
    assert.equal(other.title.textContent, 'old');
    assert.equal(box.checked, true);
    assert.equal(title.textContent, 'Омск');
});

test('редактор расстояния скрывает поля адреса, создание снова их показывает', () => {
    const controller = modal();
    const groups = [{ hidden: false }, { hidden: false }];
    controller.modalTarget.querySelectorAll = () => groups;
    controller.edit({ currentTarget: { dataset: { routeId: 'point-id', routeDistance: '15' } } });
    assert.ok(groups.every(group => group.hidden));
    assert.equal(controller.distanceTarget.value, '15');
    controller.create();
    assert.ok(groups.every(group => !group.hidden));
});

test('серверный фрагмент не заменяет применённый выбор ID', () => {
    const { controller, inputs, selectionList } = setupSend();
    controller.applyResult(result({ selectionMode: 'all', selectionJson: '[]' }));
    assert.equal(inputs['input[name="destinationSelectionMode"]'].value, 'include');
    assert.equal(inputs['input[name="destinationSelection"]'].value, '["id-1"]');
    assert.equal(selectionList.innerHTML, 'selection');
});

test('серверный список синхронизирует избранное и подпись обеих карточек без изменения ввода листа', () => {
    const { controller, inputs } = setupSend();
    function card(id) {
        const elements = { 'route-add': {}, 'route-remove': { dataset: {} } };
        return { dataset: { locationCardId: id }, elements, querySelector: (selector) => elements[selector.match(/"(.+)"/)?.[1]] };
    }
    const departure = card('base');
    const destination = card('new');
    const duplicate = card('new');
    controller.listTarget.querySelectorAll = (selector) => selector === '.wb-route-row' ? [{ dataset: { routeId: 'new' } }] : [];
    controller.element.querySelectorAll = () => [departure, destination, duplicate];
    controller.applyResult(result());
    assert.equal(controller.element.dataset.routeLocationIds, 'new');
    assert.equal(departure.elements['route-add'].hidden, false);
    assert.equal(destination.elements['route-remove'].hidden, false);
    assert.equal(duplicate.elements['route-remove'].hidden, false);
    assert.equal(inputs['input[name="odometer"]'].value, '12345');
});


test('неизвестный ответ сервера повторно читает список и не повторяет мутацию', async () => {
    const controller = modal();
    const fillButton = { disabled: false };
    controller.element = {
        dataset: { destinationsUrl: '/destinations' },
        querySelector: (selector) => selector.includes('fill_route') ? fillButton : null,
    };
    controller.formData = () => ({ set() {} });
    const applied = [];
    controller.applyResult = (payload) => applied.push(payload);
    controller.appliedSelection = () => [];
    const calls = [];
    context.fetch = async (url, options) => {
        calls.push({ url, options });
        if (1 === calls.length) return { ok: false, status: 500, json: async () => null };
        return { ok: true, status: 200, json: async () => wrapped(result({ selectedCount: 0, selectionJson: '[]' })) };
    };
    toasts.length = 0;

    await controller.send({ action: '/update' }, controller.modalTarget);

    assert.equal(calls.length, 2);
    assert.equal(calls[0].options.method, 'POST');
    assert.match(calls[1].url, /^\/destinations\?/);
    assert.equal(applied.length, 1);
    assert.equal(controller.busy, false);
    assert.equal(fillButton.disabled, false);
    assert.equal(toasts.length, 1);
});

function result(overrides = {}) {
    return { html: 'routes', selectionHtml: 'selection', signature: 'fresh', count: 2, selectedCount: 1, selectionMode: 'include', selectionJson: '["id-1"]', ...overrides };
}

function wrapped(data) { return { result: 'success', status: 200, data, message: null }; }

function setupSend() {
    const controller = modal({ city: 'Введённый город' });
    const inputs = {
        'input[name="destinationSnapshotSignature"]': { value: 'old' },
        'input[name="destinationSelectionMode"]': { value: 'include' },
        'input[name="destinationSelection"]': { value: '["id-1"]' },
        'input[name="odometer"]': { value: '12345' },
    };
    const form = { querySelector: (selector) => inputs[selector] ?? null };
    const selectionList = { innerHTML: 'old selection' };
    controller.listTarget = { innerHTML: 'old routes', closest: () => form, querySelectorAll: () => [{}, {}] };
    controller.hasListTarget = true;
    controller.countTarget = { textContent: '2' };
    controller.hasCountTarget = true;
    controller.element = {
        dataset: { destinationsUrl: '/destinations', destinationCurrentSignature: 'old' },
        querySelector: (selector) => selector === '[data-destination-selection-target="list"]' ? selectionList : null,
        dispatchEvent: () => {},
    };
    controller.formData = () => ({ set() {} });
    hidden.length = 0;
    toasts.length = 0;
    return { controller, inputs, selectionList };
}

test('unselected route search cannot submit the previous address and preserves distance and input', async () => {
    const { controller } = setupSend();
    const search = { id: 'route-search', value: 'Новый поиск' };
    const id = { name: 'id', value: '', dispatchEvent() {} };
    controller.locationProofTarget = { value: 'proof-A' };
    controller.hasLocationProofTarget = true;
    controller.distanceTarget.value = '25';
    controller.modalTarget.querySelector = () => search;
    controller.modalTarget.contains = () => true;
    let manual = false;
    let focused = false;
    controller.cityTarget.focus = () => { focused = true; };
    controller.application = { getControllerForElementAndIdentifier: () => ({ ensureSelection: () => manual, acceptManualInput: () => { manual = true; } }) };
    const shared = controller.addressFields();
    shared.locationIdTarget = id;
    shared.searchInputTarget = search;
    shared.hasSearchInputTarget = true;
    shared.application = controller.application;
    shared.refresh({ target: id });
    let sent = false;
    context.fetch = async () => { sent = true; };
    await controller.send({ action: '/update' }, controller.modalTarget);
    assert.equal(sent, false);
    assert.equal(controller.locationProofTarget.value, '');
    assert.equal(controller.cityTarget.value, 'Введённый город');
    assert.equal(search.value, 'Новый поиск');
    assert.equal(controller.distanceTarget.value, '25');
    controller.createFromSearch({ target: search });
    assert.equal(focused, true);
    assert.equal(shown.length, 0);
    assert.equal(controller.distanceTarget.value, '25');
    assert.equal(search.value, 'Новый поиск');
    shared.refresh({ target: controller.cityTarget });
    assert.equal(manual, true);
});

for (const outcome of ['success', 'error', 'network']) {
    test(`route modal keeps controls locked during POST and restores them after ${outcome}`, async () => {
        const { controller } = setupSend();
        const enabled = { disabled: false };
        const initiallyDisabled = { disabled: true };
        controller.modalTarget.querySelectorAll = () => [enabled, initiallyDisabled];
        let finish;
        context.fetch = () => new Promise((resolve, reject) => { finish = outcome === 'network' ? () => reject(new Error('offline')) : () => resolve(outcome === 'success'
            ? { ok: true, status: 200, json: async () => wrapped(result()) }
            : { ok: false, status: 422, json: async () => ({ result: 'error', message: 'Ошибка' }) }); });
        controller.recover = async () => {};
        const request = controller.send({ action: '/update' }, controller.modalTarget);
        assert.equal(enabled.disabled, true);
        assert.equal(initiallyDisabled.disabled, true);
        let prevented = false;
        controller.preventBusyHide({ target: controller.modalTarget, preventDefault() { prevented = true; } });
        assert.equal(prevented, true);
        finish();
        await request;
        assert.equal(enabled.disabled, false);
        assert.equal(initiallyDisabled.disabled, true);
        assert.equal(controller.busy, false);
        assert.equal(hidden.length, outcome === 'success' ? 1 : 0);
    });
}

test('обновление списка уведомляет компонент выбора для пересчёта счётчика', () => {
    const { controller } = setupSend();
    const events = [];
    controller.element.dispatchEvent = (event) => events.push(event.type);
    controller.applyResult(result());
    assert.deepEqual(events, ['waybill:destinations-updated']);
});

for (const operation of ['create', 'update', 'delete']) {
    test(`${operation}: реальная JSON-обёртка обновляет только блок направлений`, async () => {
        const { controller, inputs, selectionList } = setupSend();
        context.fetch = async () => ({ ok: true, status: 200, json: async () => wrapped(result()) });
        await controller.send({ action: `/${operation}` }, controller.modalTarget);
        assert.equal(controller.listTarget.innerHTML, 'routes');
        assert.equal(selectionList.innerHTML, 'selection');
        assert.equal(inputs['input[name="destinationSelection"]'].value, '["id-1"]');
        assert.equal(inputs['input[name="odometer"]'].value, '12345');
        assert.equal(hidden.length, 1);
    });
}

test('ошибка конфликта показывает сообщение и оставляет редактор и ввод', async () => {
    const { controller, inputs } = setupSend();
    let calls = 0;
    context.fetch = async () => { calls++; return { ok: false, status: 422, json: async () => ({ result: 'error', status: 422, data: null, message: 'Снимок устарел' }) }; };
    await controller.send({ action: '/update' }, controller.modalTarget);
    assert.equal(calls, 1);
    assert.equal(toasts[0].message, 'Снимок устарел');
    assert.equal(controller.cityTarget.value, 'Введённый город');
    assert.equal(inputs['input[name="odometer"]'].value, '12345');
    assert.equal(controller.listTarget.innerHTML, 'old routes');
    assert.equal(hidden.length, 0);
});

for (const failure of ['network', 'invalid', '5xx']) {
    test(`${failure}: восстановление делает только GET с исходным выбором ID`, async () => {
        const { controller, inputs, selectionList } = setupSend();
        const calls = [];
        context.fetch = async (url, options) => {
            calls.push({ url, options });
            if (calls.length === 1) {
                if (failure === 'network') throw new Error('offline');
                if (failure === '5xx') return { ok: false, status: 500, json: async () => null };
                return { ok: true, status: 200, json: async () => wrapped(result({ html: null })) };
            }
            return { ok: true, status: 200, json: async () => wrapped(result({ selectionHtml: 'updated' })) };
        };
        await controller.send({ action: '/update' }, controller.modalTarget);
        assert.equal(calls.length, 2);
        assert.equal(calls[0].options.method, 'POST');
        assert.match(calls[1].url, /selectionMode=include/);
        assert.doesNotMatch(calls[1].url, /snapshotSignature/);
        assert.equal(selectionList.innerHTML, 'updated');
        assert.equal(inputs['input[name="destinationSelection"]'].value, '["id-1"]');
        assert.equal(inputs['input[name="odometer"]'].value, '12345');
        assert.equal(hidden.length, 0);
    });
}

test('повреждённый GET не меняет список и выбор', async () => {
    const { controller, inputs } = setupSend();
    context.fetch = async () => ({ ok: true, status: 200, json: async () => wrapped(result({ html: null })) });
    assert.equal(await controller.refreshRoutes(), false);
    assert.equal(controller.listTarget.innerHTML, 'old routes');
    assert.equal(inputs['input[name="destinationSelection"]'].value, '["id-1"]');
});

test('POST передаёт ID и режим без подписи маршрута', () => {
    context.FormData = class {
        constructor() { this.values = new Map([['snapshotSignature', 'old']]); }
        set(name, value) { this.values.set(name, value); }
        delete(name) { this.values.delete(name); }
        get(name) { return this.values.get(name); }
        has(name) { return this.values.has(name); }
    };
    const { controller } = setupSend();
    delete controller.formData;
    const data = controller.formData({});
    assert.equal(data.has('snapshotSignature'), false);
    assert.equal(data.get('selectionMode'), 'include');
    assert.equal(data.get('selectionJson'), '["id-1"]');
});

test('редактирование и удаление отправляют идентичность исходной точки', async () => {
    const { controller } = setupSend();
    controller.originalLocationId = 'original';
    controller.deleteLocationId = 'deleted';
    const bodies = [];
    controller.formData = () => { const body = new Map(); bodies.push(body); return body; };
    context.fetch = async () => ({ ok: true, status: 200, json: async () => wrapped(result()) });
    await controller.send({ action: '/update' }, controller.modalTarget);
    await controller.send({ action: '/delete' }, { id: 'deleteModal' });
    assert.equal(bodies[0].get('originalLocationId'), 'original');
    assert.equal(bodies[1].get('locationId'), 'deleted');
    assert.equal(bodies[0].has('snapshotSignature'), false);
    assert.equal(bodies[1].has('snapshotSignature'), false);
});

test('обновление маршрутов не перезаписывает выбор, изменённый во время запроса', async () => {
    const { controller, inputs } = setupSend();
    let finish;
    context.fetch = () => new Promise((resolve) => { finish = resolve; });
    const request = controller.refreshRoutes();
    inputs['input[name="destinationSelection"]'].value = '["id-0"]';
    finish({ ok: true, status: 200, json: async () => wrapped(result({ signature: 'old' })) });
    assert.equal(await request, false);
    assert.equal(inputs['input[name="destinationSelection"]'].value, '["id-0"]');
    assert.equal(controller.listTarget.innerHTML, 'old routes');
});

test('редактирование и выбор из справочника передают подписанный снимок точки', () => {
    const controller = modal();
    controller.locationProofTarget = { value: 'stale' };
    controller.hasLocationProofTarget = true;

    controller.create();
    assert.equal(controller.locationProofTarget.value, '');

    controller.edit({ currentTarget: { dataset: {
        routeIndex: '0', routeCountry: 'Россия', routeCity: 'Курган', routeProof: 'row-proof',
    } } });
    assert.equal(controller.locationProofTarget.value, 'row-proof');

    selectLocation(controller, { id: 'catalog-id', country: 'Россия', city: 'Курган', approvalProof: 'catalog-proof' });
    assert.equal(controller.locationProofTarget.value, 'catalog-proof');

    controller.addLocation({ currentTarget: { dataset: {
        routeId: 'location-id', routeCountry: 'Россия', routeCity: 'Курган', routeProof: 'card-proof',
    } } });
    assert.equal(controller.locationProofTarget.value, 'card-proof');
});

test('пробел на строке направления активирует редактирование и не прокручивает страницу', () => {
    const controller = modal();
    let opened = false;
    controller.editLocation = () => { opened = true; };
    const event = {
        type: 'keydown', key: ' ', prevented: false,
        preventDefault() { this.prevented = true; },
        target: { closest: () => null },
        currentTarget: { dataset: { routeIndex: '0', routeCountry: 'Россия', routeCity: 'Курган' } },
    };

    controller.rowEdit(event);

    assert.equal(event.prevented, true);
    assert.equal(opened, true);
});

test('ответ маршрута не вызывает несуществующий locationEdit.apply', async () => {
    const { controller } = setupSend();
    controller.application = { getControllerForElementAndIdentifier: () => ({ apply() { throw new Error('чужая карточка'); } }) };
    context.fetch = async () => ({ ok: true, status: 200, json: async () => wrapped(result({ location: { id: 'location-id' } })) });
    await controller.send({ action: '/update' }, controller.modalTarget);
    assert.equal(hidden.length, 1);
});

test('ответ на изменение направления не затирает выбор, изменённый во время запроса', async () => {
    const { controller, inputs } = setupSend();
    let finish;
    context.fetch = () => new Promise((resolve) => { finish = resolve; });
    const pending = controller.send({ action: '/update' }, controller.modalTarget);
    inputs['input[name="destinationSelection"]'].value = '["id-0"]';
    finish({
        ok: true,
        status: 200,
        json: async () => wrapped(result({ selectionMode: 'include', selectionJson: '["id-1"]' })),
    });
    toasts.length = 0;

    await pending;

    assert.equal(inputs['input[name="destinationSelection"]'].value, '["id-0"]');
    assert.equal(inputs['input[name="destinationSnapshotSignature"]'].value, 'old');
    assert.equal(inputs['input[name="destinationSelectionMode"]'].value, 'include');
    assert.equal(controller.listTarget.innerHTML, 'routes');
    assert.match(toasts[0].message, /выберите направления заново/);
});

test('неоднозначное обновление открытого выбора не подтверждает новые индексы', async () => {
    const { controller, inputs, selectionList } = setupSend();
    const replacements = [];
    controller.application = {
        getControllerForElementAndIdentifier: (_element, identifier) => identifier === 'destination-selection'
            ? { replaceList(html, sameSnapshot) { replacements.push({ html, sameSnapshot }); return false; } }
            : null,
    };
    context.fetch = async () => ({ ok: true, status: 200, json: async () => wrapped(result()) });

    await controller.send({ action: '/update' }, controller.modalTarget);

    assert.deepEqual(replacements, [{ html: 'selection', sameSnapshot: false }]);
    assert.equal(selectionList.innerHTML, 'old selection');
    assert.equal(inputs['input[name="destinationSnapshotSignature"]'].value, 'old');
    assert.equal(inputs['input[name="destinationSelection"]'].value, '["id-1"]');
    assert.match(toasts[0].message, /выберите направления заново/);
});

test('восстановление после сетевой ошибки передаёт открытый выбор компоненту модалки', async () => {
    const { controller, inputs, selectionList } = setupSend();
    const replacements = [];
    controller.application = {
        getControllerForElementAndIdentifier: (_element, identifier) => identifier === 'destination-selection'
            ? { replaceList(html, sameSnapshot) { replacements.push({ html, sameSnapshot }); return false; } }
            : null,
    };
    let count = 0;
    context.fetch = async () => {
        count++;
        if (count === 1) throw new Error('offline');
        return { ok: true, status: 200, json: async () => wrapped(result({ selectedCount: 0, selectionJson: '[]', selectionHtml: 'fresh list' })) };
    };

    await controller.send({ action: '/update' }, controller.modalTarget);

    assert.equal(count, 2);
    assert.deepEqual(replacements, [{ html: 'fresh list', sameSnapshot: false }]);
    assert.equal(selectionList.innerHTML, 'old selection');
    assert.equal(inputs['input[name="destinationSnapshotSignature"]'].value, 'old');
    assert.match(toasts[0].message, /выберите направления заново/);
});

test('конфликт точки показывает актуальную версию и требует явного повтора', async () => {
    const { controller, inputs } = setupSend();
    const signatureInput = { value: 'old' };
    const fakeForm = { action: '/update' };
    controller.modalTarget = { querySelector: (selector) => selector === 'form' ? fakeForm : selector === 'input[name="snapshotSignature"]' ? signatureInput : null };
    controller.hasModalTarget = true;
    controller.locationProofTarget = { value: 'old-proof' };
    controller.hasLocationProofTarget = true;
    const conflictBox = { hidden: true };
    conflictBox.classList = {
        add(name) { if (name === 'd-none') conflictBox.hidden = true; },
        remove(name) { if (name === 'd-none') conflictBox.hidden = false; },
    };
    controller.conflictBoxTarget = conflictBox;
    controller.hasConflictBoxTarget = true;
    controller.conflictAddressTarget = { textContent: '' };
    controller.hasConflictAddressTarget = true;
    const sent = [];
    controller.formData = () => {
        const entry = { proof: controller.locationProofTarget.value, signature: signatureInput.value };
        sent.push(entry);
        return { set(key, value) { if (key === 'locationProof') entry.proof = value; if (key === 'snapshotSignature') entry.signature = value; } };
    };
    inputs['input[name="destinationSnapshotSignature"]'] = { value: 'old' };
    let calls = 0;
    context.fetch = async () => {
        calls++;
        if (calls === 1) {
            return {
                ok: false,
                status: 422,
                json: async () => ({
                    result: 'error', status: 422,
                    data: { current: { id: 'location-id', streetType: 'avenue', latitude: 0, longitude: 37, approvalProof: 'fresh-proof' }, signature: 'fresh-signature' },
                    message: 'Точка изменилась.',
                }),
            };
        }
        return { ok: true, status: 200, json: async () => wrapped(result({ signature: 'after-save-signature' })) };
    };

    await controller.send({ action: '/update' }, controller.modalTarget);
    assert.equal(calls, 1);
    assert.equal(sent.length, 1);
    assert.equal(sent[0].proof, 'old-proof');
    assert.equal(sent[0].signature, 'old');
    assert.equal(conflictBox.hidden, false);
    assert.match(controller.conflictAddressTarget.textContent, /Тип улицы: avenue/);
    assert.match(controller.conflictAddressTarget.textContent, /Широта: 0/);
    assert.equal(controller.locationProofTarget.value, 'old-proof');
    assert.equal(controller.cityTarget.value, 'Введённый город');

    await controller.retryWithCurrent({ preventDefault() {} });

    assert.equal(calls, 2);
    assert.equal(sent.length, 2);
    assert.equal(sent[1].proof, 'fresh-proof');
    assert.equal(sent[1].signature, 'old');
    assert.equal(controller.locationProofTarget.value, 'old-proof');
    assert.equal(signatureInput.value, 'old');
    assert.equal(conflictBox.hidden, true);
    assert.equal(controller.cityTarget.value, 'Введённый город');
});

test('изменение ввода после обзора направления требует повторного просмотра без подмены proof', async () => {
    const controller = modal({ city: 'Старый ввод', latitude: '55', longitude: '37' });
    controller.locationProofTarget = { value: 'original' };
    controller.hasLocationProofTarget = true;
    controller.conflictProposedTarget = { textContent: '' };
    controller.hasConflictProposedTarget = true;
    let sent = 0;
    controller.modalTarget.querySelector = () => ({});
    controller.send = async () => { sent++; };
    controller.showConflict({ id: 'one', latitude: 0, longitude: 0, approvalProof: 'fresh' }, 'signature');
    controller.latitudeTarget.value = '42';
    await controller.retryWithCurrent({ preventDefault() {} });
    assert.equal(sent, 0);
    assert.match(controller.conflictProposedTarget.textContent, /Широта: 42/);
    assert.equal(controller.locationProofTarget.value, 'original');
    await controller.retryWithCurrent({ preventDefault() {} });
    assert.equal(sent, 1);
    assert.equal(controller.locationProofTarget.value, 'original');
});
