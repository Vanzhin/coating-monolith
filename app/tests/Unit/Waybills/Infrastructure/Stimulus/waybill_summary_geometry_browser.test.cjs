const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

test('synthetic summary geometry in Chrome on desktop and mobile widths', { skip: process.env.CHROME_BIN ? false : 'Set CHROME_BIN to run the browser check' }, () => {
    const css = fs.readFileSync(path.resolve('public/build/app.css'), 'utf8');
    const controller = fs.readFileSync(path.resolve('assets/controllers/waybill_summary_controller.js'), 'utf8')
        .replace("import { Controller } from '@hotwired/stimulus';", 'class Controller {}')
        .replace('export default class extends Controller', 'class SummaryController extends Controller');
    const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'waybill-summary-'));
    const file = path.join(directory, 'fixture.html');
    const card = (id, height) => `<section id="${id}" data-waybill-summary-target="card" style="height:${height}px;background:white"><button data-summary-pin aria-pressed="false">pin</button><button data-summary-toggle aria-expanded="true">toggle</button><div data-summary-details><input></div></section>`;
    fs.writeFileSync(file, `<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><style>${css}body{margin:0}.wb-top{height:60px}.wb-left{height:4000px}</style><body class="wb-module"><header class="wb-top"></header><div style="height:150px"></div><main class="wb-layout"><div class="wb-left"></div><aside class="wb-right">${card('odometer-control', 160)}${card('autopick', 140)}<div style="height:100px"></div></aside></main><pre id="result">pending</pre><script>${controller}
        const c = new SummaryController(); c.element = document.querySelector('.wb-right'); c.cardTargets = [...c.element.querySelectorAll('[data-waybill-summary-target="card"]')]; c.connect();
        const cards = c.cardTargets; const pin = i => c.togglePin({currentTarget:cards[i].querySelector('[data-summary-pin]')}); const rect = i => cards[i].getBoundingClientRect();
        const before = cards.map(x => x.getBoundingClientRect().top); pin(0); pin(1); const after = cards.map(x => x.getBoundingClientRect().top);
        window.scrollTo(0, 1000); setTimeout(() => { const stuck = cards.map(x => x.getBoundingClientRect().top); const header = document.querySelector('.wb-top').getBoundingClientRect().height; pin(1); window.scrollTo(0, 1200); setTimeout(() => { document.querySelector('#result').textContent = JSON.stringify({before,after,stuck,header,unpinned:rect(1).top,sticky:rect(0).top,scrollWidth:document.documentElement.scrollWidth,clientWidth:document.documentElement.clientWidth}); },100); },100);
    </script></body>`);
    try {
        for (const width of [390, 1440]) {
            const result = spawnSync(process.env.CHROME_BIN, ['--headless=new', '--disable-gpu', '--no-sandbox', '--no-first-run', `--user-data-dir=${path.join(directory, `profile-${width}`)}`, `--window-size=${width},900`, '--virtual-time-budget=1200', '--dump-dom', `file://${file}`], { encoding: 'utf8', timeout: 30000 });
            assert.equal(result.status, 0, result.stderr);
            const match = result.stdout.match(/<pre id="result">([^<]+)<\/pre>/);
            assert.ok(match, result.stderr);
            const geometry = JSON.parse(match[1]);
            assert.ok(geometry.before.every((value, i) => Math.abs(value - geometry.after[i]) < 1), JSON.stringify(geometry));
            assert.ok(Math.abs(geometry.stuck[0] - geometry.header - 12) < 1, JSON.stringify(geometry));
            assert.ok(Math.abs(geometry.stuck[1] - geometry.stuck[0] - 160 - 19) < 1, JSON.stringify(geometry));
            assert.ok(geometry.unpinned < geometry.sticky, JSON.stringify(geometry));
            assert.equal(geometry.scrollWidth, geometry.clientWidth);
        }
    } finally {
        fs.rmSync(directory, { recursive: true, force: true });
    }
});

