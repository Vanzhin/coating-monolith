const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../../../../assets/controllers/waybill_absence_calendar_controller.js'), 'utf8')
    .replace("import { Controller } from '@hotwired/stimulus';", 'class Controller {}')
    .replace('export default class extends Controller', 'class WaybillAbsenceCalendarController extends Controller');
const WaybillAbsenceCalendarController = vm.runInNewContext(`${source}\nWaybillAbsenceCalendarController;`, { document: { createElement: (tag) => fakeElement(tag) }, Date, Set, Array, String, Number, Math, RegExp, Event: class { constructor(type, init) { this.type = type; this.bubbles = init?.bubbles ?? false; } } });

function fakeClassList() {
    const names = new Set();
    return {
        add: (...items) => items.forEach((item) => names.add(item)),
        remove: (...items) => items.forEach((item) => names.delete(item)),
        toggle: (item, force) => {
            if (force === undefined) {
                if (names.has(item)) names.delete(item);
                else names.add(item);
            } else if (force) names.add(item);
            else names.delete(item);
        },
        contains: (item) => names.has(item),
        has: (item) => names.has(item),
    };
}

function fakeElement(tag = 'div') {
    const element = {
        tagName: String(tag).toUpperCase(),
        children: [],
        attributes: {},
        listeners: {},
        dataset: {},
        hidden: false,
        disabled: false,
        textContent: '',
        value: '',
        name: '',
        type: '',
        className: '',
        parent: null,
        focused: false,
        focusOptions: null,
    };
    element.classList = fakeClassList();
    element.setAttribute = (name, value) => { element.attributes[name] = String(value); };
    element.getAttribute = (name) => (name in element.attributes ? element.attributes[name] : null);
    element.removeAttribute = (name) => { delete element.attributes[name]; };
    element.addEventListener = (type, listener) => { (element.listeners[type] ??= []).push(listener); };
    element.removeEventListener = (type, listener) => { element.listeners[type] = (element.listeners[type] ?? []).filter((entry) => entry !== listener); };
    element.dispatchEvent = (event) => { for (const listener of [...(element.listeners[event.type] ?? [])]) listener.call(element, event); return true; };
    element.appendChild = (child) => { child.parent = element; element.children.push(child); return child; };
    element.remove = () => { if (element.parent) { const index = element.parent.children.indexOf(element); if (index >= 0) element.parent.children.splice(index, 1); element.parent = null; } };
    element.replaceChildren = (...nodes) => { element.children = nodes; nodes.forEach((node) => { node.parent = element; }); };
    element.focus = (options) => { element.focused = true; element.focusOptions = options; };
    element.closest = () => null;
    element.querySelector = () => null;
    element.querySelectorAll = () => [];

    return element;
}

function input(name, value = '') {
    const element = fakeElement('input');
    element.name = name;
    element.value = value;

    return element;
}

function absenceRow(from, to) {
    const row = fakeElement('div');
    row.dataset['waybill-form-target'] = 'absenceRow';
    const fromInput = input(`absences[0][from]`, from);
    const toInput = input(`absences[0][to]`, to);
    row.querySelector = (selector) => {
        if (selector === '[name$="[from]"]') return fromInput;
        if (selector === '[name$="[to]"]') return toInput;
        return null;
    };
    row.querySelectorAll = (selector) => {
        if (selector === '[name]') return [fromInput, toInput];
        if (selector === '[id], [for], [aria-controls], [aria-labelledby], [aria-describedby]') return [];
        return [];
    };

    return row;
}

function tripRow(date) {
    const row = fakeElement('div');
    const dateInput = input('trips[0][date]', date);
    row.querySelector = (selector) => (selector === '[name$="[date]"]' ? dateInput : null);

    return row;
}

function dayTemplate() {
    return { content: { firstElementChild: { cloneNode() { return fakeElement('button'); } } } };
}

