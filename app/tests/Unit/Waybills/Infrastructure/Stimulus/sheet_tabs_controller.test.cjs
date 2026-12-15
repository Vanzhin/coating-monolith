const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../../../../assets/controllers/sheet_tabs_controller.js'), 'utf8')
    .replace("import { Controller } from '@hotwired/stimulus';", 'class Controller {}')
    .replace('export default class extends Controller', 'class SheetTabsController extends Controller');

function create({ hash = '', stored = null } = {}) {
    const shown = [];
    const urls = [];
    const saved = {};
    const buttons = new Map();
    const context = {
        window: {
            location: { hash },
            history: { replaceState: (_state, _title, url) => urls.push(url) },
            sessionStorage: { getItem: (key) => stored, setItem: (key, value) => { saved[key] = value; } },
            bootstrap: { Tab: { getOrCreateInstance: (button) => ({ show: () => shown.push(button) }) } },
        },
    };
    const SheetTabsController = vm.runInNewContext(`${source}\nSheetTabsController;`, context);
    const controller = new SheetTabsController();
    controller.element = {
        querySelector: (selector) => buttons.get(selector) ?? null,
    };

    return { controller, shown, urls, saved, buttons };
}

test('после перезагрузки открывает вкладку из хеша', () => {
    const { controller, shown, urls, buttons } = create({ hash: '#routes' });
    const routes = { getAttribute: () => '#sec-routes' };
    buttons.set('[data-bs-target="#sec-routes"]', routes);

    controller.connect();

    assert.deepEqual(shown, [routes]);
    assert.deepEqual(urls, ['#routes']);
});

test('после подключения показывает кнопку утверждения с модальным подтверждением', () => {
    const { controller, buttons } = create();
    const approve = { hidden: true };
    buttons.set('[data-bs-target="#approveWaybillModal"]', approve);

    controller.connect();

    assert.equal(approve.hidden, false);
});

test('без хеша берёт вкладку из sessionStorage', () => {
    const { controller, shown, buttons } = create({ stored: 'refuel' });
    const refuel = { getAttribute: () => '#sec-refuel' };
    buttons.set('[data-bs-target="#sec-refuel"]', refuel);

    controller.connect();

    assert.deepEqual(shown, [refuel]);
});

test('переключение вкладки пишет её в хеш и sessionStorage', () => {
    const { controller, urls, saved } = create();
    controller.remember({ target: { getAttribute: () => '#sec-absences' } });
    assert.deepEqual(urls, ['#absences']);
    assert.equal(saved['waybill-sheet-tab'], 'absences');
});

test('неизвестная вкладка не меняет адрес', () => {
    const { controller, urls, saved } = create();
    controller.remember({ target: { getAttribute: () => '#other' } });
    assert.deepEqual(urls, []);
    assert.deepEqual(saved, {});
});

test('порядок действий соответствует вкладке без дублирования кнопок', () => {
    const { controller, buttons } = create();
    const items = ['cancel', 'remove', 'approve', 'save'];
    const nodes = Object.fromEntries(items.map((name) => [name, {
        name,
        get nextElementSibling() { return nodes[items[items.indexOf(name) + 1]] ?? null; },
        before(node) {
            items.splice(items.indexOf(node.name), 1);
            items.splice(items.indexOf(name), 0, node.name);
        },
    }]));
    buttons.set('.form-savebar', { querySelector: (selector) => {
        if (selector === '[data-bs-target="#approveWaybillModal"]') return nodes.approve;
        if (selector === '[data-bs-target="#deleteWaybillModal"]') return nodes.remove;
        return null;
    } });

    controller.remember({ target: { getAttribute: () => '#sec-routes' } });
    assert.deepEqual(items, ['cancel', 'approve', 'remove', 'save']);
    controller.remember({ target: { getAttribute: () => '#sec-trips' } });
    assert.deepEqual(items, ['cancel', 'remove', 'approve', 'save']);
    controller.orderSavebar('trips');
    assert.deepEqual(items, ['cancel', 'remove', 'approve', 'save']);
});
