const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const assets = path.resolve(__dirname, '../../../../../assets');
const source = fs.readFileSync(path.join(assets, 'location_card.js'), 'utf8').replaceAll('export function ', 'function ');
const update = vm.runInNewContext(`${source}\nupdateLocationCard;`);
const placeholder = '00000000-0000-0000-0000-000000000000';

function card() {
    const edit = { dataset: { updateUrlTemplate: `/locations/${placeholder}` } };
    const add = { dataset: {} };
    const remove = { dataset: { deleteUrlTemplate: `/routes/${placeholder}` } };
    const roles = { 'location-edit': edit, 'route-add': add, 'route-remove': remove };
    const trigger = { hidden: true };
    const menu = { querySelector: () => [edit, add, remove].find((action) => !action.hidden && !action.disabled) ?? null };
    return { edit, add, remove, trigger, dataset: {}, querySelector(selector) {
        if (selector === '.address-card__menu') return menu;
        if (selector === '.address-card__more') return trigger;
        return roles[selector.match(/"(.+)"/)?.[1]];
    } };
}

test('switching a card replaces every URL, id and address, then clearing hides actions', () => {
    const element = card();
    const screen = { dataset: { routeLocationIds: 'old,new', locationPermissions: '{"old":true,"new":true}' } };
    update(element, { id: 'old', city: 'Старая' }, screen);
    update(element, { id: 'new', city: 'Новая', latitude: 55, longitude: 65 }, screen);
    assert.equal(element.dataset.locationCardId, 'new');
    assert.equal(element.edit.dataset.updateUrl, '/locations/new');
    assert.equal(element.edit.dataset.locationCity, 'Новая');
    assert.equal(element.add.dataset.routeId, 'new');
    assert.equal(element.add.dataset.routeLatitude, 55);
    assert.equal(element.remove.dataset.bsUrl, '/routes/new');
    assert.equal(element.remove.dataset.bsLocationId, 'new');
    assert.equal(element.add.hidden, true);
    assert.equal(element.remove.hidden, false);
    assert.equal(element.trigger.hidden, false);
    update(element, {}, screen);
    assert.equal(element.edit.hidden, true);
    assert.equal(element.add.hidden, true);
    assert.equal(element.remove.hidden, true);
    assert.equal(element.trigger.hidden, true);
});

test('blank dynamic card and departure get actions when a non-favourite location is assigned', () => {
    for (const element of [card(), card()]) {
        update(element, { locationId: 'new', city: 'Город', canEdit: true }, { dataset: { routeLocationIds: 'old', locationPermissions: '[]' } });
        assert.equal(element.edit.hidden, false);
        assert.equal(element.add.hidden, false);
        assert.equal(element.remove.hidden, true);
    }
});

test('permission follows the current point, including unknown and foreign points', () => {
    const element = card();
    const screen = { dataset: { routeLocationIds: '', locationPermissions: '{"own":true,"foreign":false}' } };
    update(element, { id: 'own', locationProof: 'own-proof' }, screen);
    assert.equal(element.edit.hidden, false);
    assert.equal(element.edit.dataset.locationProof, 'own-proof');
    update(element, { id: 'foreign' }, screen);
    assert.equal(element.edit.hidden, true);
    assert.equal(element.edit.dataset.locationCanEdit, 'false');
    update(element, { id: 'unknown' }, screen);
    assert.equal(element.edit.hidden, true);
    update(element, { id: 'new', canEdit: true }, screen);
    assert.equal(element.edit.hidden, false);
    update(element, { id: 'foreign' }, screen);
    update(element, { id: 'new' }, screen);
    assert.equal(element.edit.hidden, false);
    update(element, { id: 'new', canEdit: false }, screen);
    assert.equal(element.edit.hidden, true);
});

test('locked card without action controls can still display favourite status', () => {
    const classes = new Set();
    const icon = { classList: { toggle(name, enabled) { if (enabled) classes.add(name); else classes.delete(name); } } };
    const status = { attributes: {}, setAttribute(name, value) { this.attributes[name] = value; }, querySelector: () => icon };
    const element = { dataset: {}, querySelector: (selector) => selector.includes('route-status') ? status : null };
    update(element, { id: 'new' }, { dataset: { routeLocationIds: 'new' } });
    assert.equal(status.hidden, false);
    assert.equal(status.attributes['aria-pressed'], 'true');
    assert.equal(classes.has('bi-star-fill'), true);
    update(element, { id: 'other' }, { dataset: { routeLocationIds: 'new' } });
    assert.equal(status.attributes['aria-pressed'], 'false');
    assert.equal(classes.has('bi-star'), true);
    update(element, {}, { dataset: { routeLocationIds: 'new' } });
    assert.equal(status.hidden, true);
});

test('edit modal uses the POST endpoint', () => {
    const controllerSource = fs.readFileSync(path.join(assets, 'controllers/location_edit_controller.js'), 'utf8')
        .replace("import { Controller } from '@hotwired/stimulus';", 'class Controller {}')
        .replace("import { withPending } from '../pending';", fs.readFileSync(path.join(assets, 'pending.js'), 'utf8').replace('export async function', 'async function'))
        .replace("import { showToast } from '../flash_toast.js';", 'function showToast() {}')
        .replace("import { conflictValues } from '../location_conflict.js';", fs.readFileSync(path.join(assets, 'location_conflict.js'), 'utf8').replaceAll('export ', ''))
        .replace("import { clearCoordinatesOnAddressChange } from '../location_address.js';", 'function clearCoordinatesOnAddressChange() {}')
        .replace('export default class extends Controller', 'class LocationEdit extends Controller');
    const Controller = vm.runInNewContext(`${controllerSource}\nLocationEdit;`, { window: {}, document: { querySelector: () => null } });
    const controller = new Controller();
    controller.formTarget = {};
    controller.application = { getControllerForElementAndIdentifier: () => ({ fill() {}, read() { return {}; } }) };
    controller.element = { querySelector: () => null };
    controller.openLocation({ locationId: 'new', updateUrl: '/locations/new' });
    assert.equal(controller.formTarget.action, '/locations/new');
});