function calendar(rows = [], trips = [], { from = '2026-01-01', to = '2026-01-31', today = '2026-01-15' } = {}) {
    const controller = new WaybillAbsenceCalendarController();
    const form = fakeElement('form');
    const fromInput = input('from', from);
    const toInput = input('to', to);
    const count = fakeElement('span');
    const rowsContainer = fakeElement('div');
    rowsContainer.querySelectorAll = (selector) => (selector === '[data-waybill-form-target~="absenceRow"]' ? [...rows] : []);
    rowsContainer.appendChild = (child) => { rows.push(child); rowsContainer.children.push(child); child.parent = rowsContainer; return child; };
    const template = { content: { firstElementChild: { cloneNode() { return absenceRow('', ''); } } } };
    form.querySelector = (selector) => {
        if (selector === '[name="from"]') return fromInput;
        if (selector === '[name="to"]') return toInput;
        if (selector === '[data-waybill-form-target="absenceRows"]') return rowsContainer;
        if (selector === 'template[data-waybill-form-target="absenceTemplate"]') return template;
        if (selector === '[data-waybill-form-target="absenceCount"]') return count;
        return null;
    };
    form.querySelectorAll = (selector) => (selector === '[data-waybill-form-target~="tripRow"]' ? [...trips] : []);
    const element = fakeElement('div');
    element.closest = (selector) => (selector === 'form' ? form : null);

    controller.element = element;
    controller.form = form;
    controller.rowsContainer = rowsContainer;
    controller.absenceTemplate = template;
    controller.visibleMonth = null;
    controller.syncing = false;
    controller.lockedValue = false;
    controller.calendarTarget = fakeElement('div');
    controller.monthTarget = fakeElement('b');
    controller.prevTarget = fakeElement('button');
    controller.nextTarget = fakeElement('button');
    controller.daysTarget = fakeElement('div');
    controller.markedCountTarget = fakeElement('b');
    controller.freeCountTarget = fakeElement('b');
    controller.hintTarget = fakeElement('div');
    controller.dayTemplateTarget = dayTemplate();
    controller.fallbackTarget = fakeElement('fieldset');
    controller.today = () => today;

    return { controller, form, fromInput, toInput, count, rowsContainer, rows };
}

test('monthLabel formats the nominative month name and year', () => {
    const { controller } = calendar();
    assert.equal(controller.monthLabel('2026-01'), 'Январь 2026');
    assert.equal(controller.monthLabel('2026-03'), 'Март 2026');
    assert.equal(controller.monthLabel('2025-12'), 'Декабрь 2025');
});

test('dayLabel builds a Russian date with states', () => {
    const { controller } = calendar();
    assert.equal(controller.dayLabel('2026-01-05', false, false), '5 января 2026');
    assert.equal(controller.dayLabel('2026-01-05', true, false), '5 января 2026, без поездок');
    assert.equal(controller.dayLabel('2026-01-05', true, true), '5 января 2026, без поездок, есть поездки');
});

test('period returns null for empty, invalid or reversed dates', () => {
    const { controller, fromInput, toInput } = calendar();
    fromInput.value = '';
    assert.equal(controller.period(), null);
    fromInput.value = '2026-02-30';
    toInput.value = '2026-03-01';
    assert.equal(controller.period(), null);
    fromInput.value = '2026-03-01';
    toInput.value = '2026-02-01';
    assert.equal(controller.period(), null);
    fromInput.value = '2026-01-01';
    toInput.value = '2026-01-31';
    const period = controller.period();
    assert.equal(period.from, '2026-01-01');
    assert.equal(period.to, '2026-01-31');
});

test('dirtyReason accepts clean in-period non-overlapping ranges', () => {
    const rows = [absenceRow('2026-01-05', '2026-01-07'), absenceRow('2026-01-10', '2026-01-10')];
    const { controller } = calendar(rows);
    assert.equal(controller.dirtyReason({ from: '2026-01-01', to: '2026-01-31' }), null);
});

test('dirtyReason flags empty, reversed, out-of-period and overlapping ranges', () => {
    const period = { from: '2026-01-01', to: '2026-01-31' };
    assert.equal(calendar([absenceRow('', '2026-01-02')]).controller.dirtyReason(period), 'Укажите начало и окончание каждого периода без поездок, чтобы увидеть календарь.');
    assert.equal(calendar([absenceRow('2026-01-05', '2026-01-02')]).controller.dirtyReason(period), 'Начало периода без поездок не может быть позже окончания.');
    assert.equal(calendar([absenceRow('2025-12-31', '2026-01-02')]).controller.dirtyReason(period), 'Период без поездок должен находиться внутри периода путевого листа.');
    const overlapping = [absenceRow('2026-01-05', '2026-01-10'), absenceRow('2026-01-09', '2026-01-12')];
    assert.equal(calendar(overlapping).controller.dirtyReason(period), 'Периоды без поездок не должны пересекаться.');
});

