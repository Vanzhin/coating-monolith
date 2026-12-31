const { test } = require('node:test');
const assert = require('node:assert/strict');
const { execFileSync, spawn } = require('node:child_process');
const fs = require('node:fs');
const http = require('node:http');
const os = require('node:os');
const path = require('node:path');

const chrome = process.env.CHROME_BIN;
const delay = ms => new Promise(resolve => setTimeout(resolve, ms));
const fixture = path.resolve('tests/Unit/Waybills/Infrastructure/location_form_render_fixture.php');

function render(kind, data = {}, result = {}) {
    return execFileSync('php', ['-r', `require $argv[1]; echo renderLocationFormFixture($argv[2], $argv[2] === 'review', json_decode($argv[3], true), json_decode($argv[4], true));`, fixture, kind, JSON.stringify(data), JSON.stringify(result)], { encoding: 'utf8' });
}

function scripts() {
    const read = file => fs.readFileSync(file, 'utf8');
    const controller = (file, name) => read(`assets/controllers/${file}_controller.js`)
        .replace(/^import .*;$/gm, '')
        .replace('export default class extends Controller', `class ${name} extends Stimulus.Controller`);
    return `<script>window.testErrors = []; window.addEventListener('error', e => testErrors.push(e.message));</script><script>${read('node_modules/@hotwired/stimulus/dist/stimulus.umd.js')}</script><script>
        ${read('assets/location_address.js').replaceAll('export ', '')}
        function updateLocationCard() {}
        ${controller('location_fields', 'LocationFieldsController')}
        ${controller('typeahead', 'TypeaheadController')}
        window.Stimulus = Stimulus.Application.start();
        Stimulus.register('location-fields', LocationFieldsController);
        Stimulus.register('typeahead', TypeaheadController);
        window.queries = [];
        window.signals = [];
        window.pending = [];
        window.answer = [];
        window.fetch = (url, options = {}) => {
            if (options.method !== 'POST') return Promise.resolve({ok: true, json: async () => ({items: []})});
            window.queries.push({url, body: JSON.parse(options.body)});
            window.signals.push(options.signal);
            if (window.deferAnswer) return new Promise(resolve => window.pending.push(resolve));
            return new Promise(resolve => setTimeout(() => resolve({ok: true, json: async () => ({items: window.answer})}), 10));
        };
        window.resolveAddress = items => window.pending.shift()({ok: true, json: async () => ({items})});
        </script>`;
}