test('mobile form focus and animated accessibility in Chrome', { skip: process.env.CHROME_BIN ? false : 'Set CHROME_BIN to run the browser check' }, () => {
    const css = fs.readFileSync(path.resolve('public/build/app.css'), 'utf8');
    const controller = fs.readFileSync(path.resolve('assets/controllers/waybill_summary_controller.js'), 'utf8')
        .replace("import { Controller } from '@hotwired/stimulus';", 'class Controller {}')
        .replace('export default class extends Controller', 'class SummaryController extends Controller');
    const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'waybill-summary-focus-'));
    const file = path.join(directory, 'fixture.html');
    const card = (id) => `<section id="${id}" data-waybill-summary-target="card" style="background:white"><button data-summary-pin aria-pressed="false">pin</button><button data-summary-toggle aria-expanded="true">toggle</button><div class="wb-summary-details" data-summary-details><div class="wb-summary-details-inner" style="height:130px"><input></div></div></section>`;
    fs.writeFileSync(file, `<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><style>${css}body{margin:0}.wb-top{height:60px}.wb-left{height:3000px}#field{height:30px;width:160px;align-self:start;margin-top:700px}</style><body class="wb-module"><header class="wb-top"></header><main class="wb-layout"><div class="wb-left"><input id="field"></div><aside class="wb-right">${card('odometer-control')}${card('autopick')}<div style="height:100px"></div></aside></main><pre id="result">pending</pre><script>${controller}
        const c = new SummaryController(); c.element = document.querySelector('.wb-right'); c.cardTargets = [...c.element.querySelectorAll('[data-waybill-summary-target="card"]')]; c.connect();
        const cards = c.cardTargets, toggle = cards[0].querySelector('[data-summary-toggle]'), details = cards[0].querySelector('[data-summary-details]');
        cards.forEach(card => c.togglePin({currentTarget:card.querySelector('[data-summary-pin]')}));
        const state = () => ({ inert:details.inert, hidden:details.getAttribute('aria-hidden'), expanded:toggle.getAttribute('aria-expanded') });
        c.toggle({currentTarget:toggle}); const closed = state();
        setTimeout(() => { details.getAnimations().forEach(animation => animation.finish()); c.toggle({currentTarget:toggle}); const opening = state(); details.getAnimations().forEach(animation => animation.finish()); setTimeout(() => { const opened = state();
            window.scrollTo(0, document.querySelector('#field').getBoundingClientRect().top + scrollY - 180);
            setTimeout(() => { const input = document.querySelector('#field'); input.focus({preventScroll:true});
                const snapshot = () => { const r = input.getBoundingClientRect(); return { top:r.top, bottom:r.bottom, overlaps:cards.some(card => { const b=card.getBoundingClientRect(); return r.left < b.right && r.right > b.left && r.top < b.bottom && r.bottom > b.top; }) }; };
                const focused = snapshot(); window.dispatchEvent(new Event('resize')); const resized = snapshot();
                window.scrollBy(0, 10); window.dispatchEvent(new Event('scroll')); setTimeout(() => { const scrolled = snapshot(); window.scrollBy(0, 500); window.dispatchEvent(new Event('scroll')); setTimeout(() => {
                    document.querySelector('#result').textContent = JSON.stringify({closed,opening,opened,focused,resized,scrolled,released:c.focusClearance === null,viewport:visualViewport.height, pins:cards.map(card=>card.querySelector('[data-summary-pin]').getAttribute('aria-pressed')), reduced:matchMedia('(prefers-reduced-motion: reduce)').matches});
                },100); },100);
            },100);
        },350); },350);
    </script></body>`);
    try {
        for (const reduced of [false, true]) {
            const args = ['--headless=new', '--disable-gpu', '--no-sandbox', '--no-first-run', '--run-all-compositor-stages-before-draw', `--user-data-dir=${path.join(directory, `profile-${reduced}`)}`, '--window-size=500,700', '--virtual-time-budget=1800', '--dump-dom', `file://${file}`];
            if (reduced) args.unshift('--force-prefers-reduced-motion');
            const result = spawnSync(process.env.CHROME_BIN, args, { encoding: 'utf8', timeout: 30000 });
            assert.equal(result.status, 0, result.stderr);
            const match = result.stdout.match(/<pre id="result">([^<]+)<\/pre>/);
            assert.ok(match, result.stderr);
            const value = JSON.parse(match[1]);
            assert.equal(value.reduced, reduced);
            assert.equal(value.closed.inert, true);
            assert.equal(value.closed.hidden, 'true');
            assert.equal(value.opening.inert, !reduced, JSON.stringify(value));
            assert.equal(value.opening.hidden, String(!reduced));
            assert.equal(value.opened.inert, false, JSON.stringify(value));
            assert.equal(value.opened.hidden, 'false');
            for (const stage of [value.focused, value.resized, value.scrolled]) {
                assert.equal(stage.overlaps, false, JSON.stringify(value));
                assert.ok(stage.top >= 60 && stage.bottom <= value.viewport, JSON.stringify(value));
            }
            assert.equal(value.released, true, JSON.stringify(value));
            assert.deepEqual(value.pins, ['true', 'true']);
        }
    } finally {
        fs.rmSync(directory, { recursive: true, force: true });
    }
});