test('markedDays unions valid ranges ignoring invalid ones', () => {
    const rows = [absenceRow('2026-01-05', '2026-01-07'), absenceRow('2026-01-07', '2026-01-08'), absenceRow('', '')];
    const { controller } = calendar(rows);
    assert.deepEqual([...controller.markedDays()].sort(), ['2026-01-05', '2026-01-06', '2026-01-07', '2026-01-08']);
});

test('writeRanges merges adjacent days into inclusive ranges and removes extras', () => {
    const rows = [absenceRow('2026-01-05', '2026-01-07')];
    const { controller, rowsContainer } = calendar(rows);
    controller.writeRanges(['2026-01-01', '2026-01-02', '2026-01-05', '2026-01-06', '2026-01-07'].sort());

    assert.equal(rows.length, 2);
    assert.equal(rows[0].querySelector('[name$="[from]"]').value, '2026-01-01');
    assert.equal(rows[0].querySelector('[name$="[to]"]').value, '2026-01-02');
    assert.equal(rows[1].querySelector('[name$="[from]"]').value, '2026-01-05');
    assert.equal(rows[1].querySelector('[name$="[to]"]').value, '2026-01-07');
});

test('writeRanges splits a range into two when a middle day is removed', () => {
    const rows = [absenceRow('2026-01-01', '2026-01-05')];
    const { controller } = calendar(rows);
    controller.writeRanges(['2026-01-01', '2026-01-02', '2026-01-04', '2026-01-05']);

    assert.equal(rows.length, 2);
    assert.equal(rows[0].querySelector('[name$="[from]"]').value, '2026-01-01');
    assert.equal(rows[0].querySelector('[name$="[to]"]').value, '2026-01-02');
    assert.equal(rows[1].querySelector('[name$="[from]"]').value, '2026-01-04');
    assert.equal(rows[1].querySelector('[name$="[to]"]').value, '2026-01-05');
});

test('writeRanges renumbers rows after adding and removing', () => {
    const rows = [absenceRow('2026-01-01', '2026-01-01')];
    const { controller } = calendar(rows);
    controller.writeRanges(['2026-01-01', '2026-01-02', '2026-01-04']);

    assert.equal(rows.length, 2);
    const firstFrom = rows[0].querySelector('[name$="[from]"]');
    assert.equal(firstFrom.name, 'absences[0][from]');
    const secondFrom = rows[1].querySelector('[name$="[from]"]');
    assert.equal(secondFrom.name, 'absences[1][from]');
});

test('clean render shows the calendar, hides the fallback and opens the current month', () => {
    const rows = [absenceRow('2026-01-10', '2026-01-12')];
    const { controller, count } = calendar(rows, [], { from: '2026-01-01', to: '2026-03-31', today: '2026-02-15' });

    controller.render();

    assert.equal(controller.calendarTarget.hidden, false);
    assert.equal(controller.fallbackTarget.hidden, true);
    assert.equal(controller.monthTarget.textContent, 'Февраль 2026');
    assert.equal(controller.markedCountTarget.textContent, '3');
    assert.equal(controller.freeCountTarget.textContent, '87');
    assert.equal(count.textContent, '3');
    assert.equal(controller.prevTarget.disabled, false);
    assert.equal(controller.nextTarget.disabled, false);
});

test('render opens the first period month when today is outside the period', () => {
    const { controller } = calendar([], [], { from: '2026-05-01', to: '2026-07-31', today: '2026-01-15' });

    controller.render();

    assert.equal(controller.monthTarget.textContent, 'Май 2026');
});

test('render day cells mark weekend, today, trips and disable occupied days', () => {
    const trips = [tripRow('2026-01-10')];
    const rows = [absenceRow('2026-01-05', '2026-01-06')];
    const { controller } = calendar(rows, trips, { from: '2026-01-01', to: '2026-01-31', today: '2026-01-05' });

    controller.render();
    const days = controller.daysTarget.children;
    const byDay = Object.fromEntries(days.filter((day) => day.dataset.day).map((day) => [day.dataset.day, day]));

    assert.equal(byDay['2026-01-01'].disabled, false);
    assert.equal(byDay['2026-01-05'].classList.contains('is-marked'), true);
    assert.equal(byDay['2026-01-05'].classList.contains('is-today'), true);
    assert.equal(byDay['2026-01-10'].classList.contains('is-trip'), true);
    assert.equal(byDay['2026-01-10'].disabled, true);
    assert.equal(byDay['2026-01-10'].getAttribute('aria-label'), '10 января 2026, есть поездки');
    assert.equal(byDay['2026-01-11'].classList.contains('is-weekend'), true);
});

