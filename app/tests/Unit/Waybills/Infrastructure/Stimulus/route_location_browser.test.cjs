const { test } = require('node:test');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { pathToFileURL } = require('node:url');

test('trip location picker opens its results under the search field after each modal animation', { skip: !process.env.CHROME_BIN }, () => {
    const dir = fs.mkdtempSync(path.join(process.env.TMPDIR || os.tmpdir(), 'route-picker-position-'));
    try {
        const url = file => pathToFileURL(path.resolve(file)).href;
        const typeahead = fs.readFileSync('assets/controllers/typeahead_controller.js', 'utf8')
            .replace("import { Controller } from '@hotwired/stimulus';", '')
            .replace('export default class extends Controller', 'class TypeaheadController extends Stimulus.Controller');
        const picker = fs.readFileSync('assets/controllers/location_create_modal_controller.js', 'utf8')
            .replace("import { Controller } from '@hotwired/stimulus';", '')
            .replace("import { withPending } from '../pending';", fs.readFileSync('assets/pending.js', 'utf8').replace('export async function', 'async function'))
            .replace('export default class extends Controller', 'class PickerController extends Stimulus.Controller');
        const html = `<!doctype html><html><head>
            <link rel="stylesheet" href="${url('node_modules/bootstrap/dist/css/bootstrap.min.css')}">
            <link rel="stylesheet" href="${url('assets/styles/components/typeahead.css')}"></head><body>
            <div data-controller="location-create-modal">
              <div class="modal fade" id="locationCreateModal"><div class="modal-dialog"><div class="modal-content"><div class="modal-body">
                <h5 data-location-create-modal-target="title"></h5><div data-location-create-modal-target="errorBox"></div>
                <div data-location-create-modal-target="searchPanel" hidden><input id="picker-search" data-location-create-modal-target="searchInput"
                  data-controller="typeahead" data-typeahead-hidden-name-value="locationPickerId" data-typeahead-secondary-endpoint-value="/address" data-typeahead-min-length-value="1"></div>
                <div data-location-create-modal-target="formPanel"><input data-location-create-modal-target="cityType" data-default-city-type="city"></div>
                <button data-location-create-modal-target="createButton"></button><button data-location-create-modal-target="backButton"></button><button data-location-create-modal-target="submitButton"></button>
              </div></div></div></div>
            </div><script src="${url('node_modules/bootstrap/dist/js/bootstrap.bundle.min.js')}"></script>
            <script src="${url('node_modules/@hotwired/stimulus/dist/stimulus.umd.js')}"></script><script>
              ${typeahead}
              ${picker}
              window.Stimulus = Stimulus.Application.start();
              Stimulus.register('typeahead', TypeaheadController);
              Stimulus.register('location-create-modal', PickerController);
              setTimeout(() => {
                const host = document.querySelector('[data-controller="location-create-modal"]');
                const modal = document.querySelector('#locationCreateModal');
                const input = document.querySelector('#picker-search');
                const controller = Stimulus.getControllerForElementAndIdentifier(host, 'location-create-modal');
                controller.addressFields = () => ({fill() {}});
                let openings = 0;
                modal.addEventListener('shown.bs.modal', () => {
                  const menu = document.querySelector('.typeahead-menu.show');
                  const field = input.getBoundingClientRect();
                  const rect = menu.getBoundingClientRect();
                  const result = {left: Math.abs(rect.left - field.left), top: Math.abs(rect.top - field.bottom - 4), width: rect.width, fieldWidth: field.width, focused: document.activeElement === input, group: !!menu.querySelector('[aria-label="Мои точки"]')};
                  if (++openings === 1) {
                    window.firstResult = result;
                    modal.addEventListener('hidden.bs.modal', () => controller.openPicker({}), {once:true});
                    bootstrap.Modal.getInstance(modal).hide();
                  } else {
                    const output = document.createElement('pre'); output.id = 'result'; output.textContent = JSON.stringify([window.firstResult, result]); document.body.append(output);
                  }
                });
                controller.openPicker({});
              }, 400);
            </script></body></html>`;
        const file = path.join(dir, 'picker.html');
        fs.writeFileSync(file, html);
        const output = execFileSync(process.env.CHROME_BIN, ['--headless=new', '--disable-gpu', '--no-sandbox', '--disable-background-networking', '--virtual-time-budget=6000', `--user-data-dir=${path.join(dir, 'profile')}`, '--dump-dom', pathToFileURL(file).href], { encoding: 'utf8', timeout: 30000, stdio: ['ignore', 'pipe', 'ignore'] });
        const match = output.match(/<pre id="result">([^<]+)<\/pre>/);
        assert.ok(match, output.slice(-3000));
        for (const result of JSON.parse(match[1])) {
            assert.ok(result.width > 0 && Math.abs(result.width - result.fieldWidth) <= 1);
            assert.ok(result.left <= 1 && result.top <= 1);
            assert.equal(result.focused, true);
            assert.equal(result.group, true);
        }
    } finally {
        fs.rmSync(dir, { recursive: true, force: true });
    }
});

