const { test } = require('node:test');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { pathToFileURL } = require('node:url');

test('выбор точки запускает расчёт, показывает варианты и обновляет поле', { skip: !process.env.CHROME_BIN }, () => {
    const dir = fs.mkdtempSync(path.join(process.env.TMPDIR || os.tmpdir(), 'waybill-distance-'));
    try {
        const controller = fs.readFileSync('assets/controllers/waybill_route_distance_controller.js', 'utf8')
            .replace("import { Controller } from '@hotwired/stimulus';", '')
            .replace('export default class extends Controller', 'class DistanceController extends Stimulus.Controller');
        const stimulus = pathToFileURL(path.resolve('node_modules/@hotwired/stimulus/dist/stimulus.umd.js')).href;
        const html = `<!doctype html><html><body>
            <form data-controller="waybill-form waybill-route-distance" data-waybill-route-distance-url-value="/cabinet/route/build"
              data-action="waybill:trips-changed->waybill-route-distance#tripsChanged typeahead:selected->waybill-route-distance#locationSelected change->waybill-route-distance#locationChanged input->waybill-route-distance#distanceChanged">
              <div data-waybill-form-target="tripRow">
                <input name="trips[0][origin]" value="manual"><input name="trips[0][distance]" value="">
                <input name="trips[0][latitude]" value="55.4"><input name="trips[0][longitude]" value="65.3"><input id="search">
                <div data-role="route-distance-hint" hidden></div><div data-role="route-distance-options" hidden></div>
                <button type="button" data-role="route-distance-retry" data-action="click->waybill-route-distance#recalculate" hidden></button>
                <template data-role="route-distance-option"><button type="button" data-action="click->waybill-route-distance#choose"></button></template>
              </div>
            </form><script src="${stimulus}"></script><script>
              ${controller}
              class FormController extends Stimulus.Controller {
                get initialLocationValue() { return {latitude: '56.8', longitude: '60.6'}; }
                tripRows() { return Array.from(this.element.querySelectorAll('[data-waybill-form-target~="tripRow"]')); }
                input(row, field) { return row.querySelector('[name$="[' + field + ']"]'); }
                destination(row) { return {latitude: this.input(row, 'latitude').value, longitude: this.input(row, 'longitude').value}; }
              }
              window.fetch = async (url, options) => {
                window.sent = JSON.parse(options.body);
                return {ok: true, json: async () => ({data: {routes: [{distanceMeters: 371130}, {distanceMeters: 378798}]}})};
              };
              const app = Stimulus.Application.start();
              app.register('waybill-form', FormController);
              app.register('waybill-route-distance', DistanceController);
              setTimeout(() => {
                document.querySelector('#search').dispatchEvent(new CustomEvent('typeahead:selected', {bubbles: true}));
                setTimeout(() => {
                  const buttons = document.querySelectorAll('[data-role="route-distance-options"] button');
                  const initial = document.querySelector('[name$="[distance]"]').value;
                  buttons[1].click();
                  const output = document.createElement('pre'); output.id = 'result';
                  output.textContent = JSON.stringify({initial, chosen: document.querySelector('[name$="[distance]"]').value, options: Array.from(buttons, b => b.textContent), sent: window.sent});
                  document.body.append(output);
                }, 100);
              }, 100);
            </script></body></html>`;
        const file = path.join(dir, 'test.html');
        fs.writeFileSync(file, html);
        const output = execFileSync(process.env.CHROME_BIN, ['--headless=new', '--disable-gpu', '--no-sandbox', '--disable-background-networking', '--virtual-time-budget=3000', `--user-data-dir=${path.join(dir, 'profile')}`, '--dump-dom', pathToFileURL(file).href], { encoding: 'utf8', timeout: 30000, stdio: ['ignore', 'pipe', 'ignore'] });
        const match = output.match(/<pre id="result">([^<]+)<\/pre>/);
        assert.ok(match, output.slice(-2000));
        const result = JSON.parse(match[1]);
        assert.equal(result.initial, '371');
        assert.equal(result.chosen, '379');
        assert.deepEqual(result.options, ['371 км', '379 км']);
        assert.equal(result.sent.points[0].latitude, 56.8);
        assert.equal(result.sent.points[1].longitude, 65.3);
    } finally {
        fs.rmSync(dir, { recursive: true, force: true });
    }
});
