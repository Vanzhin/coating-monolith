const { test } = require('node:test');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { pathToFileURL } = require('node:url');

test('поездка показывает серверный адрес, сохраняет поиск и раскрывает ручной адрес', { skip: !process.env.CHROME_BIN }, () => {
    const dir = fs.mkdtempSync(path.join(process.env.TMPDIR || os.tmpdir(), 'waybill-address-'));
    try {
        const asset = file => fs.readFileSync(file, 'utf8');
        const card = asset('assets/location_card.js').replaceAll('export ', '');
        const address = asset('assets/location_address.js').replaceAll('export ', '');
        const fields = asset('assets/controllers/location_fields_controller.js')
            .replace(/^import .*;$/gm, '')
            .replace('export default class extends Controller', 'class LocationFieldsController extends Stimulus.Controller');
        const form = asset('assets/controllers/waybill_form_controller.js')
            .replace(/^import .*;$/gm, '')
            .replace('export default class WaybillFormController extends Controller', 'class WaybillFormController extends Stimulus.Controller');
        const stimulus = pathToFileURL(path.resolve('node_modules/@hotwired/stimulus/dist/stimulus.umd.js')).href;
        const html = `<!doctype html><html><body>
          <form data-controller="waybill-form" data-waybill-form-initial-location-value='{"address":"Серверная база"}'>
            <div data-waybill-form-target="tripRows">
              <div id="first" data-waybill-form-target="tripRow" data-trip-location-id="point" data-trip-address="Россия, г. Омск, ул. Мира, д. 1">
                <span data-role="departure"></span><span data-role="destination"></span><span data-role="trip-date"></span><span data-role="trip-distance"></span>
                <input name="trips[0][date]" value="2026-11-01"><input name="trips[0][distance]" value="10">
                <div data-controller="location-fields" data-location-fields-card-value="true" data-action="typeahead:selected->location-fields#select input->location-fields#refresh change->location-fields#refresh change->waybill-form#refreshTripLocations">
                  <input data-location-fields-target="locationId" name="trips[0][locationId]" value="point"><input data-location-fields-target="linked" name="trips[0][linked]" value="1">
                  <details data-location-fields-target="fallbackDetails"><input data-location-fields-target="searchInput" value="Незавершённый поиск">
                    <details data-location-fields-target="manualDetails">
                    __FIELDS__
                    </details></details>
                </div>
              </div>
              <div id="second" data-waybill-form-target="tripRow" data-trip-location-id="" data-trip-address=""><span data-role="departure"></span><span data-role="destination"></span><span data-role="trip-date"></span><span data-role="trip-distance"></span><input name="trips[1][date]" value=""><input name="trips[1][distance]" value=""></div>
            </div>
          </form><script src="${stimulus}"></script><script>
            ${card}\n${address}\nfunction showToast() {}\n${fields}\n${form}
            WaybillFormController.prototype.connect = function () { this.refreshTrips(false); };
            WaybillFormController.prototype.renderTimeline = function () {};
            window.Stimulus = Stimulus.Application.start();
            Stimulus.register('waybill-form', WaybillFormController);
            Stimulus.register('location-fields', LocationFieldsController);
            setTimeout(() => {
              const first = document.querySelector('#first');
              const second = document.querySelector('#second');
              const host = first.querySelector('[data-controller="location-fields"]');
              const city = host.querySelector('[data-location-fields-target="city"]');
              const search = host.querySelector('[data-location-fields-target="searchInput"]');
              const firstAddress = first.querySelector('[data-role="destination"]').textContent;
              const departureBefore = second.querySelector('[data-role="departure"]').textContent;
              city.value = 'Ручной город'; city.dispatchEvent(new Event('input', { bubbles: true }));
              const manual = { address: first.querySelector('[data-role="destination"]').textContent, departure: second.querySelector('[data-role="departure"]').textContent, search: search.value, city: city.value };
              host.dispatchEvent(new CustomEvent('typeahead:selected', { bubbles: true, detail: { source: 'dadata', city: 'Томск', street: 'Ленина' } }));
              const fallback = host.querySelector('[data-location-fields-target="fallbackDetails"]');
              const details = host.querySelector('[data-location-fields-target="manualDetails"]');
              const result = { firstAddress, departureBefore, manual, candidate: { hidden: fallback.hidden, fallbackOpen: fallback.open, manualOpen: details.open, city: city.value, search: search.value, address: first.querySelector('[data-role="destination"]').textContent } };
              const out = document.createElement('pre'); out.id = 'result'; out.textContent = JSON.stringify(result); document.body.append(out);
            }, 200);
          </script></body></html>`.replace('__FIELDS__', ['country', 'city', 'cityType', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude'].map(field => `<input name="trips[0][${field}]" data-location-fields-target="${field}" data-action="input->waybill-form#refreshTripLocations" value="${field === 'city' ? 'Омск' : ''}">`).join(''));
        const file = path.join(dir, 'test.html');
        fs.writeFileSync(file, html);
        const output = execFileSync(process.env.CHROME_BIN, ['--headless=new', '--disable-gpu', '--no-sandbox', '--disable-background-networking', '--virtual-time-budget=3000', `--user-data-dir=${path.join(dir, 'profile')}`, '--dump-dom', pathToFileURL(file).href], { encoding: 'utf8', timeout: 30000, stdio: ['ignore', 'pipe', 'ignore'] });
        const match = output.match(/<pre id="result">([^<]+)<\/pre>/);
        assert.ok(match, output.slice(-3000));
        const result = JSON.parse(match[1]);
        assert.equal(result.firstAddress, 'Россия, г. Омск, ул. Мира, д. 1');
        assert.equal(result.departureBefore, result.firstAddress);
        assert.deepEqual(result.manual, { address: 'Адрес введён вручную', departure: 'Адрес введён вручную', search: 'Незавершённый поиск', city: 'Ручной город' });
        assert.deepEqual(result.candidate, { hidden: false, fallbackOpen: true, manualOpen: true, city: 'Томск', search: 'Незавершённый поиск', address: 'Адрес введён вручную' });
    } finally {
        fs.rmSync(dir, { recursive: true, force: true });
    }
});

test('после ошибки POST ручная строка доступна, а справочная остаётся заблокированной', { skip: !process.env.CHROME_BIN }, () => {
    const dir = fs.mkdtempSync(path.join(process.env.TMPDIR || os.tmpdir(), 'waybill-post-address-'));
    try {
        const asset = file => fs.readFileSync(file, 'utf8');
        const card = asset('assets/location_card.js').replaceAll('export ', '');
        const address = asset('assets/location_address.js').replaceAll('export ', '');
        const fields = asset('assets/controllers/location_fields_controller.js')
            .replace(/^import .*;$/gm, '')
            .replace('export default class extends Controller', 'class LocationFieldsController extends Stimulus.Controller');
        const stimulus = pathToFileURL(path.resolve('node_modules/@hotwired/stimulus/dist/stimulus.umd.js')).href;
        const row = (id, reference) => {
            const controls = ['country', 'city', 'cityType', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude']
                .map(field => `<input name="trips[${id}][${field}]" data-location-fields-target="${field}" value="${field === 'city' ? 'Москва' : field === 'latitude' ? '55' : ''}">`).join('');
            return `<div id="${id}" data-trip-location-id="point"><input name="trips[${id}][seenAddress]" value="">
              <div data-controller="location-fields" data-location-fields-card-value="true" data-action="typeahead:selected->location-fields#select input->location-fields#refresh change->location-fields#refresh">
                <input data-location-fields-target="locationId" value="point"><input data-location-fields-target="linked" value="1">
                <details data-location-fields-target="fallbackDetails" open><summary>Поиск</summary><input data-location-fields-target="searchInput" value="Набранный запрос">
                  <details data-location-fields-target="manualDetails" open><summary>Ручной адрес</summary>
                    ${reference ? `<fieldset data-location-fields-target="referenceFields" disabled>${controls}</fieldset>` : controls}
                  </details>
                </details>
              </div></div>`;
        };
        const html = `<!doctype html><html><body>${row('manual', false)}${row('reference', true)}
          <script src="${stimulus}"></script><script>${card}\n${address}\n${fields}
            window.Stimulus = Stimulus.Application.start(); Stimulus.register('location-fields', LocationFieldsController);
            setTimeout(() => {
              const state = id => {
                const row = document.getElementById(id), get = name => row.querySelector('[data-location-fields-target="' + name + '"]');
                return { hidden: get('fallbackDetails').hidden, fallbackOpen: get('fallbackDetails').open, manualOpen: get('manualDetails').open,
                  city: get('city').value, cityDisabled: get('city').matches(':disabled'), latitude: get('latitude').value,
                  latitudeReadonly: get('latitude').readOnly, search: get('searchInput').value };
              };
              const manual = state('manual'), reference = state('reference');
              const city = document.querySelector('#manual [data-location-fields-target="city"]'); city.value = 'Казань'; city.dispatchEvent(new Event('input', { bubbles: true }));
              const edited = state('manual');
              const out = document.createElement('pre'); out.id = 'result'; out.textContent = JSON.stringify({ manual, reference, edited }); document.body.append(out);
            }, 200);
          </script></body></html>`;
        const file = path.join(dir, 'test.html');
        fs.writeFileSync(file, html);
        const output = execFileSync(process.env.CHROME_BIN, ['--headless=new', '--disable-gpu', '--no-sandbox', '--disable-background-networking', '--virtual-time-budget=3000', `--user-data-dir=${path.join(dir, 'profile')}`, '--dump-dom', pathToFileURL(file).href], { encoding: 'utf8', timeout: 30000, stdio: ['ignore', 'pipe', 'ignore'] });
        const match = output.match(/<pre id="result">([^<]+)<\/pre>/);
        assert.ok(match, output.slice(-3000));
        const { manual, reference, edited } = JSON.parse(match[1]);
        assert.deepEqual(manual, { hidden: false, fallbackOpen: true, manualOpen: true, city: 'Москва', cityDisabled: false, latitude: '55', latitudeReadonly: false, search: 'Набранный запрос' });
        assert.equal(reference.hidden, true);
        assert.equal(reference.manualOpen, false);
        assert.equal(reference.cityDisabled, true);
        assert.equal(reference.latitudeReadonly, true);
        assert.equal(edited.city, 'Казань');
        assert.equal(edited.cityDisabled, false);
        assert.equal(edited.latitudeReadonly, false);
        assert.equal(edited.search, 'Набранный запрос');
    } finally {
        fs.rmSync(dir, { recursive: true, force: true });
    }
});

test('typeahead поездки выбирает address без предприятия и не затирает поиск при ручной правке', { skip: !process.env.CHROME_BIN }, () => {
    const dir = fs.mkdtempSync(path.join(process.env.TMPDIR || os.tmpdir(), 'waybill-typeahead-'));
    try {
        const asset = file => fs.readFileSync(file, 'utf8');
        const card = asset('assets/location_card.js').replaceAll('export ', '');
        const address = asset('assets/location_address.js').replaceAll('export ', '');
        const fields = asset('assets/controllers/location_fields_controller.js').replace(/^import .*;$/gm, '').replace('export default class extends Controller', 'class LocationFieldsController extends Stimulus.Controller');
        const typeahead = asset('assets/controllers/typeahead_controller.js').replace(/^import .*;$/gm, '').replace('export default class extends Controller', 'class TypeaheadController extends Stimulus.Controller');
        const stimulus = pathToFileURL(path.resolve('node_modules/@hotwired/stimulus/dist/stimulus.umd.js')).href;
        const controls = ['country', 'city', 'cityType', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude'].map(field => `<input data-location-fields-target="${field}">`).join('');
        const html = `<!doctype html><html><body><div data-trip-location-id=""><input name="trips[0][seenAddress]" value="">
          <div data-controller="location-fields" data-location-fields-card-value="true" data-action="typeahead:selected->location-fields#select input->location-fields#refresh change->location-fields#refresh">
            <input data-location-fields-target="linked" value="0"><div><input id="search" data-controller="typeahead" data-location-fields-target="searchInput" data-typeahead-hidden-name-value="trips[0][locationId]" data-typeahead-main-field-value="address" data-typeahead-min-length-value="100"><input type="hidden" name="trips[0][locationId]" data-location-fields-target="locationId"></div>${controls}
          </div></div><script src="${stimulus}"></script><script>${card}\n${address}\n${fields}\n${typeahead}
          window.Stimulus = Stimulus.Application.start(); Stimulus.register('location-fields', LocationFieldsController); Stimulus.register('typeahead', TypeaheadController);
          setTimeout(() => {
            const search = document.getElementById('search'), host = search.closest('[data-controller="location-fields"]');
            const picker = Stimulus.getControllerForElementAndIdentifier(search, 'typeahead'), controller = Stimulus.getControllerForElementAndIdentifier(host, 'location-fields');
            const location = { id: 'point', country: 'Россия', city: 'Москва', enterprise: 'Склад', title: 'Россия, г. Москва, Склад', address: 'Россия, г. Москва' };
            picker._choose(location); const selected = search.value;
            controller.applyLocation(location); const saved = search.value;
            search.value = 'Незавершённый поиск'; search.dispatchEvent(new Event('input', { bubbles: true }));
            const city = host.querySelector('[data-location-fields-target="city"]'); city.value = 'Казань'; city.dispatchEvent(new Event('input', { bubbles: true }));
            const out = document.createElement('pre'); out.id = 'result'; out.textContent = JSON.stringify({ selected, saved, search: search.value, city: city.value }); document.body.append(out);
          }, 200);</script></body></html>`;
        const file = path.join(dir, 'test.html');
        fs.writeFileSync(file, html);
        const output = execFileSync(process.env.CHROME_BIN, ['--headless=new', '--disable-gpu', '--no-sandbox', '--disable-background-networking', '--virtual-time-budget=3000', `--user-data-dir=${path.join(dir, 'profile')}`, '--dump-dom', pathToFileURL(file).href], { encoding: 'utf8', timeout: 30000, stdio: ['ignore', 'pipe', 'ignore'] });
        const match = output.match(/<pre id="result">([^<]+)<\/pre>/);
        assert.ok(match, output.slice(-3000));
        assert.deepEqual(JSON.parse(match[1]), { selected: 'Россия, г. Москва', saved: 'Россия, г. Москва', search: 'Незавершённый поиск', city: 'Казань' });
    } finally {
        fs.rmSync(dir, { recursive: true, force: true });
    }
});
