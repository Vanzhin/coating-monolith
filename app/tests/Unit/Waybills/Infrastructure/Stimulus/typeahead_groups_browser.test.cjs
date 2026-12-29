const { test } = require('node:test');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { pathToFileURL } = require('node:url');

test('one scrollable location list preserves keyboard selection and pagination in Chrome', { skip: !process.env.CHROME_BIN }, () => {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'typeahead-locations-'));
    try {
        const stimulus = pathToFileURL(path.resolve('node_modules/@hotwired/stimulus/dist/stimulus.umd.js')).href;
        const vendorCss = fs.readdirSync('public/build').filter(name => name.startsWith('vendors-') && name.endsWith('.css'));
        const css = vendorCss.map(name => fs.readFileSync(path.join('public/build', name), 'utf8')).join('')
            + fs.readFileSync('public/build/app.css', 'utf8');
        const typeahead = fs.readFileSync('assets/controllers/typeahead_controller.js', 'utf8')
            .replace("import { Controller } from '@hotwired/stimulus';", '')
            .replace('export default class extends Controller', 'class TypeaheadController extends Stimulus.Controller');
        const loadingTemplate = fs.readFileSync('src/Shared/Infrastructure/Templates/components/typeahead_loading.html.twig', 'utf8');
        const html = `<!doctype html><html data-bs-theme="THEME"><meta name="viewport" content="width=device-width,initial-scale=1"><style>${css}</style>
          ${loadingTemplate}
          <div style="width:90%;margin:20px auto;overflow:hidden"><input id="search" INPUT_STYLE data-controller="typeahead" data-typeahead-hidden-name-value="id" data-typeahead-endpoint-value="https://example.invalid/local" data-typeahead-secondary-endpoint-value="https://example.invalid/address" data-typeahead-party-endpoint-value="https://example.invalid/party" data-typeahead-secondary-source-value="dadata" data-typeahead-secondary-csrf-value="csrf" data-typeahead-min-length-value="1" data-typeahead-vertical-results-value="true" data-typeahead-display-field-value="searchAddress" data-typeahead-aux-fields-value='[{"field":"searchDetails","requiresDisplay":true}]' data-typeahead-create-event-value="true" data-typeahead-create-label-value="+ Создать точку"></div>
          <script src="${stimulus}"></script><script>${typeahead}
          const errors = []; window.addEventListener('error', event => errors.push(event.message));
          const calls = []; window.fetch = async (url, options) => {
            const value=String(url); calls.push(value);
            if (value.includes('/party')) await new Promise(resolve=>setTimeout(resolve,200));
            const external=options.method==='POST', party=value.includes('/party'), page=value.includes('page=2') ? 2 : 1;
            const items=Array.from({length:5}, (_, i) => external ? {source:'dadata',label:(party?'Организация ':'Адрес ')+i,country:'Россия',enterprise:party?'Завод':''} : {id:'id'+page+'-'+i,title:'Точка '+page+'-'+i,searchAddress:'Точка '+page+'-'+i+(page===1 && i===0?' ДлинныйБезПробеловАдрес'.repeat(20):''),searchDetails:'Россия, Завод',isRoute:page===1 && i===0});
            return {ok:true,redirected:false,headers:{get:()=> 'application/json'},json:async()=>({items,hasMore:!external && page===1})};
          };
          window.Stimulus=Stimulus.Application.start(); Stimulus.register('typeahead',TypeaheadController);
          setTimeout(()=>{const input=document.querySelector('#search'); input.focus(); input.value='Новая'; input.dispatchEvent(new Event('input',{bubbles:true}));
            setTimeout(()=>{const picker=Stimulus.getControllerForElementAndIdentifier(input,'typeahead'), menu=picker._menu;
              const rect=el=>{const r=el.getBoundingClientRect();return {left:r.left,right:r.right,top:r.top,bottom:r.bottom,width:r.width,height:r.height}};
              const local=picker._localGroup.querySelector('button'), main=local.querySelector('.ta-main'), star=local.querySelector('.bi-star-fill');
              const baseline=document.createElement('button'); baseline.className='dropdown-item active'; menu.append(baseline);
              const activeBackground=getComputedStyle(baseline).backgroundColor, activeColor=getComputedStyle(baseline).color; baseline.remove();
              const normalBackground=getComputedStyle(local).backgroundColor, menuBackground=getComputedStyle(menu).backgroundColor;
              const sheet=document.styleSheets[0], hoverIndex=[...sheet.cssRules].findIndex(rule=>rule.selectorText==='.typeahead-item.typeahead-location-item:hover');
              sheet.insertRule(sheet.cssRules[hoverIndex].cssText.replace(':hover','.test-hover'),hoverIndex);
              local.classList.add('test-hover'); const hoverBackground=getComputedStyle(local).backgroundColor;
              input.dispatchEvent(new KeyboardEvent('keydown',{key:'ArrowDown',bubbles:true,cancelable:true}));
              const keyboardActive=local.classList.contains('active'), activeHoverBackground=getComputedStyle(local).backgroundColor;
              const localStyle=getComputedStyle(main), cardStyle={fontSize:localStyle.fontSize,fontWeight:localStyle.fontWeight,lineClamp:localStyle.webkitLineClamp,title:local.title,text:main.textContent,normalBackground,menuBackground,hoverBackground,activeBackground,activeHoverBackground,activeColor,activeText:getComputedStyle(main).color,activeDetails:getComputedStyle(local.querySelector('.ta-aux')).color,activeStar:getComputedStyle(star).color,localRect:rect(local),mainRect:rect(main),starRect:rect(star),nextRect:rect(picker._localGroup.querySelectorAll('button')[1]),nestedButtons:local.querySelectorAll('button').length,details:local.querySelector('.ta-aux').textContent};
              const loader=menu.querySelector('.typeahead-location-loading:not([hidden])');
              const loadingDuring=menu.querySelectorAll('.typeahead-location-loading:not([hidden])').length, loadingSpinner=menu.querySelectorAll('.typeahead-location-loading:not([hidden]) .spinner-border').length, loadingRect=loader && rect(loader), loadingMenuRect=rect(menu);
              local.classList.remove('test-hover'); sheet.deleteRule(hoverIndex);
              for(let i=0;i<5;i++) input.dispatchEvent(new KeyboardEvent('keydown',{key:'ArrowDown',bubbles:true,cancelable:true}));
              const address=picker._secondaryGroup.querySelector('button');
              const create=menu.querySelector('.typeahead-location-create'); create.classList.add('active');
              const createStyle={color:getComputedStyle(create).color,background:getComputedStyle(create).backgroundColor,hasImportantUtility:create.classList.contains('text-primary')}; create.classList.remove('active');
              const legacyGroup=document.createElement('div'); legacyGroup.className='typeahead-group'; menu.append(legacyGroup);
              picker._appendGroupedItem(legacyGroup,{title:'Обычная точка'},false);
              const legacy=legacyGroup.querySelector('button'), legacyNormal=getComputedStyle(legacy).backgroundColor, surface=getComputedStyle(legacy).getPropertyValue('--surface').trim(); legacy.classList.add('active');
              const legacyStyle={className:legacy.className,normal:legacyNormal,surface,active:getComputedStyle(legacy).backgroundColor}; legacyGroup.remove();
              setTimeout(()=>{const preserved=address===picker._secondaryGroup.querySelector('button') && address.classList.contains('active');
                const before={input:rect(input),menu:rect(menu),viewport:document.documentElement.clientWidth,viewportHeight:window.innerHeight,overflow:getComputedStyle(menu).overflowY,scrollHeight:menu.scrollHeight,clientHeight:menu.clientHeight,groups:menu.querySelectorAll('[role=group],.typeahead-group').length,star:picker._localGroup.querySelectorAll('.bi-star-fill').length,addresses:picker._secondaryGroup.querySelectorAll('button').length,parties:picker._partyGroup.querySelectorAll('button').length,enterprise:picker._partyGroup.querySelector('.ta-aux').textContent,loadingDuring,loadingSpinner,loadingRect,loadingMenuRect,loadingAfter:menu.querySelectorAll('.typeahead-location-loading:not([hidden])').length,preserved,focus:document.activeElement===input,keyboardActive,cardStyle,createStyle,legacyStyle,errors};
                menu.scrollTop=menu.scrollHeight; menu.dispatchEvent(new Event('scroll'));
                setTimeout(()=>{const buttons=[...menu.querySelectorAll('button.dropdown-item')], after={local:picker._localGroup.querySelectorAll('button').length,labels:buttons.map(b=>b.textContent),calls:[...calls]};
                  let selected; input.addEventListener('typeahead:selected',event=>selected=event.detail);
                  input.dispatchEvent(new KeyboardEvent('keydown',{key:'Enter',bubbles:true,cancelable:true}));
                  const output=document.createElement('pre'); output.id='result'; output.textContent=JSON.stringify({before,after,selected,open:menu.classList.contains('show')}); document.body.append(output);
                },150);
              },350);
            },430);
          },300);</script></html>`;
        const file = path.join(dir, 'fixture.html');
        for (const [width, height, theme, bottom, clipped] of [[500, 900, 'light', false, false], [500, 900, 'dark', false, false], [1440, 900, 'light', false, false], [500, 400, 'light', true, true]]) {
            fs.writeFileSync(file, html.replace('THEME', theme).replace('INPUT_STYLE', bottom ? `style="position:fixed;bottom:15px;left:${clipped ? '-80px' : '5vw'};width:90vw"` : ''));
            const output = execFileSync(process.env.CHROME_BIN, ['--headless=new', '--disable-gpu', '--no-sandbox', '--disable-background-networking', `--window-size=${width},${height}`, '--virtual-time-budget=3000', `--user-data-dir=${path.join(dir, `profile-${width}-${height}-${theme}`)}`, '--dump-dom', pathToFileURL(file).href], { encoding: 'utf8', timeout: 30000, maxBuffer: 10 * 1024 * 1024, stdio: ['ignore', 'pipe', 'ignore'] });
            const match = output.match(/<pre id="result">([^<]+)<\/pre>/);
            assert.ok(match, output.slice(-3000));
            const result = JSON.parse(match[1]);
            if (!clipped) assert.ok(Math.abs(result.before.input.left - result.before.menu.left) < 1);
            assert.ok(result.before.menu.left >= 0 && result.before.menu.right <= result.before.viewport, JSON.stringify(result));
            assert.ok(result.before.menu.top >= 0 && result.before.menu.bottom <= result.before.viewportHeight, JSON.stringify(result));
            if (bottom) assert.ok(result.before.menu.bottom <= result.before.input.top, JSON.stringify(result));
            assert.deepEqual(result.before.errors, []);
            assert.equal(result.before.groups, 0);
            assert.equal(result.before.overflow, 'auto');
            assert.ok(result.before.scrollHeight > result.before.clientHeight);
            assert.equal(result.before.star, 1);
            assert.equal(result.before.addresses, 5);
            assert.equal(result.before.parties, 5);
            assert.equal(result.before.loadingDuring, 1);
            assert.equal(result.before.loadingSpinner, 1);
            assert.ok(result.before.loadingRect.bottom > result.before.loadingMenuRect.top && result.before.loadingRect.top < result.before.loadingMenuRect.bottom, JSON.stringify(result.before));
            assert.equal(result.before.loadingAfter, 0);
            assert.equal(result.before.enterprise, 'Россия, Завод');
            assert.equal(result.before.preserved, true);
            assert.equal(result.before.focus, true);
            assert.equal(result.before.keyboardActive, true);
            const card = result.before.cardStyle;
            assert.equal(card.fontSize, '13px');
            assert.equal(card.fontWeight, '600');
            assert.equal(card.lineClamp, '2');
            assert.ok(card.title.includes(card.text));
            assert.equal(card.localRect.height, card.nextRect.height);
            assert.equal(card.localRect.width, card.nextRect.width);
            assert.notEqual(card.normalBackground, card.menuBackground);
            assert.notEqual(card.hoverBackground, card.normalBackground);
            assert.equal(card.activeHoverBackground, card.activeBackground);
            assert.equal(card.activeText, card.activeColor);
            assert.equal(card.activeDetails, card.activeColor);
            assert.equal(card.activeStar, card.activeColor);
            assert.ok(card.mainRect.right <= card.starRect.left, JSON.stringify(card));
            assert.ok(card.starRect.right <= card.localRect.right, JSON.stringify(card));
            assert.ok(card.mainRect.left >= card.localRect.left, JSON.stringify(card));
            assert.ok(card.mainRect.bottom <= card.localRect.bottom, JSON.stringify(card));
            assert.ok(card.nextRect.top > card.localRect.bottom, JSON.stringify(card));
            assert.equal(card.nestedButtons, 0);
            assert.equal(card.details, 'Россия, Завод');
            assert.equal(result.before.createStyle.hasImportantUtility, false);
            assert.equal(result.before.createStyle.color, card.activeColor);
            assert.equal(result.before.createStyle.background, card.activeBackground);
            assert.equal(result.before.legacyStyle.className, 'dropdown-item typeahead-item rounded mb-1 flex-column align-items-start gap-0 active');
            assert.equal(result.before.legacyStyle.active, card.activeBackground);
            assert.equal(result.after.local, 10);
            assert.match(result.after.labels[9], /Точка 2-4/);
            assert.match(result.after.labels[10], /Адрес 0/);
            assert.equal(result.after.calls.filter(url => url.includes('/address')).length, 1);
            assert.equal(result.after.calls.filter(url => url.includes('/party')).length, 1);
            assert.equal(result.selected.label, 'Адрес 0');
            assert.equal(result.open, false);
        }
    } finally {
        fs.rmSync(dir, { recursive: true, force: true });
    }
});
