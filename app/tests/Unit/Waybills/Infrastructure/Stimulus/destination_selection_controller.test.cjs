const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../../../../assets/controllers/destination_selection_controller.js'), 'utf8')
    .replace("import { Controller } from '@hotwired/stimulus';", 'class Controller {}')
    .replace('export function formatDestinationSelection', 'function formatDestinationSelection')
    .replace('export default class extends Controller', 'class DestinationSelectionController extends Controller');

function fixture(count = 4, mode = 'all', indexes = []) {
    const calls = [];
    const window = { bootstrap: { Modal: { getOrCreateInstance: () => ({ show: () => calls.push('show'), hide: () => calls.push('hide') }) } } };
    const Controller = vm.runInNewContext(`${source}\nDestinationSelectionController;`, { window });
    const controller = new Controller();
    const inputs = {
        destinationSelectionMode: { value: mode },
        destinationSelection: { value: JSON.stringify(indexes) },
        destinationSnapshotSignature: { value: 'fresh' },
    };
    const form = { querySelector: (selector) => inputs[selector.match(/name="([^"]+)"/)?.[1]] ?? null };
    const rows = Array.from({ length: count }, (_, i) => {
        const box = { checked: true };
        const row = {
            dataset: { destinationIndex: String(i), destinationText: `точка ${i} город ${i % 2}` },
            hidden: false,
            querySelector: (selector) => selector === 'strong' ? { textContent: `Точка ${i}` } : box,
        };
        box.closest = () => row;
        return { row, box };
    });
    const filters = ['all', 'selected', 'unselected'].map((filter) => {
        const classes = new Set(filter === 'all' ? ['active'] : []);
        const button = {
            dataset: { filter },
            classList: { contains: (name) => classes.has(name), toggle: (name, value) => value ? classes.add(name) : classes.delete(name) },
            setAttribute: (name, value) => { if (name === 'aria-pressed') button.pressed = value; },
        };
        return button;
    });
    const listeners = new Map();
    controller.modalTarget = {
        closest: () => ({ querySelector: () => form }),
        addEventListener: (name, fn) => listeners.set(name, fn),
        removeEventListener: (name) => listeners.delete(name),
    };
    controller.element = { dataset: { destinationCurrentSignature: 'fresh' }, closest: () => form };
    controller.listTarget = { querySelectorAll: (selector) => selector === '.wb-select-row' ? rows.map(({ row }) => row) : rows.map(({ box }) => box) };
    controller.hasListTarget = true;
    controller.searchTarget = { value: '', focus: () => calls.push('search-focus') };
    controller.hasSearchTarget = true;
    controller.filterTargets = filters;
    for (const name of ['selectedCount', 'visibleCount', 'allCount', 'selectedFilterCount', 'unselectedCount', 'totalCount', 'cardState', 'empty']) {
        controller[`${name}Target`] = { textContent: '', hidden: false };
        controller[`has${name[0].toUpperCase()}${name.slice(1)}Target`] = true;
    }
    controller.formatTarget = { value: 'fallback' };
    controller.fallbackTarget = { disabled: false, hidden: false };
    controller.compactTargets = [inputs.destinationSelectionMode, inputs.destinationSelection, inputs.destinationSnapshotSignature];
    controller.compactTargets.forEach((input) => { input.disabled = true; });
    controller.openButtonTarget = { hidden: true };
    controller.hasFormatTarget = controller.hasFallbackTarget = controller.hasCompactTarget = controller.hasOpenButtonTarget = true;
    return { controller, rows, filters, inputs, listeners, calls, window };
}

function dynamicList(items) {
    const makeRow = ({ id, title, checked = false }, index) => {
        const box = { checked, focus(options) { this.focused = options; } };
        const row = {
            dataset: { destinationId: id, destinationIndex: String(index), destinationText: title.toLowerCase() },
            hidden: false,
            querySelector(selector) {
                if (selector === 'strong') return { textContent: title };
                if (selector === 'small') return { textContent: '' };
                return selector === 'input[type="checkbox"]' ? box : null;
            },
        };
        box.closest = () => row;
        return row;
    };
    let rows = items.map(makeRow);
    return {
        get childNodes() { return rows; },
        set innerHTML(value) { rows = JSON.parse(value).map(makeRow); },
        cloneNode() { return dynamicList([]); },
        replaceChildren(...children) { rows = children; },
        querySelectorAll(selector) {
            if (selector === '.wb-select-row') return rows;
            if (selector === 'input[type="checkbox"]') return rows.map((row) => row.querySelector(selector));
            return [];
        },
    };
}

function dynamicFixture(items) {
    const result = fixture(0, 'all', []);
    const { controller } = result;
    controller.listTarget = dynamicList(items);
    for (const name of ['updateNotice', 'noticeMessage', 'previousContainer', 'previousSelection', 'refreshButton', 'applyButton']) {
        controller[`${name}Target`] = { hidden: true, disabled: false, textContent: '' };
        controller[`has${name[0].toUpperCase()}${name.slice(1)}Target`] = true;
    }
    controller.connect();
    controller.open({ preventDefault() {}, currentTarget: {} });
    return result;
}

function checks(controller) {
    return controller.listTarget.querySelectorAll('input[type="checkbox"]').map((box) => box.checked);
}

test('успешная инициализация включает только компактный формат', () => {
    const { controller, listeners } = fixture();
    controller.connect();
    assert.equal(listeners.has('hidden.bs.modal'), true);
    assert.equal(controller.fallbackTarget.disabled, true);
    assert.equal(controller.fallbackTarget.hidden, true);
    assert.ok(controller.compactTargets.every((input) => !input.disabled));
    assert.equal(controller.formatTarget.value, 'compact');
    assert.equal(controller.openButtonTarget.hidden, false);
    controller.disconnect();
    assert.equal(listeners.size, 0);
});

for (const [count, expected] of [[0, 'Направления не выбраны'], [1, 'Все 1 направление'], [2, 'Все 2 направления'], [4, 'Все 4 направления'], [5, 'Все 5 направлений'], [11, 'Все 11 направлений'], [14, 'Все 14 направлений'], [21, 'Все 21 направление'], [22, 'Все 22 направления'], [25, 'Все 25 направлений'], [111, 'Все 111 направлений']]) {
    test(`счётчик применённого выбора: все ${count}`, () => {
        const { controller } = fixture(count);
        controller.connect();
        controller.refresh();
        assert.equal(controller.cardStateTarget.textContent, expected);
    });
}

test('счётчик не отражает черновик или отмену, но обновляется при применении', () => {
    const { controller, listeners } = fixture(4, 'include', [1]);
    controller.connect();
    controller.refresh();
    assert.equal(controller.cardStateTarget.textContent, 'Выбрано 1 из 4');
    controller.open({ preventDefault() {}, currentTarget: {} });
    controller.selectAll();
    assert.equal(controller.cardStateTarget.textContent, 'Выбрано 1 из 4');
    listeners.get('hide.bs.modal')();
    assert.equal(controller.cardStateTarget.textContent, 'Выбрано 1 из 4');
    controller.open({ preventDefault() {}, currentTarget: {} });
    controller.clearAll();
    controller.apply();
    assert.equal(controller.cardStateTarget.textContent, 'Направления не выбраны');
    controller.open({ preventDefault() {}, currentTarget: {} });
    controller.selectAll();
    controller.apply();
    assert.equal(controller.cardStateTarget.textContent, 'Все 4 направления');
});

test('после конфликта компактная подпись остаётся пустой до явного применения', () => {
    const { controller, inputs, rows } = fixture(3, '', []);
    inputs.destinationSnapshotSignature.value = '';
    controller.connect();
    assert.equal(inputs.destinationSnapshotSignature.value, '');
    controller.open({ preventDefault() {}, currentTarget: {} });
    assert.deepEqual(rows.map(({ box }) => box.checked), [false, false, false]);
    assert.equal(inputs.destinationSnapshotSignature.value, '');
    rows[1].box.checked = true;
    controller.apply();
    assert.equal(inputs.destinationSelectionMode.value, 'include');
    assert.equal(inputs.destinationSelection.value, '[1]');
    assert.equal(inputs.destinationSnapshotSignature.value, 'fresh');
});

test('устаревший выбор сохраняется в форме, но не применяется к изменившемуся списку', () => {
    const { controller, inputs, rows } = fixture(3, 'include', [1]);
    inputs.destinationSnapshotSignature.value = 'old';
    controller.connect();
    controller.open({ preventDefault() {}, currentTarget: {} });
    assert.deepEqual(rows.map(({ box }) => box.checked), [false, false, false]);
    assert.equal(inputs.destinationSelection.value, '[1]');
    rows[2].box.checked = true;
    controller.apply();
    assert.equal(inputs.destinationSelection.value, '[2]');
    assert.equal(inputs.destinationSnapshotSignature.value, 'fresh');
});

test('без Bootstrap или при ошибке инициализации fallback не переключается', () => {
    for (const fail of ['bootstrap', 'listener']) {
        const { controller, window } = fixture();
        if (fail === 'bootstrap') delete window.bootstrap;
        else controller.modalTarget.addEventListener = () => { throw new Error('listener'); };
        if (fail === 'listener') assert.throws(() => controller.connect(), /listener/);
        else controller.connect();
        assert.equal(controller.fallbackTarget.disabled, false);
        assert.equal(controller.fallbackTarget.hidden, false);
        assert.ok(controller.compactTargets.every((input) => input.disabled));
        assert.equal(controller.formatTarget.value, 'fallback');
        assert.equal(controller.openButtonTarget.hidden, true);
    }
});

test('ручной выбор обновляет счётчики и активный фильтр', () => {
    const { controller, rows, filters, calls } = fixture(3);
    controller.connect();
    controller.renderDraft();
    controller.filter({ currentTarget: filters[1] });
    rows[0].box.checked = false;
    controller.change({ currentTarget: rows[0].box });
    assert.equal(rows[0].row.hidden, true);
    assert.equal(controller.selectedCountTarget.textContent, '2');
    assert.equal(controller.selectedFilterCountTarget.textContent, '2');
    assert.equal(controller.unselectedCountTarget.textContent, '1');
    assert.equal(controller.visibleCountTarget.textContent, '2');
    assert.deepEqual(calls, ['search-focus']);
});

test('групповые действия учитывают поиск и фильтр либо весь большой список', () => {
    const { controller, rows, filters } = fixture(500, 'include', [0, 2, 4]);
    controller.connect();
    controller.renderDraft();
    controller.searchTarget.value = ' ГОРОД 0 ';
    controller.filter({ currentTarget: filters[2] });
    controller.selectVisible();
    assert.equal(rows.filter(({ box }) => box.checked).length, 250);
    assert.equal(controller.visibleCountTarget.textContent, '0');
    assert.equal(controller.emptyTarget.hidden, false);
    controller.selectAll();
    assert.equal(rows.filter(({ box }) => box.checked).length, 500);
    controller.clearAll();
    assert.equal(rows.filter(({ box }) => box.checked).length, 0);
    controller.filter({ currentTarget: filters[1] });
    controller.selectVisible();
    assert.equal(rows.filter(({ box }) => box.checked).length, 0);
});

test('выбор показанных не добавляет неотмеченные строки при фильтре «Выбраны»', () => {
    const { controller, rows, filters } = fixture(5, 'include', [0, 2]);
    controller.connect();
    controller.renderDraft();
    controller.filter({ currentTarget: filters[1] });
    controller.selectVisible();
    assert.deepEqual(rows.map(({ box }) => box.checked), [true, false, true, false, false]);
    assert.equal(filters[1].pressed, 'true');
    assert.equal(filters[0].pressed, 'false');
});

test('кнопка выбора показанных появляется только при поиске или фильтрации', () => {
    const { controller, filters } = fixture(3);
    controller.selectVisibleTarget = { hidden: false, textContent: '' };
    controller.hasSelectVisibleTarget = true;
    controller.connect();
    controller.renderDraft();
    assert.equal(controller.selectVisibleTarget.hidden, true);
    controller.searchTarget.value = 'город 0';
    controller.search();
    assert.equal(controller.selectVisibleTarget.hidden, false);
    assert.equal(controller.selectVisibleTarget.textContent, 'Выбрать показанные (2)');
    controller.searchTarget.value = '';
    controller.filter({ currentTarget: filters[1] });
    assert.equal(controller.selectVisibleTarget.hidden, false);
});

test('старые фикстуры без целей переключения оставляют fallback как есть', () => {
    const { controller } = fixture();
    controller.hasFormatTarget = false;
    controller.connect();
    assert.equal(controller.fallbackTarget.disabled, false);
    assert.equal(controller.formatTarget.value, 'fallback');
});

test('отмена восстанавливает применённый выбор, применение записывает компактное состояние и возвращает фокус', () => {
    const { controller, rows, inputs, listeners, calls } = fixture(4, 'include', [1]);
    controller.connect();
    const button = { focus: () => calls.push('return-focus') };
    const open = () => controller.open({ preventDefault() {}, currentTarget: button });
    open();
    controller.selectAll();
    listeners.get('hidden.bs.modal')();
    assert.equal(inputs.destinationSelection.value, '[1]');
    open();
    assert.deepEqual(rows.map(({ box }) => box.checked), [false, true, false, false]);
    controller.clearAll();
    rows[2].box.checked = true;
    controller.apply();
    assert.equal(inputs.destinationSelectionMode.value, 'include');
    assert.equal(inputs.destinationSelection.value, '[2]');
    assert.equal(inputs.destinationSnapshotSignature.value, 'fresh');
    assert.equal(controller.cardStateTarget.textContent, 'Выбрано 1 из 4');
    assert.deepEqual(calls, ['show', 'return-focus', 'show', 'hide']);
});

test('пустой список имеет нулевые счётчики без ложного результата поиска', () => {
    const { controller } = fixture(0);
    controller.connect();
    controller.renderDraft();
    assert.equal(controller.allCountTarget.textContent, '0');
    assert.equal(controller.totalCountTarget.textContent, '0');
    assert.equal(controller.visibleCountTarget.textContent, '0');
    assert.equal(controller.emptyTarget.hidden, true);
    controller.selectVisible();
    controller.apply();
    assert.equal(controller.selectedCountTarget.textContent, '0');
});

for (const [operation, next, expected] of [
    ['добавление', [{ id: 'a', title: 'А' }, { id: 'b', title: 'Б' }, { id: 'c', title: 'В' }, { id: 'd', title: 'Г', checked: true }], [false, true, false, false]],
    ['редактирование', [{ id: 'a', title: 'А' }, { id: 'b', title: 'Новая Б' }, { id: 'c', title: 'В' }], [false, true, false]],
    ['удаление', [{ id: 'a', title: 'А' }, { id: 'c', title: 'В' }], [false, false]],
    ['перестановка', [{ id: 'b', title: 'Б' }, { id: 'a', title: 'А' }, { id: 'c', title: 'В' }], [true, false, false]],
    ['замена точки', [{ id: 'a', title: 'А' }, { id: 'new', title: 'Новая' }, { id: 'c', title: 'В' }], [false, false, false]],
]) {
    test(`${operation} сохраняет незавершённый выбор по ID и не применяет его автоматически`, () => {
        const { controller, inputs } = dynamicFixture([{ id: 'a', title: 'А' }, { id: 'b', title: 'Б' }, { id: 'c', title: 'В' }]);
        const boxes = controller.listTarget.querySelectorAll('input[type="checkbox"]');
        boxes[0].checked = false;
        boxes[1].checked = true;
        boxes[2].checked = false;
        controller.searchTarget.value = 'а';
        assert.equal(controller.replaceList(JSON.stringify(next)), true);
        assert.deepEqual(checks(controller), expected);
        assert.equal(controller.searchTarget.value, 'а');
        assert.equal(inputs.destinationSelectionMode.value, 'all');
        assert.equal(inputs.destinationSnapshotSignature.value, 'fresh');
        assert.equal(controller.updateNoticeTarget.hidden, false);
        assert.equal(controller.applyButtonTarget.disabled, false);
        if (operation === 'удаление' || operation === 'замена точки') {
            assert.equal(controller.previousContainerTarget.hidden, false);
            assert.match(controller.previousSelectionTarget.textContent, /Б: выбрано/);
        }
        controller.element.dataset.destinationCurrentSignature = 'after-update';
        controller.apply();
        assert.equal(inputs.destinationSnapshotSignature.value, 'after-update');
    });
}

test('неоднозначный список сохраняет старые отметки до явного пересмотра', () => {
    const { controller, inputs } = dynamicFixture([{ id: 'a', title: 'Первая А' }, { id: 'a', title: 'Вторая А' }, { id: 'b', title: 'Б' }]);
    const boxes = controller.listTarget.querySelectorAll('input[type="checkbox"]');
    boxes[0].checked = false;
    boxes[1].checked = true;
    boxes[2].checked = false;
    assert.equal(controller.replaceList(JSON.stringify([{ id: 'a', title: 'А' }, { id: 'b', title: 'Б' }])), false);
    assert.deepEqual(checks(controller), [false, true, false]);
    assert.equal(controller.applyButtonTarget.disabled, true);
    assert.equal(controller.refreshButtonTarget.hidden, false);
    controller.apply();
    assert.equal(inputs.destinationSelectionMode.value, 'all');
    boxes[2].checked = true;
    controller.acceptUpdatedList();
    assert.deepEqual(checks(controller), [false, false]);
    assert.match(controller.previousSelectionTarget.textContent, /Вторая А: выбрано/);
    assert.match(controller.previousSelectionTarget.textContent, /Б: выбрано/);
    assert.equal(controller.previousContainerTarget.hidden, false);
    assert.equal(controller.applyButtonTarget.disabled, false);
    assert.equal(controller.refreshButtonTarget.hidden, true);
    controller.element.dataset.destinationCurrentSignature = 'after-update';
    controller.apply();
    assert.equal(inputs.destinationSelectionMode.value, 'include');
    assert.equal(inputs.destinationSelection.value, '[]');
    assert.equal(inputs.destinationSnapshotSignature.value, 'after-update');
});

test('отмена неоднозначного выбора не подтверждает устаревшую подпись', () => {
    const { controller, inputs, listeners } = dynamicFixture([{ id: 'a', title: 'Первая' }, { id: 'a', title: 'Вторая' }]);
    controller.listTarget.querySelectorAll('input[type="checkbox"]')[0].checked = false;
    assert.equal(controller.replaceList(JSON.stringify([{ id: 'a', title: 'А' }])), false);
    controller.element.dataset.destinationCurrentSignature = 'after-update';
    listeners.get('hide.bs.modal')();
    assert.equal(inputs.destinationSnapshotSignature.value, 'fresh');
    assert.equal(controller.updateNoticeTarget.hidden, true);
    controller.open({ preventDefault() {}, currentTarget: {} });
    assert.deepEqual(checks(controller), [false]);
    assert.equal(inputs.destinationSnapshotSignature.value, 'fresh');
});

test('при неизменной подписи открытый черновик не заменяется даже для одинаковых ID', () => {
    const { controller } = dynamicFixture([{ id: 'a', title: 'Первая' }, { id: 'a', title: 'Вторая' }]);
    controller.listTarget.querySelectorAll('input[type="checkbox"]')[0].checked = false;
    assert.equal(controller.replaceList(JSON.stringify([{ id: 'a', title: 'Другая' }]), true), true);
    assert.deepEqual(checks(controller), [false, true]);
    assert.equal(controller.updateNoticeTarget.hidden, true);
});

test('при обновлении клавиатурный фокус остаётся на той же точке или возвращается к поиску', () => {
    const { controller, calls } = dynamicFixture([{ id: 'a', title: 'А' }, { id: 'b', title: 'Б' }]);
    const boxes = controller.listTarget.querySelectorAll('input[type="checkbox"]');
    controller.listTarget.ownerDocument = { activeElement: boxes[1] };
    controller.replaceList(JSON.stringify([{ id: 'b', title: 'Б' }, { id: 'a', title: 'А' }]));
    const moved = controller.listTarget.querySelectorAll('input[type="checkbox"]')[0];
    assert.equal(moved.focused.preventScroll, true);
    controller.listTarget.ownerDocument.activeElement = moved;
    controller.replaceList(JSON.stringify([{ id: 'a', title: 'А' }]));
    assert.deepEqual(calls, ['show', 'search-focus']);
});
