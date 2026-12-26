const { test } = require('node:test');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { pathToFileURL } = require('node:url');

test('two independently scrollable address groups and DaData selection in Chrome', { skip: !process.env.CHROME_BIN }, () => {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'typeahead-groups-'));
    try {
        const stimulus = pathToFileURL(path.resolve('node_modules/@hotwired/stimulus/dist/stimulus.umd.js')).href;
        const vendorCss = fs.readdirSync('public/build').filter(name => name.startsWith('vendors-') && name.endsWith('.css'));
        const css = vendorCss.map(name => fs.readFileSync(path.join('public/build', name), 'utf8')).join('')
            + fs.readFileSync('public/build/app.css', 'utf8') + fs.readFileSync('assets/styles/components/typeahead.css', 'utf8');
        const typeahead = fs.readFileSync('assets/controllers/typeahead_controller.js', 'utf8')
            .replace("import { Controller } from '@hotwired/stimulus';", '')
            .replace('export default class extends Controller', 'class TypeaheadController extends Stimulus.Controller');
        const fields = fs.readFileSync('assets/controllers/location_fields_controller.js', 'utf8')
            .replace(/^import .*;$/gm, '')
            .replace('export default class extends Controller', 'class LocationFieldsController extends Stimulus.Controller');
        const address = fs.readFileSync('assets/location_address.js', 'utf8').replaceAll('export ', '');
        const html = `<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><style>${css}</style>
          <div style="width:90%;margin:20px auto;overflow:hidden" data-controller="location-fields" data-action="typeahead:selected->location-fields#select input->location-fields#refresh">
            <input id="search" data-controller="typeahead" data-location-fields-target="searchInput" data-typeahead-hidden-name-value="id" data-typeahead-endpoint-value="https://example.invalid/local" data-typeahead-secondary-endpoint-value="https://example.invalid/external" data-typeahead-secondary-source-value="dadata" data-typeahead-min-length-value="1">
            <input type="hidden" name="id" data-location-fields-target="locationId" value="old"><input data-location-fields-target="locationProof" value="proof"><input data-location-fields-target="linked" value="1">
            ${['country','city','cityType','streetType','street','house','enterprise','latitude','longitude'].map(f => `<input data-location-fields-target="${f}" value="${f === 'enterprise' ? 'Склад' : ''}">`).join('')}
          </div><script src="${stimulus}"></script><script>
          function updateLocationCard() {} ${address} ${fields} ${typeahead}
          const errors = []; window.addEventListener('error', event => errors.push(event.message));
          const calls = []; window.fetch = async (url, options) => { calls.push(String(url));
            const external = String(url).includes('/external');
            const items = Array.from({length:10}, (_, i) => external ? {source:'dadata',label:'Адрес '+i,country:'Россия',city:'Курган',cityType:'city',streetType:'street',street:'Новая',house:'2',latitude:0,longitude:0} : {id:'id'+i,title:'Точка '+i});
            return {ok:true,redirected:false,headers:{get:()=> 'application/json'},json:async()=>({items,hasMore:!external && String(url).includes('page=1')})}; };
          window.Stimulus = Stimulus.Application.start(); Stimulus.register('typeahead',TypeaheadController); Stimulus.register('location-fields',LocationFieldsController);
          setTimeout(() => { const input=document.querySelector('#search'); input.value='Новая'; input.dispatchEvent(new Event('input',{bubbles:true}));
            setTimeout(() => { const picker=Stimulus.getControllerForElementAndIdentifier(input,'typeahead'), menu=picker._menu, groups=menu.querySelectorAll('.typeahead-group');
              const rect=el=>{const r=el.getBoundingClientRect();return {left:r.left,right:r.right,top:r.top,bottom:r.bottom,width:r.width}};
              window.dispatchEvent(new Event('resize')); window.visualViewport?.dispatchEvent(new Event('resize'));
              const before={input:rect(input),menu:rect(menu),menuBackground:getComputedStyle(menu).backgroundColor,headings:[...menu.querySelectorAll('.dropdown-header')].map(h=>h.textContent),groups:[...groups].map(g=>{const button=g.querySelector('button'),block=g.parentElement,background=getComputedStyle(block).backgroundColor,itemBackground=getComputedStyle(button).backgroundColor;button.classList.add('active');const activeBackground=getComputedStyle(button).backgroundColor;button.classList.remove('active');return {scrollHeight:g.scrollHeight,clientHeight:g.clientHeight,overflow:getComputedStyle(g).overflowY,heading:block.querySelector('.dropdown-header')?.textContent??null,background,itemBackground,activeBackground}}),viewport:document.documentElement.clientWidth,viewportHeight:window.innerHeight,errors};
              groups[0].scrollTop=groups[0].scrollHeight; groups[0].dispatchEvent(new Event('scroll'));
              setTimeout(() => { const after={local:groups[0].querySelectorAll('button').length,external:groups[1].querySelectorAll('button').length,calls:[...calls]};
                groups[1].scrollTop=groups[1].scrollHeight; const externalScroll=groups[1].scrollTop;
                groups[1].querySelector('button').dispatchEvent(new MouseEvent('mousedown',{bubbles:true}));
                const target=name=>document.querySelector('[data-location-fields-target="'+name+'"]').value;
                const output=document.createElement('pre'); output.id='result'; output.textContent=JSON.stringify({before,after,externalScroll,selected:{id:target('locationId'),proof:target('locationProof'),linked:target('linked'),city:target('city'),enterprise:target('enterprise'),latitude:target('latitude'),longitude:target('longitude'),open:menu.classList.contains('show')}}); document.body.append(output);
              },200);
            },800);
          },300);</script>`;
        const file = path.join(dir, 'fixture.html');
        for (const [width, height, theme, bottom, clipped] of [[500, 900, 'light', false, false], [500, 900, 'dark', false, false], [1440, 900, 'light', false, false], [1440, 900, 'dark', false, false], [500, 400, 'light', true, false], [1440, 900, 'dark', true, false], [500, 400, 'light', true, true]]) {
            const fixture = html.replace('<!doctype html>', `<!doctype html><html data-bs-theme="${theme}">`)
                .replace('<input id="search"', `<input ${bottom ? `style="position:fixed;bottom:15px;left:${clipped ? '-80px' : '5vw'};width:90vw"` : ''} id="search"`);
            fs.writeFileSync(file, fixture);
            const output = execFileSync(process.env.CHROME_BIN, ['--headless=new', '--disable-gpu', '--no-sandbox', '--disable-background-networking', `--window-size=${width},${height}`, '--virtual-time-budget=3000', `--user-data-dir=${path.join(dir, `profile-${width}-${height}-${bottom}`)}`, '--dump-dom', pathToFileURL(file).href], { encoding: 'utf8', timeout: 30000, maxBuffer: 10 * 1024 * 1024, stdio: ['ignore', 'pipe', 'ignore'] });
            const match = output.match(/<pre id="result">([^<]+)<\/pre>/);
            assert.ok(match, output.slice(-3000));
            const result = JSON.parse(match[1]);
            if (!clipped) assert.ok(Math.abs(result.before.input.left - result.before.menu.left) < 1);
            assert.ok(Math.abs(result.before.input.width - result.before.menu.width) < 1);
            assert.ok(result.before.menu.left >= 0, JSON.stringify(result));
            assert.ok(result.before.menu.right <= result.before.viewport, JSON.stringify(result));
            assert.ok(result.before.menu.top >= 0, JSON.stringify(result));
            assert.ok(result.before.menu.bottom <= result.before.viewportHeight, JSON.stringify(result));
            assert.deepEqual(result.before.errors, []);
            if (bottom) assert.ok(result.before.menu.bottom <= result.before.input.top, JSON.stringify(result));
            assert.deepEqual(result.before.headings, ['Мои точки']);
            assert.equal(result.before.groups[0].heading, 'Мои точки');
            assert.equal(result.before.groups[1].heading, null);
            for (const group of result.before.groups) {
                assert.equal(group.overflow, 'auto');
                assert.ok(group.scrollHeight > group.clientHeight, JSON.stringify(result));
                assert.notEqual(group.background, result.before.menuBackground);
                assert.notEqual(group.itemBackground, group.background);
                assert.notEqual(group.activeBackground, group.itemBackground);
            }
            assert.ok(result.externalScroll > 0);
            assert.equal(result.after.local, 20);
            assert.equal(result.after.external, 10);
            assert.equal(result.after.calls.filter(url => url.includes('/external')).length, 1);
            assert.deepEqual(result.selected, {id:'',proof:'',linked:'0',city:'Курган',enterprise:'Склад',latitude:'0',longitude:'0',open:false});
        }
    } finally {
        fs.rmSync(dir, { recursive: true, force: true });
    }
});
