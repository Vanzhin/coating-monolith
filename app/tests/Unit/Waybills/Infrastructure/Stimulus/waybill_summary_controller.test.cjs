const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../../../../assets/controllers/waybill_summary_controller.js'), 'utf8')
    .replace("import { Controller } from '@hotwired/stimulus';", 'class Controller {}')
    .replace('export default class extends Controller', 'class SummaryController extends Controller');

function fixture(height = 800, missingToggle = false) {
    const listeners = new Map();
    const viewportListeners = new Map();
    const elementListeners = new Map();
    const window = { innerHeight: height, scrollY: 400,
        visualViewport: { height, offsetTop: 0,
            addEventListener(name, fn) { viewportListeners.set(name, fn); },
            removeEventListener(name) { viewportListeners.delete(name); } },
        addEventListener(name, fn) { listeners.set(name, fn); },
        removeEventListener(name) { listeners.delete(name); } };
    const document = { querySelector: () => null, addEventListener(name, fn) { elementListeners.set(name, fn); }, removeEventListener(name) { elementListeners.delete(name); } };
    const Controller = vm.runInNewContext(`${source}\nSummaryController;`, {
        window, document, getComputedStyle: () => ({ rowGap: '19px' }),
    });
    const classes = () => {
        const values = new Set();
        return { add: (x) => values.add(x), remove: (x) => values.delete(x),
            toggle: (x, yes) => yes ? values.add(x) : values.delete(x), contains: (x) => values.has(x) };
    };
    const styles = () => ({ values: {}, setProperty(k, v) { this.values[k] = v; }, removeProperty(k) { delete this.values[k]; } });
    const card = (id, height) => {
        const details = { classList: classes(), setAttribute(k, v) { this[k] = v; }, getAnimations() { return this.animations || []; }, offsetHeight: height };
        const button = () => ({ hidden: true, attrs: {}, getAttribute(k) { return this.attrs[k]; }, setAttribute(k, v) { this.attrs[k] = v; }, closest: () => element });
        const toggle = button();
        const pin = button();
        const element = { id, classList: classes(), style: styles(), top: 100, getBoundingClientRect() { return { height, top: this.top, bottom: this.top + height }; },
            querySelector: (s) => s === '[data-summary-toggle]' ? (missingToggle && id === 'autopick' ? null : toggle) : s === '[data-summary-pin]' ? pin : details };
        return { element, toggle, pin, details };
    };
    const cards = [card('odometer-control', 400), card('autopick', 300)];
    const vehicle = { getBoundingClientRect: () => ({ height: 100 }) };
    const layout = { style: styles(), contains: () => true };
    const controller = new Controller();
    controller.cardTargets = cards.map((c) => c.element);
    controller.element = { classList: classes(), children: [...controller.cardTargets, vehicle], lastElementChild: vehicle, closest: () => layout,
        addEventListener(name, fn) { elementListeners.set(name, fn); }, removeEventListener(name) { elementListeners.delete(name); } };
    controller.connect();
    return { controller, cards, window, document, listeners, viewportListeners, elementListeners, layout };
}

test('focus clearance survives resize and small scroll but releases when focus leaves the viewport', () => {
    const f = fixture(800);
    const card = f.cards[0];
    card.element.top = 12;
    card.element.getBoundingClientRect = () => ({ top: card.element.top, bottom: card.element.top + 400, height: 400, left: 0, right: 300 });
    f.controller.togglePin({ currentTarget: card.pin });
    const field = { top: 200, closest: () => null, getBoundingClientRect() { return { top: this.top, bottom: this.top + 30, left: 0, right: 100 }; } };
    f.document.activeElement = field;
    f.elementListeners.get('focusin')({ target: field });
    assert.equal(f.controller.stackTop, -212);
    f.listeners.get('resize')();
    assert.equal(f.controller.stackTop, -212);
    f.window.scrollY += 10;
    field.top -= 10;
    f.listeners.get('scroll')();
    assert.equal(f.controller.stackTop, -222);
    field.top = -40;
    f.listeners.get('scroll')();
    assert.equal(f.controller.focusClearance, null);
    assert.equal(f.controller.stackTop, 12);
    assert.equal(card.pin.getAttribute('aria-pressed'), 'true');
});