test('Bootstrap route picker keeps one modal, blocks unselected search and restores focus on cancel', { skip: !process.env.CHROME_BIN }, () => {
    const dir = fs.mkdtempSync(path.join(process.env.TMPDIR || os.tmpdir(), 'route-location-browser-'));
    try {
        const scripts = ['node_modules/bootstrap/dist/js/bootstrap.bundle.min.js', 'node_modules/@hotwired/stimulus/dist/stimulus.umd.js']
            .map(file => `<script src="${pathToFileURL(path.resolve(file)).href}"></script>`).join('');
        const typeahead = fs.readFileSync('assets/controllers/typeahead_controller.js', 'utf8')
            .replace("import { Controller } from '@hotwired/stimulus';", '')
            .replace('export default class extends Controller', 'class TypeaheadController extends Stimulus.Controller');
        const route = fs.readFileSync('assets/controllers/route_destination_modal_controller.js', 'utf8')
            .replace(/^import .*;$/gm, '')
            .replace('export default class extends Controller', 'class RouteController extends Stimulus.Controller');
        const address = fs.readFileSync('assets/location_address.js', 'utf8').replaceAll('export ', '');
        const fields = fs.readFileSync('assets/controllers/location_fields_controller.js', 'utf8')
            .replace(/^import .*;$/gm, '')
            .replace('export default class extends Controller', 'class LocationFieldsController extends Stimulus.Controller');
        const html = `<!doctype html><html><body>
            <button id="opener" data-bs-toggle="modal" data-bs-target="#routeDestinationModal">Открыть</button><div data-controller="route-destination-modal">
            <div class="modal" id="routeDestinationModal" data-route-destination-modal-target="modal" data-action="typeahead:create->route-destination-modal#createFromSearch hide.bs.modal->route-destination-modal#preventBusyHide">
            <div class="modal-dialog"><div class="modal-content"><form id="route-form" data-controller="location-fields" data-route-destination-modal-target="addressFields" data-action="submit->route-destination-modal#submit typeahead:selected->location-fields#select input->location-fields#refresh change->location-fields#refresh">
            <div><input id="route-search" data-controller="typeahead" data-location-fields-target="searchInput" data-typeahead-hidden-name-value="id" data-typeahead-require-selection-value="true" data-typeahead-create-event-value="true" data-typeahead-min-length-value="1"><input type="hidden" name="id" data-location-fields-target="locationId"></div>
            <input name="locationProof" data-route-destination-modal-target="locationProof" data-location-fields-target="locationProof">
            <span data-location-fields-target="selectedIndicator" hidden>Выбрано</span>
            ${['country', 'cityType', 'city', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude'].map(field => `<input name="${field}" data-route-destination-modal-target="${field}" data-location-fields-target="${field}">`).join('')}
            <input name="distance" data-route-destination-modal-target="distance">
            <button type="submit">Сохранить</button><button type="button" data-bs-dismiss="modal">Отмена</button>
            </form></div></div></div></div>${scripts}
            <script>
            function showToast() {}
            function updateLocationRouteState() {}
            function updateLocationCard() {}
            function formatDestinationSelection() {}
            ${address}
            ${fields}
            ${typeahead}
            ${route}
            window.Stimulus = Stimulus.Application.start();
            window.Stimulus.register('typeahead', TypeaheadController);
            window.Stimulus.register('location-fields', LocationFieldsController);
            window.Stimulus.register('route-destination-modal', RouteController);
            window.fetch = async () => ({ok:true, json:async () => ({items:[],hasMore:false})});
            setTimeout(() => {
                const modal = document.querySelector('#routeDestinationModal');
                const form = document.querySelector('#route-form');
                const search = document.querySelector('#route-search');
                const picker = window.Stimulus.getControllerForElementAndIdentifier(search, 'typeahead');
                const opener = document.querySelector('#opener');
                opener.focus();
                let posted = 0;
                form.addEventListener('submit', e => { if (!e.defaultPrevented) posted++; e.preventDefault(); });
                modal.addEventListener('shown.bs.modal', () => {
                    picker._choose({id:'A',title:'Адрес A',country:'Россия',city:'Москва',cityType:'city',street:'Лесная',house:'1',approvalProof:'proof-A'});
                    form.elements.distance.value = '25';
                    form.elements.enterprise.value = 'Склад';
                    picker._choose({source:'dadata',label:'Неполный адрес',country:'Россия',city:'Курган',cityType:'',streetType:'street',street:'Новая',house:'',latitude:0,longitude:0});
                    const candidate = {id:form.elements.id.value, proof:form.elements.locationProof.value, city:form.elements.city.value,
                        enterprise:form.elements.enterprise.value, latitude:form.elements.latitude.value, longitude:form.elements.longitude.value,
                        selected:!form.querySelector('[data-location-fields-target="selectedIndicator"]').hidden};
                    form.elements.house.value = '2'; form.elements.house.dispatchEvent(new Event('input',{bubbles:true}));
                    const edited = {latitude:form.elements.latitude.value, longitude:form.elements.longitude.value, distance:form.elements.distance.value};
                    picker._choose({id:'A',title:'Адрес A',country:'Россия',city:'Москва',cityType:'city',street:'Лесная',house:'1',approvalProof:'proof-A'});
                    search.value = 'Адрес B'; search.dispatchEvent(new Event('input',{bubbles:true}));
                    form.requestSubmit();
                    picker._create('Адрес B');
                    const result = {candidate, edited, posted, id: form.elements.id.value, proof: form.elements.locationProof.value, city: form.elements.city.value,
                        distance: form.elements.distance.value, query: search.value, focused: document.activeElement.name,
                        open: document.body.classList.contains('modal-open'), backdrops: document.querySelectorAll('.modal-backdrop').length,
                        modals: document.querySelectorAll('.modal.show').length};
                    modal.addEventListener('hidden.bs.modal', () => {
                        result.closed = !document.body.classList.contains('modal-open') && document.querySelectorAll('.modal-backdrop').length === 0;
                        result.focusAfterClose = document.activeElement.id;
                        const output = document.createElement('pre'); output.id = 'result'; output.textContent = JSON.stringify(result); document.body.append(output);
                    }, {once:true});
                    window.bootstrap.Modal.getInstance(modal).hide();
                }, {once:true});
                opener.click();
            }, 500);
            </script></body></html>`;
        const file = path.join(dir, 'route.html');
        fs.writeFileSync(file, html);
        const output = execFileSync(process.env.CHROME_BIN, ['--headless=new', '--disable-gpu', '--no-sandbox', '--disable-background-networking', '--virtual-time-budget=6000', `--user-data-dir=${path.join(dir, 'profile')}`, '--dump-dom', pathToFileURL(file).href], { encoding: 'utf8', timeout: 30000, stdio: ['ignore', 'pipe', 'ignore'] });
        const match = output.match(/<pre id="result">([^<]+)<\/pre>/);
        assert.ok(match, output.slice(-3000));
        const result = JSON.parse(match[1]);
        assert.deepEqual(result, { candidate: { id:'', proof:'', city:'Курган', enterprise:'Склад', latitude:'0', longitude:'0', selected:false }, edited: { latitude:'', longitude:'', distance:'25' }, posted: 0, id: '', proof: '', city: 'Москва', distance: '25', query: 'Адрес B', focused: 'city', open: true, backdrops: 1, modals: 1, closed: true, focusAfterClose: 'opener' });
    } finally {
        fs.rmSync(dir, { recursive: true, force: true });
    }
});

