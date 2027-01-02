const { test } = require('node:test');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { pathToFileURL } = require('node:url');

test('адрес не растягивает плашку, действия адаптируются к ширине экрана', { skip: !process.env.CHROME_BIN }, () => {
    const directory = fs.mkdtempSync(path.join(process.env.TMPDIR || os.tmpdir(), 'address-card-'));
    try {
        const stylesheet = (file) => `<link rel="stylesheet" href="${pathToFileURL(path.resolve(file)).href}">`;
        const card = (id, title, address) => `<div id="${id}" class="address-card wb-route-row"><span class="address-card__icon"></span><span class="address-card__body"><strong class="address-card__title">${title}</strong><small class="address-card__address">${address}</small></span><div class="address-card__actions dropdown"><button class="btn btn-sm btn-outline-secondary address-card__action address-card__more" data-bs-toggle="dropdown" aria-expanded="false">Меню</button><div class="dropdown-menu dropdown-menu-end address-card__menu"><button class="btn btn-sm btn-outline-secondary address-card__action">А<span class="address-card__action-label">Действие</span></button><button class="btn btn-sm btn-outline-secondary address-card__action">Б</button><button class="btn address-card__action" hidden>Скрыто</button></div></div></div>`;
        const html = `<!doctype html><html><head><meta name="viewport" content="width=device-width, initial-scale=1">${stylesheet('node_modules/bootstrap/dist/css/bootstrap.min.css')}${stylesheet('assets/styles/tokens.css')}${stylesheet('assets/styles/components/address-card.css')}${stylesheet('assets/styles/components/waybill.css')}<script src="${pathToFileURL(path.resolve('node_modules/bootstrap/dist/js/bootstrap.bundle.min.js')).href}"></script></head><body class="wb-module"><div id="container">${card('short', 'Склад', 'Короткий адрес')}${card('long', 'Очень длинное название склада '.repeat(12), 'Очень длинный адрес для проверки обрезки текста '.repeat(12))}</div><script>
            const short = document.querySelector('#short').getBoundingClientRect();
            const long = document.querySelector('#long').getBoundingClientRect();
            const menu = document.querySelector('#long .address-card__menu');
            const more = document.querySelector('#long .address-card__more');
            const action = menu.querySelector('.address-card__action');
            const result = { width: window.innerWidth, short: short.height, long: long.height, menu: getComputedStyle(menu).display, more: getComputedStyle(more).display, actionWidth: action.getBoundingClientRect().width, actionHeight: action.getBoundingClientRect().height, hidden: getComputedStyle(menu.querySelector('[hidden]')).display, clipped: document.querySelector('#long .address-card__title').scrollWidth > document.querySelector('#long .address-card__title').clientWidth };
            if (window.innerWidth < 768) { more.click(); result.open = menu.classList.contains('show'); result.expanded = more.getAttribute('aria-expanded'); }
            const output = document.createElement('pre'); output.id = 'result'; output.textContent = JSON.stringify(result); document.body.append(output);
        </script></body></html>`;
        const file = path.join(directory, 'card.html');
        fs.writeFileSync(file, html);
        for (const width of [500, 1024]) {
            const output = execFileSync(process.env.CHROME_BIN, ['--headless=new', '--disable-gpu', '--no-sandbox', '--allow-file-access-from-files', '--disable-background-networking', `--window-size=${width},800`, `--user-data-dir=${path.join(directory, `profile-${width}`)}`, '--dump-dom', pathToFileURL(file).href], { encoding: 'utf8', timeout: 30000, stdio: ['ignore', 'pipe', 'ignore'] });
            const match = output.match(/<pre id="result">([^<]+)<\/pre>/);
            assert.ok(match);
            const result = JSON.parse(match[1]);
            assert.equal(result.short, result.long);
            assert.equal(result.hidden, 'none');
            assert.equal(result.clipped, true);
            if (width < 768) {
                assert.equal(result.menu, 'none');
                assert.notEqual(result.more, 'none');
                assert.equal(result.open, true);
                assert.equal(result.expanded, 'true');
            } else {
                assert.equal(result.menu, 'flex');
                assert.equal(result.more, 'none');
                assert.equal(result.actionWidth, 38);
                assert.equal(result.actionHeight, 38);
            }
        }
    } finally {
        fs.rmSync(directory, { recursive: true, force: true });
    }
});