test('initial state is expanded and unpinned even at restored scroll position', () => {
    const f = fixture();
    for (const card of f.cards) {
        assert.equal(card.toggle.getAttribute('aria-expanded'), 'true');
        assert.equal(card.pin.getAttribute('aria-pressed'), 'false');
        assert.equal(card.details.inert, false);
        assert.equal(card.toggle.hidden, false);
    }
    assert.equal(f.listeners.has('scroll'), true);
    assert.equal(f.viewportListeners.has('scroll'), true);
    assert.equal(f.viewportListeners.has('resize'), true);
});

test('pin and expansion are independent and collapsed details are inert', () => {
    const f = fixture();
    f.controller.toggle({ currentTarget: f.cards[0].toggle });
    f.controller.togglePin({ currentTarget: f.cards[1].pin });
    assert.equal(f.cards[0].toggle.getAttribute('aria-expanded'), 'false');
    assert.equal(f.cards[0].details.inert, true);
    assert.equal(f.cards[0].pin.getAttribute('aria-pressed'), 'false');
    assert.equal(f.cards[1].toggle.getAttribute('aria-expanded'), 'true');
    assert.equal(f.cards[1].pin.getAttribute('aria-pressed'), 'true');
    f.controller.toggle({ currentTarget: f.cards[0].toggle });
    assert.equal(f.cards[0].details.inert, false);
});

test('tall pinned cards scroll with the page without changing their state', () => {
    const f = fixture(500);
    f.controller.togglePin({ currentTarget: f.cards[0].pin });
    f.controller.togglePin({ currentTarget: f.cards[1].pin });
    assert.equal(f.cards[0].element.classList.contains('wb-summary-card--sticky'), true);
    assert.equal(f.cards[1].element.classList.contains('wb-summary-card--sticky'), true);
    assert.equal(f.cards[1].pin.getAttribute('aria-pressed'), 'true');
    f.cards[0].element.top = 12;
    f.controller.updateSticky();
    f.window.scrollY += 100;
    f.listeners.get('scroll')();
    assert.equal(f.cards[0].element.style.values['--wb-summary-sticky-top'], '-88px');
    f.cards[0].element.top = -88;
    f.window.scrollY -= 100;
    f.listeners.get('scroll')();
    assert.equal(f.cards[0].element.style.values['--wb-summary-sticky-top'], '12px');
});

test('pinning above the sticky edge preserves position and fits use sequential offsets', () => {
    const f = fixture(1000);
    f.cards[0].element.top = -100;
    f.controller.togglePin({ currentTarget: f.cards[0].pin });
    assert.equal(f.cards[0].element.style.values['--wb-summary-sticky-top'], '-100px');
    f.window.scrollY -= 200;
    f.listeners.get('scroll')();
    assert.equal(f.cards[0].element.style.values['--wb-summary-sticky-top'], '12px');
    f.cards[0].element.top = 12;
    f.cards[1].element.top = 431;
    f.controller.togglePin({ currentTarget: f.cards[1].pin });
    assert.equal(f.cards[1].element.style.values['--wb-summary-sticky-top'], '431px');
});

test('disconnect cleans up and reconnect restores defaults', () => {
    const f = fixture();
    f.controller.toggle({ currentTarget: f.cards[0].toggle });
    f.controller.togglePin({ currentTarget: f.cards[0].pin });
    f.controller.disconnect();
    assert.equal(f.listeners.size, 0);
    assert.equal(f.viewportListeners.size, 0);
    assert.equal(f.elementListeners.size, 0);
    assert.equal(f.cards[0].toggle.hidden, true);
    assert.equal(f.cards[0].details.inert, false);
    assert.equal(f.cards[0].element.classList.contains('wb-summary-card--sticky'), false);
    f.controller.connect();
    assert.equal(f.cards[0].pin.getAttribute('aria-pressed'), 'false');
    assert.equal(f.cards[0].toggle.getAttribute('aria-expanded'), 'true');
});