test('large scroll, overlapping pin and keyboard focus on a short viewport', { skip: process.env.CHROME_BIN ? false : 'Set CHROME_BIN to run the browser check' }, () => {
    const css = fs.readFileSync(path.resolve('public/build/app.css'), 'utf8');
    const controller = fs.readFileSync(path.resolve('assets/controllers/waybill_summary_controller.js'), 'utf8')
        .replace("import { Controller } from '@hotwired/stimulus';", 'class Controller {}')
        .replace('export default class extends Controller', 'class SummaryController extends Controller');
    const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'waybill-summary-short-'));
    const file = path.join(directory, 'fixture.html');
    const card = (id) => `<section id="${id}" data-waybill-summary-target="card" style="height:350px;background:white"><button data-summary-pin aria-pressed="false">pin</button><button data-summary-toggle aria-expanded="true">toggle</button><div data-summary-details><input style="margin-top:240px"></div></section>`;
    fs.writeFileSync(file, `<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><style>${css}body{margin:0}.wb-top{height:60px}.wb-left{height:4000px}</style><body class="wb-module"><header class="wb-top"></header><div style="height:150px"></div><main class="wb-layout"><div class="wb-left"></div><aside class="wb-right">${card('odometer-control')}${card('autopick')}<div style="height:100px"></div></aside></main><pre id="result">pending</pre><script>${controller}
        const c = new SummaryController(); c.element = document.querySelector('.wb-right'); c.cardTargets = [...c.element.querySelectorAll('[data-waybill-summary-target="card"]')]; c.connect();
        const cards = c.cardTargets, pin = i => c.togglePin({currentTarget:cards[i].querySelector('[data-summary-pin]')}), rect = i => cards[i].getBoundingClientRect();
        pin(0); pin(1); const initial = rect(0).top, edge = document.querySelector('.wb-top').getBoundingClientRect().bottom + 12;
        window.scrollTo(0, 250); setTimeout(() => { const large = rect(0).top, gap = rect(1).top - rect(0).bottom; pin(1); window.scrollTo(0, 500); setTimeout(() => { const overlap = rect(1).top < rect(0).bottom; pin(1); const afterGap = rect(1).top - rect(0).bottom; const input = cards[1].querySelector('input'); input.focus({preventScroll:true}); const focus = input.getBoundingClientRect(); document.querySelector('#result').textContent = JSON.stringify({initial,edge,large,gap,overlap,afterGap,focusTop:focus.top,focusBottom:focus.bottom,viewport:visualViewport.height,stackTop:c.stackTop}); }, 100); }, 100);
    </script></body>`);
    try {
        const result = spawnSync(process.env.CHROME_BIN, ['--headless=new', '--disable-gpu', '--no-sandbox', '--no-first-run', `--user-data-dir=${path.join(directory, 'profile')}`, '--window-size=1440,600', '--virtual-time-budget=1200', '--dump-dom', `file://${file}`], { encoding: 'utf8', timeout: 30000 });
        assert.equal(result.status, 0, result.stderr);
        const match = result.stdout.match(/<pre id="result">([^<]+)<\/pre>/);
        assert.ok(match, result.stderr);
        const geometry = JSON.parse(match[1]);
        assert.ok(Math.abs(geometry.large - (geometry.edge - Math.max(0, 250 - (geometry.initial - geometry.edge)))) < 2, JSON.stringify(geometry));
        assert.ok(geometry.gap >= 18, JSON.stringify(geometry));
        assert.equal(geometry.overlap, true, JSON.stringify(geometry));
        assert.ok(geometry.afterGap >= 18, JSON.stringify(geometry));
        assert.ok(geometry.focusTop >= geometry.edge - 1 && geometry.focusBottom <= geometry.viewport - 11, JSON.stringify(geometry));
    } finally {
        fs.rmSync(directory, { recursive: true, force: true });
    }
});