async function startChrome() {
    const dir = fs.mkdtempSync(path.join(process.env.TMPDIR || os.tmpdir(), 'location-submit-chrome-'));
    const child = spawn(chrome, ['--headless=new', '--disable-gpu', '--no-sandbox', '--disable-background-networking', '--remote-debugging-port=0', `--user-data-dir=${dir}`, 'about:blank'], { stdio: 'ignore' });
    let startupError;
    child.on('error', error => { startupError = error; });
    const cleanup = async () => {
        if (child.pid && child.exitCode === null && child.signalCode === null) {
            const exited = new Promise(resolve => child.once('exit', resolve));
            child.kill();
            await exited;
        }
        await delay(300);
        fs.rmSync(dir, { recursive: true, force: true, maxRetries: 10, retryDelay: 100 });
    };
    try {
        let port;
        for (let n = 0; n < 100; n++) {
            if (startupError) throw startupError;
            if (fs.existsSync(path.join(dir, 'DevToolsActivePort'))) {
                port = fs.readFileSync(path.join(dir, 'DevToolsActivePort'), 'utf8').split('\n')[0];
                break;
            }
            await delay(50);
        }
        assert.ok(port, 'Chrome DevTools did not start');
        const targets = await (await fetch(`http://127.0.0.1:${port}/json/list`)).json();
        const ws = new WebSocket(targets.find(target => target.type === 'page').webSocketDebuggerUrl);
        await new Promise((resolve, reject) => { ws.onopen = resolve; ws.onerror = reject; });
        let next = 0;
        const pending = new Map();
        ws.onmessage = event => {
            const message = JSON.parse(event.data);
            if (!pending.has(message.id)) return;
            const { resolve, reject } = pending.get(message.id);
            pending.delete(message.id);
            message.error ? reject(new Error(message.error.message)) : resolve(message.result);
        };
        const command = (method, params = {}) => new Promise((resolve, reject) => {
            const id = ++next;
            pending.set(id, { resolve, reject });
            ws.send(JSON.stringify({ id, method, params }));
        });
        await command('Page.enable');
        await command('Runtime.enable');
        const evaluate = async expression => {
            const result = await command('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });
            if (result.exceptionDetails) throw new Error(result.exceptionDetails.exception?.description || result.exceptionDetails.text);
            return result.result.value;
        };
        return { command, evaluate, close: async () => {
            ws.close();
            await cleanup();
        } };
    } catch (error) {
        await cleanup();
        throw error;
    }
}

test('реальные формы Twig отправляют координаты одним нативным POST и защищены от гонок', { skip: !chrome, timeout: 90000 }, async t => {
    const coords = { latitude: '55.1', longitude: '73.2' };
    const pages = {
        base: render('base'), edit: render('edit'),
        'review-match': render('review', coords),
        'review-merged-enterprise': render('review', coords, { enterprise: 'Актуальный склад' }),
        'review-address': render('review', coords, { house: '2' }),
        'review-coordinates': render('review', coords, { latitude: '55.3' }),
        'review-missing': render('review'),
        'review-invalid': render('review', { latitude: '999', longitude: '73.2' }),
        'review-ascii': render('review', { ...coords, city: '  Омск  ', street: '  Лесная   Полевая  ' }, { city: 'Омск', street: 'Лесная Полевая' }),
        'review-nbsp': render('review', { ...coords, street: 'Лесная\u00a0Полевая' }, { street: 'Лесная Полевая' }),
        'review-nfkc': render('review', { ...coords, house: '１' }, { house: '1' }),
    };
    const posts = [];
    const server = http.createServer((req, res) => {
        if (req.method === 'POST') {
            let body = '';
            req.on('data', chunk => { body += chunk; });
            req.on('end', () => { posts.push({ url: req.url, body: Object.fromEntries(new URLSearchParams(body)) }); res.end('<!doctype html>saved'); });
            return;
        }
        const kind = req.url.slice(1).split('?')[0];
        if (!pages[kind]) { res.writeHead(404); res.end(); return; }
        res.setHeader('Content-Type', 'text/html; charset=utf-8');
        res.end(pages[kind].replace('</body>', () => `${scripts()}</body>`));
    });
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    const origin = `http://127.0.0.1:${server.address().port}`;
    const browser = await startChrome().catch(async error => {
        server.closeAllConnections();
        await new Promise(resolve => server.close(resolve));
        throw error;
    });
    const { command, evaluate } = browser;
    const open = async (kind, noJs = false) => {
        posts.length = 0;
        await command('Emulation.setScriptExecutionDisabled', { value: noJs });
        await command('Page.navigate', { url: `${origin}/${kind}` });
        for (let i = 0; i < 100; i++) {
            await delay(30);
            const ready = await command('Runtime.evaluate', { expression: 'document.readyState', returnByValue: true });
            if (ready.result.value === 'complete') break;
        }
        if (!noJs) {
            await evaluate(`new Promise(resolve => setTimeout(resolve, 100))`);
            const selector = kind === 'base' ? 'form[data-location-fields-skip-selected-coordinates-value]' : kind.startsWith('review-') ? '#location-conflict-confirm' : '#location-page-form';
            await evaluate(`(() => { const f = document.querySelector(${JSON.stringify(selector)}); f.id = 'test-form'; const frame = document.createElement('iframe'); frame.name = 'post-frame'; document.body.append(frame); f.target = 'post-frame'; f.action = '/submit'; const b = f.querySelector('button[type=submit]'); b.name = 'saveChoice'; b.value = 'chosen'; window.form = f; window.field = name => f.querySelector('[data-location-fields-target="' + name + '"]'); })()`);
            assert.deepEqual(await evaluate(`({errors: window.testErrors, ready: !!window.queries, controller: !!window.Stimulus?.getControllerForElementAndIdentifier(window.form, 'location-fields')})`), { errors: [], ready: true, controller: true });
        }
    };
    const wait = async () => delay(180);
    const click = async selector => {
        const { root } = await command('DOM.getDocument');
        const { nodeId } = await command('DOM.querySelector', { nodeId: root.nodeId, selector });
        assert.notEqual(nodeId, 0, `Не найден элемент ${selector}`);
        await command('DOM.scrollIntoViewIfNeeded', { nodeId });
        const { model } = await command('DOM.getBoxModel', { nodeId });
        const x = (model.content[0] + model.content[2]) / 2, y = (model.content[1] + model.content[5]) / 2;
        await command('Input.dispatchMouseEvent', { type: 'mousePressed', x, y, button: 'left', clickCount: 1 });
        await command('Input.dispatchMouseEvent', { type: 'mouseReleased', x, y, button: 'left', clickCount: 1 });
    };
    const enterManualCoordinates = async () => {
        await evaluate(`window.coordinateInputsTrusted = []; for (const name of ['latitude', 'longitude']) field(name).addEventListener('input', e => coordinateInputsTrusted.push(e.isTrusted));`);
        await click('#test-form [data-location-fields-target="coordinatesDetails"] summary');
        for (const [name, value] of [['latitude', '55.1'], ['longitude', '73.2']]) {
            await click(`#test-form [data-location-fields-target="${name}"]`);
            await command('Input.insertText', { text: value });
        }
        assert.deepEqual(await evaluate(`[field('latitude').value, field('longitude').value, ...coordinateInputsTrusted]`), ['55.1', '73.2', true, true]);
    };
    const candidate = { country: 'Россия', cityType: 'city', city: 'Омск', streetType: 'street', street: 'Лесная', house: '1', latitude: '55.1', longitude: '73.2' };
    try {
        for (const kind of ['base', 'edit']) {
            const prefix = kind === 'base' ? 'base' : 'location';
            await t.test(`${kind}: найденные координаты, submitter и один POST`, async () => {
                await open(kind);
                await evaluate(`window.answer = [${JSON.stringify(candidate)}]; form.requestSubmit(form.querySelector('button[type=submit]'));`);
                await wait();
                assert.equal((await evaluate('queries.length')), 1);
                assert.equal(posts.length, 1);
                assert.equal(posts[0].body[`${prefix}[latitude]`], '55.1');
                assert.equal(posts[0].body[`${prefix}[longitude]`], '73.2');
                assert.equal(posts[0].body.saveChoice, 'chosen');
            });
            await t.test(`${kind}: ручные координаты без запроса`, async () => {
                await open(kind);
                await evaluate(`field('latitude').value = '55.9'; field('longitude').value = '73.7'; form.requestSubmit();`);
                await wait();
                assert.equal(await evaluate('queries.length'), 0);
                assert.equal(posts.length, 1);
                assert.equal(posts[0].body[`${prefix}[latitude]`], '55.9');
                assert.equal(posts[0].body[`${prefix}[longitude]`], '73.7');
            });
            await t.test(`${kind}: изменение формы до отложенной отправки отменяет сохранение`, async () => {
                await open(kind);
                await evaluate(`field('latitude').value = '55.9'; field('longitude').value = '73.7'; form.requestSubmit(); queueMicrotask(() => { field('house').value = '2'; });`);
                await wait();
                assert.equal(await evaluate(`field('house').value`), '2');
                assert.equal(posts.length, 0);
            });
            for (const [label, items] of [['отсутствие', []], ['неоднозначность', [candidate, { ...candidate, latitude: '55.2' }]]]) {
                await t.test(`${kind}: ${label} координат показывает ошибку и блокирует POST`, async () => {
                    await open(kind);
                    await evaluate(`window.answer = ${JSON.stringify(items)}; form.requestSubmit();`);
                    await wait();
                    assert.equal(posts.length, 0);
                    assert.equal(await evaluate(`!field('coordinatesError').hidden && !!field('coordinatesError').textContent.trim() && field('coordinatesDetails').open`), true);
                });
            }
            await t.test(`${kind}: двойной submit и устаревший ответ после изменения адреса`, async () => {
                await open(kind);
                await evaluate(`window.deferAnswer = true; form.requestSubmit(); form.requestSubmit();`);
                assert.equal(await evaluate('queries.length'), 1);
                await evaluate(`field('house').value = '2'; field('house').dispatchEvent(new Event('input', {bubbles:true})); resolveAddress([${JSON.stringify(candidate)}]);`);
                await wait();
                assert.equal(posts.length, 0);
                assert.equal(await evaluate(`field('latitude').value`), '');
                await evaluate(`window.deferAnswer = false; window.answer = [${JSON.stringify({ ...candidate, house: '2' })}]; form.requestSubmit();`);
                await wait();
                assert.equal(posts.length, 1);
                assert.equal(posts[0].body[`${prefix}[house]`], '2');
            });
            await t.test(`${kind}: зависший поиск не мешает ручным координатам и его поздний ответ не применяется`, async () => {
                await open(kind);
                await evaluate(`window.deferAnswer = true; form.requestSubmit(); form.requestSubmit();`);
                assert.equal(await evaluate('queries.length'), 1);
                await evaluate(`field('latitude').value = '56.4'; field('latitude').dispatchEvent(new Event('input', {bubbles:true})); field('longitude').value = '74.6'; field('longitude').dispatchEvent(new Event('input', {bubbles:true})); form.requestSubmit();`);
                assert.equal(await evaluate('signals[0]?.aborted'), true, 'зависший запрос должен быть отменён');
                await wait();
                assert.equal(posts.length, 1, 'повторная отправка не должна ждать старый запрос');
                assert.equal(posts[0].body[`${prefix}[latitude]`], '56.4');
                assert.equal(posts[0].body[`${prefix}[longitude]`], '74.6');
                await evaluate(`resolveAddress([${JSON.stringify(candidate)}])`);
                await wait();
                assert.equal(posts.length, 1);
                assert.deepEqual(await evaluate(`[field('latitude').value, field('longitude').value]`), ['56.4', '74.6']);
            });
            await t.test(`${kind}: изменение предприятия отменяет зависший поиск, не очищая координаты`, async () => {
                await open(kind);
                await evaluate(`window.deferAnswer = true; form.requestSubmit();`);
                assert.equal(await evaluate('queries.length'), 1);
                await evaluate(`field('enterprise').value = 'Склад'; field('enterprise').dispatchEvent(new Event('input', {bubbles:true}));`);
                assert.equal(await evaluate('signals[0]?.aborted'), true);
                await evaluate(`window.deferAnswer = false; window.answer = [${JSON.stringify(candidate)}]; form.requestSubmit();`);
                await wait();
                assert.equal(posts.length, 1);
                assert.equal(posts[0].body[`${prefix}[enterprise]`], 'Склад');
                assert.equal(posts[0].body[`${prefix}[latitude]`], '55.1');
                await evaluate(`resolveAddress([${JSON.stringify({ ...candidate, latitude: '57.8' })}])`);
                await wait();
                assert.equal(posts.length, 1);
                assert.equal(await evaluate(`field('latitude').value`), '55.1');
                await evaluate(`field('enterprise').value = 'Другой склад'; field('enterprise').dispatchEvent(new Event('change', {bubbles:true}));`);
                assert.deepEqual(await evaluate(`[field('latitude').value, field('longitude').value]`), ['55.1', '73.2']);
            });
            for (const manual of [false, true]) await t.test(`${kind}: Enter сохраняет submitter (${manual ? 'ручные' : 'найденные'} координаты)`, async () => {
                await open(kind);
                await command('Page.bringToFront');
                await evaluate(`window.answer = [${JSON.stringify(candidate)}]; window.enterTrusted = false; window.submits = []; form.addEventListener('submit', e => submits.push({trusted: e.isTrusted, submitter: e.submitter?.value}), true); field('house').addEventListener('keydown', e => { if (e.key === 'Enter') window.enterTrusted = e.isTrusted; });`);
                if (manual) await enterManualCoordinates();
                await click('#test-form [data-location-fields-target="house"]');
                assert.equal(await evaluate(`document.activeElement === field('house')`), true, 'поле дома должно получить фокус');
                await command('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Enter', code: 'Enter', text: '\r', unmodifiedText: '\r', windowsVirtualKeyCode: 13, nativeVirtualKeyCode: 13 });
                await command('Input.dispatchKeyEvent', { type: 'keyUp', key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13, nativeVirtualKeyCode: 13 });
                await wait();
                assert.equal(await evaluate('enterTrusted'), true, 'Chrome должен получить реальное клавиатурное событие');
                assert.deepEqual(await evaluate('submits[0]'), { trusted: true, submitter: 'chosen' });
                assert.equal(posts.length, 1);
                assert.equal(posts[0].body.saveChoice, 'chosen');
            });
            await t.test(`${kind}: реальное нажатие кнопки при ручных координатах отправляет форму`, async () => {
                await open(kind);
                await enterManualCoordinates();
                await evaluate(`window.clickTrusted = false; window.submitTrusted = false; form.querySelector('button[type=submit]').addEventListener('click', e => clickTrusted = e.isTrusted); form.addEventListener('submit', e => submitTrusted = e.isTrusted, true);`);
                await click('#test-form button[type=submit]');
                await wait();
                assert.deepEqual(await evaluate('[clickTrusted, submitTrusted]'), [true, true]);
                assert.equal(posts.length, 1);
                assert.equal(posts[0].body.saveChoice, 'chosen');
            });
            await t.test(`${kind}: без JavaScript остаётся обычный POST`, async () => {
                await open(kind, true);
                const { root } = await command('DOM.getDocument');
                const { nodeId } = await command('DOM.querySelector', { nodeId: root.nodeId, selector: kind === 'base' ? 'form[data-location-fields-skip-selected-coordinates-value] button[type=submit]' : '#location-page-form button[type=submit]' });
                await command('DOM.scrollIntoViewIfNeeded', { nodeId });
                const { model } = await command('DOM.getBoxModel', { nodeId });
                const x = (model.content[0] + model.content[2]) / 2, y = (model.content[1] + model.content[5]) / 2;
                await command('Input.dispatchMouseEvent', { type: 'mousePressed', x, y, button: 'left', clickCount: 1 });
                await command('Input.dispatchMouseEvent', { type: 'mouseReleased', x, y, button: 'left', clickCount: 1 });
                await wait();
                assert.equal(posts.length, 1);
                assert.equal(posts[0].body[`${prefix}[city]`], 'Омск');
            });
        }
        await t.test('база: выбранный сохранённый id не запускает поиск координат', async () => {
            await open('base');
            await evaluate(`field('locationId').value = 'saved-id'; field('locationId').dispatchEvent(new Event('change', {bubbles:true})); form.requestSubmit();`);
            await wait();
            assert.equal(await evaluate('queries.length'), 0);
            assert.equal(posts.length, 1);
            assert.equal(posts[0].body['base[id]'], 'saved-id');
        });
        await t.test('база: выбор сохранённого адреса отменяет зависший поиск', async () => {
            await open('base');
            await evaluate(`window.deferAnswer = true; form.requestSubmit();`);
            await evaluate(`Stimulus.getControllerForElementAndIdentifier(field('searchInput'), 'typeahead')._choose(${JSON.stringify({ ...candidate, id: 'saved-id', title: 'Сохранённый адрес' })});`);
            assert.equal(await evaluate('signals[0]?.aborted'), true);
            await evaluate(`form.requestSubmit();`);
            await wait();
            assert.equal(posts.length, 1);
            assert.equal(posts[0].body['base[id]'], 'saved-id');
            await evaluate(`resolveAddress([${JSON.stringify({ ...candidate, latitude: '57.8' })}])`);
            await wait();
            assert.equal(posts.length, 1);
            assert.equal(await evaluate(`field('latitude').value`), '55.1');
        });
        await t.test('база: незавершённый typeahead блокирует отправку до поиска координат', async () => {
            await open('base');
            await evaluate(`field('searchInput').value = 'Незавершённый поиск'; field('searchInput').dispatchEvent(new Event('input', {bubbles:true})); form.requestSubmit();`);
            await wait();
            assert.equal(posts.length, 0);
            assert.equal(await evaluate('queries.length'), 0);
            assert.equal(await evaluate(`!document.querySelector('.text-warning').classList.contains('d-none')`), true);
        });
        await t.test('конфликт: совпадающий проверенный результат разрешён', async () => {
            await open('review-match');
            assert.deepEqual(await evaluate(`({disabled: field('reviewSubmit').disabled, warning: field('reviewWarning').hidden})`), { disabled: false, warning: true });
            await evaluate(`form.requestSubmit(form.querySelector('button[type=submit]'))`);
            await wait();
            assert.equal(posts.length, 1);
            assert.equal(posts[0].body.action, 'confirm');
            assert.equal(posts[0].body.reviewToken, 'review');
        });
        await t.test('конфликт: сервер вправе объединить предприятие при неизменном проверенном адресе', async () => {
            await open('review-merged-enterprise');
            assert.equal(await evaluate(`field('reviewSubmit').disabled`), false);
            await evaluate(`form.requestSubmit()`);
            await wait();
            assert.equal(posts.length, 1);
            assert.equal(posts[0].body.action, 'confirm');
        });
        await t.test('конфликт: безопасные ASCII-пробелы соответствуют преобразованию домена', async () => {
            await open('review-ascii');
            assert.equal(await evaluate(`field('reviewSubmit').disabled`), false);
            await evaluate(`form.requestSubmit()`);
            await wait();
            assert.equal(posts.length, 1);
        });
        await t.test('конфликт: неразрывный пробел улицы нормализуется доменом', async () => {
            await open('review-nbsp');
            assert.equal(await evaluate(`field('reviewSubmit').disabled`), false);
            await evaluate(`form.requestSubmit()`);
            await wait();
            assert.equal(posts.length, 1);
        });
        await t.test('конфликт: проверка повторяется при отправке, если скрытое поле изменилось', async () => {
            await open('review-match');
            await evaluate(`form.elements.namedItem('location[house]').value = '2'; form.requestSubmit();`);
            await wait();
            assert.equal(posts.length, 0);
            assert.equal(await evaluate(`field('reviewSubmit').disabled && !field('reviewWarning').hidden`), true);
        });
        for (const [name, value, event] of [['house', '2', 'input'], ['latitude', '56', 'input'], ['enterprise', 'Склад', 'input'], ['cityType', 'selo', 'change']]) {
            await t.test(`конфликт: изменение ${name} в основной форме сразу блокирует подтверждение`, async () => {
                await open('review-match');
                await evaluate(`(() => { const input = document.querySelector('#location-page-form [name="location[${name}]"]'); input.value = ${JSON.stringify(value)}; input.dispatchEvent(new Event('${event}', {bubbles:true})); })()`);
                assert.deepEqual(await evaluate(`({disabled: field('reviewSubmit').disabled, hidden: field('reviewWarning').hidden})`), { disabled: true, hidden: false });
                await evaluate(`form.requestSubmit()`);
                await wait();
                assert.equal(posts.length, 0);
            });
        }
        await t.test('конфликт: возврат предприятия к проверенному значению разрешает подтверждение', async () => {
            await open('review-match');
            assert.deepEqual(await evaluate(`(() => { const input = document.querySelector('#location-page-form [name="location[enterprise]"]'); input.value = 'Склад'; input.dispatchEvent(new Event('input', {bubbles:true})); const disabled = field('reviewSubmit').disabled; input.value = ''; input.dispatchEvent(new Event('input', {bubbles:true})); return [disabled, field('reviewSubmit').disabled, field('reviewWarning').hidden]; })()`), [true, false, true]);
        });
        for (const kind of ['review-address', 'review-coordinates', 'review-missing', 'review-invalid', 'review-nfkc']) {
            await t.test(`${kind}: неподходящий результат блокируется и предлагает открыть адрес заново`, async () => {
                await open(kind);
                const state = await evaluate(`({disabled: field('reviewSubmit').disabled, hidden: field('reviewWarning').hidden, text: field('reviewWarning').textContent.trim()})`);
                assert.equal(state.disabled, true);
                assert.equal(state.hidden, false);
                assert.match(state.text, /откр/i);
                await evaluate(`form.requestSubmit()`);
                await wait();
                assert.equal(posts.length, 0);
            });
        }
        await t.test('конфликт без JavaScript сохраняет обычный POST', async () => {
            await open('review-address', true);
            const { root } = await command('DOM.getDocument');
            const { nodeId } = await command('DOM.querySelector', { nodeId: root.nodeId, selector: '#location-conflict-confirm button[type=submit]' });
            await command('DOM.scrollIntoViewIfNeeded', { nodeId });
            const { model } = await command('DOM.getBoxModel', { nodeId });
            const x = (model.content[0] + model.content[2]) / 2, y = (model.content[1] + model.content[5]) / 2;
            await command('Input.dispatchMouseEvent', { type: 'mousePressed', x, y, button: 'left', clickCount: 1 });
            await command('Input.dispatchMouseEvent', { type: 'mouseReleased', x, y, button: 'left', clickCount: 1 });
            await wait();
            assert.equal(posts.length, 1);
            assert.equal(posts[0].body.action, 'confirm');
        });
    } finally {
        try {
            await browser.close();
        } finally {
            server.closeAllConnections();
            await new Promise(resolve => server.close(resolve));
        }
    }
});