test('large scroll only moves the tall stack after reaching the edge', () => {
    const f = fixture(500);
    f.cards[0].element.top = 212;
    f.cards[1].element.top = 631;
    f.controller.togglePin({ currentTarget: f.cards[0].pin });
    f.controller.togglePin({ currentTarget: f.cards[1].pin });
    f.cards[0].element.top = 12;
    f.window.scrollY += 250;
    f.listeners.get('scroll')();
    assert.equal(f.controller.stackTop, -38);
});

test('pinning an overlapping second card places it below the first', () => {
    const f = fixture();
    f.cards[0].element.top = 12;
    f.controller.togglePin({ currentTarget: f.cards[0].pin });
    f.cards[1].element.top = 100;
    f.controller.togglePin({ currentTarget: f.cards[1].pin });
    assert.equal(f.cards[1].element.style.values['--wb-summary-sticky-top'], '431px');
});

test('visual viewport scrolling updates the top edge', () => {
    const f = fixture(500);
    f.cards[0].element.top = 100;
    f.controller.togglePin({ currentTarget: f.cards[0].pin });
    f.window.visualViewport.offsetTop = 50;
    f.viewportListeners.get('scroll')();
    assert.equal(f.controller.stackTop, 62);
});

test('locked card without toggle connects, pins and disconnects', () => {
    const f = fixture(800, true);
    f.controller.togglePin({ currentTarget: f.cards[1].pin });
    assert.equal(f.cards[1].pin.getAttribute('aria-pressed'), 'true');
    assert.equal(f.cards[1].details.inert, false);
    f.controller.disconnect();
    assert.equal(f.elementListeners.size, 0);
});

test('opening waits for transition and stale completions cannot reopen collapsed details', async () => {
    const f = fixture();
    const card = f.cards[0];
    let finish;
    card.details.animations = [{ transitionProperty: 'grid-template-rows', finished: new Promise((resolve) => { finish = resolve; }) }];
    f.controller.toggle({ currentTarget: card.toggle });
    f.controller.toggle({ currentTarget: card.toggle });
    assert.equal(card.toggle.getAttribute('aria-expanded'), 'true');
    assert.equal(card.details.inert, true);
    assert.equal(card.details['aria-hidden'], 'true');
    f.controller.toggle({ currentTarget: card.toggle });
    finish();
    await Promise.resolve();
    assert.equal(card.details.inert, true);
    assert.equal(card.details['aria-hidden'], 'true');
    card.details.animations = [];
    f.controller.toggle({ currentTarget: card.toggle });
    assert.equal(card.details.inert, false);
    assert.equal(card.details['aria-hidden'], 'false');
});

test('opening becomes accessible after transition, and disconnect cancels pending completion', async () => {
    const f = fixture();
    const card = f.cards[0];
    let finish;
    card.details.animations = [{ transitionProperty: 'grid-template-rows', finished: new Promise((resolve) => { finish = resolve; }) }];
    f.controller.toggle({ currentTarget: card.toggle });
    f.controller.toggle({ currentTarget: card.toggle });
    finish();
    await Promise.resolve();
    assert.equal(card.details.inert, false);
    assert.equal(card.details['aria-hidden'], 'false');
    card.details.animations = [{ transitionProperty: 'grid-template-rows', finished: new Promise((resolve) => { finish = resolve; }) }];
    f.controller.toggle({ currentTarget: card.toggle });
    f.controller.toggle({ currentTarget: card.toggle });
    f.controller.disconnect();
    finish();
    await Promise.resolve();
    assert.equal(card.details.inert, false);
    assert.equal(card.details['aria-hidden'], 'false');
    assert.equal(card.details._summaryTransition, null);
});