test('a conflicting day is marked and still toggleable to unmark', () => {
    const trips = [tripRow('2026-01-10')];
    const rows = [absenceRow('2026-01-10', '2026-01-10')];
    const { controller } = calendar(rows, trips, { from: '2026-01-01', to: '2026-01-31', today: '2026-01-15' });

    controller.render();
    const day = controller.daysTarget.children.find((cell) => cell.dataset.day === '2026-01-10');

    assert.equal(day.classList.contains('is-marked'), true);
    assert.equal(day.classList.contains('is-trip'), true);
    assert.equal(day.disabled, false);
    assert.equal(day.getAttribute('aria-pressed'), 'true');
    assert.equal(day.getAttribute('aria-label'), '10 января 2026, без поездок, есть поездки');
});

test('render falls back to the range editor with an explanation when data is dirty', () => {
    const rows = [absenceRow('2025-12-31', '2026-01-05')];
    const { controller } = calendar(rows, [], { from: '2026-01-01', to: '2026-01-31' });

    controller.render();

    assert.equal(controller.calendarTarget.hidden, true);
    assert.equal(controller.fallbackTarget.hidden, false);
    assert.equal(controller.hintTarget.hidden, false);
    assert.match(controller.hintTarget.textContent, /внутри периода путевого листа/);
});

test('render shows a period hint and hides the fallback when the period is missing', () => {
    const { controller } = calendar([], [], { from: '', to: '' });

    controller.render();

    assert.equal(controller.calendarTarget.hidden, true);
    assert.equal(controller.fallbackTarget.hidden, true);
    assert.match(controller.hintTarget.textContent, /Выберите период путевого листа/);
});

test('toggleDay marks a free day, merges ranges and updates the count', () => {
    const rows = [absenceRow('2026-01-05', '2026-01-05')];
    const { controller, count } = calendar(rows, [], { from: '2026-01-01', to: '2026-01-31', today: '2026-01-15' });
    controller.render();

    const day = controller.daysTarget.children.find((cell) => cell.dataset.day === '2026-01-06');
    controller.toggleDay({ currentTarget: day });

    assert.equal(rows.length, 1);
    assert.equal(rows[0].querySelector('[name$="[from]"]').value, '2026-01-05');
    assert.equal(rows[0].querySelector('[name$="[to]"]').value, '2026-01-06');
    assert.equal(count.textContent, '2');
});

test('toggleDay ignores disabled days and locked sheets', () => {
    const rows = [absenceRow('2026-01-05', '2026-01-05')];
    const { controller } = calendar(rows, [], { from: '2026-01-01', to: '2026-01-31', today: '2026-01-15' });
    controller.render();
    const disabled = controller.daysTarget.children.find((cell) => cell.dataset.day === '2026-01-01');
    disabled.disabled = true;
    const before = rows[0].querySelector('[name$="[to]"]').value;

    controller.toggleDay({ currentTarget: disabled });

    assert.equal(rows[0].querySelector('[name$="[to]"]').value, before);
});

test('month navigation stops at the period bounds and keeps focus', () => {
    const { controller } = calendar([], [], { from: '2026-01-01', to: '2026-02-28', today: '2026-01-15' });
    controller.render();
    assert.equal(controller.monthTarget.textContent, 'Январь 2026');

    controller.nextMonth();
    assert.equal(controller.monthTarget.textContent, 'Февраль 2026');
    assert.equal(controller.nextTarget.focused, true);

    controller.nextMonth();
    assert.equal(controller.monthTarget.textContent, 'Февраль 2026');

    controller.prevMonth();
    assert.equal(controller.monthTarget.textContent, 'Январь 2026');
    controller.prevMonth();
    assert.equal(controller.monthTarget.textContent, 'Январь 2026');
});

test('writeRanges announces absence changes so other form parts can redraw', () => {
    const { controller, form, rows } = calendar([absenceRow('2026-01-05', '2026-01-07')]);
    const events = [];
    form.dispatchEvent = (event) => { events.push(event.type); return true; };

    controller.writeRanges(['2026-01-06']);

    assert.deepEqual(events, ['waybill:absences-changed']);
    assert.equal(rows.length, 1);
    assert.equal(controller.input(rows[0], 'from').value, '2026-01-06');
    assert.equal(controller.input(rows[0], 'to').value, '2026-01-06');
});