test('unselected search reopens the collapsed trip and focuses its warning', { skip: !process.env.CHROME_BIN }, () => {
    const dir = fs.mkdtempSync(path.join(process.env.TMPDIR || os.tmpdir(), 'route-location-details-'));
    try {
        const stimulus = pathToFileURL(path.resolve('node_modules/@hotwired/stimulus/dist/stimulus.umd.js')).href;
        const typeahead = fs.readFileSync('assets/controllers/typeahead_controller.js', 'utf8')
            .replace("import { Controller } from '@hotwired/stimulus';", '')
            .replace('export default class extends Controller', 'class TypeaheadController extends Stimulus.Controller');
        const locationFields = fs.readFileSync('assets/controllers/location_fields_controller.js', 'utf8')
            .replace(/^import .*;$/gm, '')
            .replace('export default class extends Controller', 'class LocationFieldsController extends Stimulus.Controller');
        const address = fs.readFileSync('assets/location_address.js', 'utf8').replaceAll('export ', '');
        const html = `<!doctype html><html><body><form id="form">
            <details id="trip"><summary>Поездка</summary>
              <div data-controller="location-fields" data-action="typeahead:invalid->location-fields#showSearch">
                <details id="fallback" hidden data-location-fields-target="fallbackDetails"><summary>Поиск</summary>
                  <input id="search" data-location-fields-target="searchInput" data-controller="typeahead" data-typeahead-hidden-name-value="locationId" data-typeahead-require-selection-value="true" data-typeahead-min-length-value="1">
                </details>
              </div>
            </details><button type="submit">Сохранить</button></form>
            <script src="${stimulus}"></script><script>
              function updateLocationCard() {}
              ${address}
              ${typeahead}
              ${locationFields}
              window.Stimulus = Stimulus.Application.start();
              window.Stimulus.register('typeahead', TypeaheadController);
              window.Stimulus.register('location-fields', LocationFieldsController);
              setTimeout(() => {
                const form = document.querySelector('#form');
                const trip = document.querySelector('#trip');
                const fallback = document.querySelector('#fallback');
                const search = document.querySelector('#search');
                let submitted = 0;
                form.addEventListener('submit', event => { event.preventDefault(); submitted++; });
                trip.open = true; fallback.hidden = false; fallback.open = true;
                search.value = 'Новый адрес'; search.dispatchEvent(new Event('input', {bubbles:true}));
                trip.open = false; fallback.open = false; fallback.hidden = true;
                form.requestSubmit();
                const output = document.createElement('pre'); output.id = 'result';
                output.textContent = JSON.stringify({submitted, tripOpen: trip.open, fallbackOpen: fallback.open,
                  fallbackHidden: fallback.hidden, focused: document.activeElement.id,
                  warningVisible: !form.querySelector('.form-text').classList.contains('d-none')});
                document.body.append(output);
              }, 500);
            </script></body></html>`;
        const file = path.join(dir, 'details.html');
        fs.writeFileSync(file, html);
        const output = execFileSync(process.env.CHROME_BIN, ['--headless=new', '--disable-gpu', '--no-sandbox', '--disable-background-networking', '--virtual-time-budget=6000', `--user-data-dir=${path.join(dir, 'profile')}`, '--dump-dom', pathToFileURL(file).href], { encoding: 'utf8', timeout: 30000, stdio: ['ignore', 'pipe', 'ignore'] });
        const match = output.match(/<pre id="result">([^<]+)<\/pre>/);
        assert.ok(match, output.slice(-3000));
        assert.deepEqual(JSON.parse(match[1]), {submitted: 0, tripOpen: true, fallbackOpen: true, fallbackHidden: false, focused: 'search', warningVisible: true});
    } finally {
        fs.rmSync(dir, { recursive: true, force: true });
    }
});