test('реальная плашка поездки показывает только доступные действия', { skip: !process.env.CHROME_BIN }, () => {
    const directory = fs.mkdtempSync(path.join(process.env.TMPDIR || os.tmpdir(), 'trip-address-card-'));
    try {
        const php = String.raw`
            require 'vendor/autoload.php';
            $twig = new Twig\Environment(new Twig\Loader\FilesystemLoader('src/Shared/Infrastructure/Templates'), ['strict_variables' => true]);
            $twig->addFunction(new Twig\TwigFunction('path', fn ($route, $params = []) => '/'.$route));
            $twig->addFunction(new Twig\TwigFunction('csrf_token', fn ($id) => $id));
            $id = '12345678-1234-1234-1234-123456789012';
            $trip = ['locationId' => $id, 'linked' => '1', 'country' => 'Россия', 'city' => 'Москва', 'cityType' => 'city', 'street' => 'Ленина', 'house' => '1', 'date' => '', 'distance' => ''];
            echo $twig->render('cabinet/waybill/sheet/_trip_row.html.twig', ['trip' => $trip, 'departure' => [], 'index' => 0, 'number' => 1, 'insertable' => false, 'locked' => false, 'settlementTypes' => App\Waybills\Domain\Aggregate\Route\SettlementType::cases(), 'routeIndexByLocationId' => [], 'canEditRoutes' => true, 'locationPermissions' => [$id => true], 'locationProofs' => []]);
        `;
        const row = execFileSync('php', ['-r', php], { encoding: 'utf8' });
        const url = file => pathToFileURL(path.resolve(file)).href;
        const cardJs = fs.readFileSync('assets/location_card.js', 'utf8').replaceAll('export ', '');
        const html = `<!doctype html><html><head><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="${url('node_modules/bootstrap/dist/css/bootstrap.min.css')}"><link rel="stylesheet" href="${url('assets/styles/components/address-card.css')}"><link rel="stylesheet" href="${url('assets/styles/components/waybill.css')}"><script src="${url('node_modules/bootstrap/dist/js/bootstrap.bundle.min.js')}"></script></head><body class="wb-module"><div class="wb-sheet-screen" data-location-permissions='{"12345678-1234-1234-1234-123456789012":true}' data-route-location-ids="">${row}</div><script>
            ${cardJs}
            const screen = document.querySelector('.wb-sheet-screen');
            const card = screen.querySelector('[data-location-card="destination"]');
            card.querySelector('[data-role="location-replace"]').hidden = false;
            updateLocationCard(card, { id: '12345678-1234-1234-1234-123456789012' }, screen);
            const trigger = card.querySelector('.address-card__more');
            const edit = card.querySelector('[data-role="location-edit"]');
            const add = card.querySelector('[data-role="route-add"]');
            const remove = card.querySelector('[data-role="route-remove"]');
            const result = { title: card.querySelector('.address-card__title').textContent, edit: edit.hidden, add: add.hidden, remove: remove.hidden, trigger: trigger.hidden, menu: getComputedStyle(card.querySelector('.address-card__menu')).display };
            if (window.innerWidth < 768) { trigger.click(); result.open = card.querySelector('.address-card__menu').classList.contains('show'); }
            const output = document.createElement('pre'); output.id = 'result'; output.textContent = JSON.stringify(result); document.body.append(output);
        </script></body></html>`;
        const file = path.join(directory, 'trip.html');
        fs.writeFileSync(file, html);
        for (const width of [500, 1024]) {
            const output = execFileSync(process.env.CHROME_BIN, ['--headless=new', '--disable-gpu', '--no-sandbox', '--allow-file-access-from-files', '--disable-background-networking', `--window-size=${width},800`, `--user-data-dir=${path.join(directory, `profile-${width}`)}`, '--dump-dom', pathToFileURL(file).href], { encoding: 'utf8', timeout: 30000, stdio: ['ignore', 'pipe', 'ignore'] });
            const match = output.match(/<pre id="result">([^<]+)<\/pre>/);
            assert.ok(match);
            const result = JSON.parse(match[1]);
            assert.equal(result.title, 'Куда');
            assert.equal(result.edit, false);
            assert.equal(result.add, false);
            assert.equal(result.remove, true);
            assert.equal(result.trigger, false);
            assert.equal(result.menu, width < 768 ? 'none' : 'flex');
            if (width < 768) assert.equal(result.open, true);
        }
    } finally {
        fs.rmSync(directory, { recursive: true, force: true });
    }
});