test('saving a shared location updates street type on route and selection cards in Chrome', { skip: !process.env.CHROME_BIN }, () => {
    const dir = fs.mkdtempSync(path.join(process.env.TMPDIR || os.tmpdir(), 'route-location-save-'));
    try {
        const scripts = ['node_modules/bootstrap/dist/js/bootstrap.bundle.min.js', 'node_modules/@hotwired/stimulus/dist/stimulus.umd.js']
            .map(file => `<script src="${pathToFileURL(path.resolve(file)).href}"></script>`).join('');
        const controller = (file, name) => fs.readFileSync(`assets/controllers/${file}_controller.js`, 'utf8')
            .replace(/^import .*;$/gm, '')
            .replace('export default class extends Controller', `class ${name} extends Stimulus.Controller`);
        const address = fs.readFileSync('assets/location_address.js', 'utf8').replaceAll('export ', '');
        const card = fs.readFileSync('assets/location_card.js', 'utf8').replaceAll('export ', '');
        const pending = fs.readFileSync('assets/pending.js', 'utf8').replace('export async function', 'async function');
        const html = `<!doctype html><html><body>
            <div data-controller="route-destination-modal location-edit" data-location-update-url-template="/locations/00000000-0000-0000-0000-000000000000">
              <div data-route-destination-modal-target="list">
                <div class="wb-route-row" data-route-id="one" data-route-country="Россия" data-route-city-type="city" data-route-city="Москва" data-route-street-type="street" data-route-street="Лесная" data-route-house="1" data-route-latitude="55" data-route-longitude="37">
                  <b class="address-card__title">Москва</b><span class="address-card__address">Россия, Москва, ул. Лесная, 1</span>
                  <button id="edit" data-action="click->route-destination-modal#editLocation">Изменить</button>
                </div>
                <div class="wb-route-row" data-route-id="other"><span class="address-card__address">Другая точка</span></div>
              </div>
              <div data-destination-selection-target="list"><div class="wb-select-row" data-destination-id="one">
                <strong>Москва</strong><small>Россия, Москва, ул. Лесная, 1</small><span class="wb-select-km">25 км</span><input type="checkbox" checked>
              </div></div>
              <div class="modal" id="locationEditModal"><div class="modal-dialog"><div class="modal-content">
                <form data-location-edit-target="form" data-action="submit->location-edit#submit">
                  <div data-controller="location-fields" data-location-edit-target="addressFields" data-action="input->location-fields#manualInput change->location-fields#manualInput">
                    ${['country', 'cityType', 'city', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude'].map(field => `<input name="location[${field}]" data-location-fields-target="${field}">`).join('')}
                    <details data-location-fields-target="coordinatesDetails" data-address-suggest-url="/suggest" data-address-suggest-token="token"><div data-location-fields-target="coordinatesError" hidden></div></details>
                  </div><button type="submit" data-location-edit-target="submit">Сохранить</button>
                </form>
              </div></div></div>
            </div>${scripts}<script>
              function showToast() {}
              ${address}
              ${card}
              ${pending}
              ${controller('location_fields', 'LocationFieldsController')}
              ${controller('location_edit', 'LocationEditController')}
              ${controller('route_destination_modal', 'RouteController')}
              window.Stimulus = Stimulus.Application.start();
              Stimulus.register('location-fields', LocationFieldsController);
              Stimulus.register('location-edit', LocationEditController);
              Stimulus.register('route-destination-modal', RouteController);
              let posted;
              window.fetch = async (url, options) => {
                if (url === '/suggest') return {ok:true, json:async () => ({items:[{country:'Россия', city:'Москва', cityType:'city', streetType:'avenue', street:'Лесная', house:'1', latitude:55, longitude:37}]})};
                posted = {url, streetType: options.body.get('location[streetType]')};
                return {ok:true, json:async () => ({data:{id:'one', title:'Москва', address:'Россия, г. Москва, просп. Лесная, д. 1', country:'Россия', city:'Москва', streetType:'avenue', street:'Лесная', house:'1', approvalProof:'new-proof'}})};
              };
              setTimeout(() => {
                const modal = document.querySelector('#locationEditModal');
                modal.addEventListener('shown.bs.modal', () => {
                  const form = modal.querySelector('form');
                  form.elements['location[streetType]'].value = 'avenue';
                  form.elements['location[streetType]'].dispatchEvent(new Event('input', {bubbles:true}));
                  form.requestSubmit();
                }, {once:true});
                modal.addEventListener('hidden.bs.modal', () => {
                  const row = document.querySelector('.wb-route-row[data-route-id="one"]');
                  const selection = document.querySelector('.wb-select-row');
                  const output = document.createElement('pre'); output.id = 'result';
                  output.textContent = JSON.stringify({posted, route:row.querySelector('.address-card__address').textContent,
                    streetType:row.dataset.routeStreetType, proof:row.dataset.routeProof,
                    selection:selection.querySelector('small').textContent, checked:selection.querySelector('input').checked,
                    other:document.querySelector('.wb-route-row[data-route-id="other"] .address-card__address').textContent});
                  document.body.append(output);
                }, {once:true});
                document.querySelector('#edit').click();
              }, 500);
            </script></body></html>`;
        const file = path.join(dir, 'save.html');
        fs.writeFileSync(file, html);
        const output = execFileSync(process.env.CHROME_BIN, ['--headless=new', '--disable-gpu', '--no-sandbox', '--disable-background-networking', '--virtual-time-budget=6000', `--user-data-dir=${path.join(dir, 'profile')}`, '--dump-dom', pathToFileURL(file).href], { encoding: 'utf8', timeout: 30000, stdio: ['ignore', 'pipe', 'ignore'] });
        const match = output.match(/<pre id="result">([^<]+)<\/pre>/);
        assert.ok(match, output.slice(-3000));
        assert.deepEqual(JSON.parse(match[1]), { posted: {url:'file:///locations/one', streetType:'avenue'}, route:'Россия, г. Москва, просп. Лесная, д. 1', streetType:'avenue', proof:'new-proof', selection:'Россия, г. Москва, просп. Лесная, д. 1', checked:true, other:'Другая точка' });
    } finally {
        fs.rmSync(dir, { recursive: true, force: true });
    }
});
