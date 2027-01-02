const { test } = require('node:test');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { pathToFileURL } = require('node:url');

test('модалка нового адреса разделяет предприятие и расстояние', { skip: !process.env.CHROME_BIN }, () => {
    const directory = fs.mkdtempSync(path.join(process.env.TMPDIR || os.tmpdir(), 'route-modal-'));
    try {
        const php = String.raw`
            require 'vendor/autoload.php';
            $twig = new Twig\Environment(new Twig\Loader\FilesystemLoader('src/Shared/Infrastructure/Templates'), ['strict_variables' => true]);
            $twig->addFunction(new Twig\TwigFunction('path', fn ($route, $params = []) => '/'.$route));
            $twig->addFunction(new Twig\TwigFunction('csrf_token', fn ($id) => $id));
            echo $twig->render('cabinet/waybill/location/_route_destination_modal.html.twig', ['settlementTypes' => App\Waybills\Domain\Aggregate\Route\SettlementType::cases()]);
        `;
        const modal = execFileSync('php', ['-r', php], { encoding: 'utf8' });
        const url = file => pathToFileURL(path.resolve(file)).href;
        const html = `<!doctype html><html><head><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="${url('node_modules/bootstrap/dist/css/bootstrap.min.css')}"><link rel="stylesheet" href="${url('assets/styles/tokens.css')}"><link rel="stylesheet" href="${url('assets/styles/components/waybill.css')}"></head><body class="wb-module">${modal}<script>
            const modal = document.querySelector('#routeDestinationModal');
            modal.style.display = 'block';
            modal.classList.add('show');
            const enterprise = document.querySelector('#route-enterprise').closest('.wb-field').getBoundingClientRect();
            const distance = document.querySelector('#route-distance').closest('.wb-field').getBoundingClientRect();
            const output = document.createElement('pre'); output.id = 'result';
            output.textContent = JSON.stringify({ title: document.querySelector('#routeDestinationModalLabel').textContent, gap: distance.top - enterprise.bottom });
            document.body.append(output);
        </script></body></html>`;
        const file = path.join(directory, 'modal.html');
        fs.writeFileSync(file, html);
        for (const width of [500, 1024]) {
            const output = execFileSync(process.env.CHROME_BIN, ['--headless=new', '--disable-gpu', '--no-sandbox', '--allow-file-access-from-files', '--disable-background-networking', `--window-size=${width},900`, `--user-data-dir=${path.join(directory, `profile-${width}`)}`, '--dump-dom', pathToFileURL(file).href], { encoding: 'utf8', timeout: 30000, stdio: ['ignore', 'pipe', 'ignore'] });
            const match = output.match(/<pre id="result">([^<]+)<\/pre>/);
            assert.ok(match);
            const result = JSON.parse(match[1]);
            assert.equal(result.title, 'Новый адрес');
            assert.ok(result.gap >= 12, `Отступ на ширине ${width}: ${result.gap}px`);
        }
    } finally {
        fs.rmSync(directory, { recursive: true, force: true });
    }
});

test('модалка предлагает расстояние от базы и сохраняет ручное значение', { skip: !process.env.CHROME_BIN }, () => {
    const directory = fs.mkdtempSync(path.join(process.env.TMPDIR || os.tmpdir(), 'route-distance-modal-'));
    try {
        const php = String.raw`
            require 'vendor/autoload.php';
            $twig = new Twig\Environment(new Twig\Loader\FilesystemLoader('src/Shared/Infrastructure/Templates'), ['strict_variables' => true]);
            $twig->addFunction(new Twig\TwigFunction('path', fn ($route, $params = []) => '/'.$route));
            $twig->addFunction(new Twig\TwigFunction('csrf_token', fn ($id) => $id));
            echo $twig->render('cabinet/waybill/location/_route_destination_modal.html.twig', ['settlementTypes' => App\Waybills\Domain\Aggregate\Route\SettlementType::cases(), 'routeBase' => ['id' => 'base', 'latitude' => 56.8, 'longitude' => 60.6]]);
        `;
        const modal = execFileSync('php', ['-r', php], { encoding: 'utf8' });
        const url = file => pathToFileURL(path.resolve(file)).href;
        const address = fs.readFileSync('assets/location_address.js', 'utf8').replaceAll('export ', '');
        const pending = fs.readFileSync('assets/pending.js', 'utf8').replace('export async function', 'async function');
        const controller = (file, name) => fs.readFileSync(`assets/controllers/${file}_controller.js`, 'utf8')
            .replace(/^import .*;$/gm, '')
            .replace('export default class extends Controller', `class ${name} extends Stimulus.Controller`);
        const wrap = (file, name) => `const ${name} = (() => { ${controller(file, 'Implementation')} return Implementation; })();`;
        const html = `<!doctype html><html><head><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="${url('node_modules/bootstrap/dist/css/bootstrap.min.css')}"><script src="${url('node_modules/bootstrap/dist/js/bootstrap.bundle.min.js')}"></script><script src="${url('node_modules/@hotwired/stimulus/dist/stimulus.umd.js')}"></script></head><body><div data-controller="route-destination-modal">${modal}</div><script>
            ${address}
            ${pending}
            function showToast() {} function updateLocationRouteState() {} function updateLocationCard() {} function conflictValues() { return ''; }
            ${wrap('location_fields', 'FieldsController')}
            ${wrap('route_destination_modal', 'ModalController')}
            ${wrap('route_destination_distance', 'DistanceController')}
            window.Stimulus = Stimulus.Application.start();
            Stimulus.register('location-fields', FieldsController);
            Stimulus.register('route-destination-modal', ModalController);
            Stimulus.register('route-destination-distance', DistanceController);
            const requests = [];
            window.fetch = async (url, options) => { requests.push(JSON.parse(options.body)); return {ok:true, json:async () => ({data:{routes:[{distanceMeters:requests.length === 1 ? 371130 : 44500}]}})}; };
            setTimeout(() => {
                const host = document.querySelector('[data-controller="route-destination-modal"]');
                const controller = Stimulus.getControllerForElementAndIdentifier(host, 'route-destination-modal');
                controller.create();
                const form = document.querySelector('#routeDestinationModal form');
                const fields = Stimulus.getControllerForElementAndIdentifier(form, 'location-fields');
                const select = (latitude, longitude) => {
                    fields.locationIdTarget.value = 'chosen';
                    document.querySelector('#route-search').dispatchEvent(new CustomEvent('typeahead:selected', {bubbles:true, detail:{id:'chosen', country:'Россия', city:'Москва', cityType:'city', street:'Ленина', house:'1', latitude, longitude}}));
                };
                select(55.7, 37.6);
                setTimeout(() => {
                    const input = document.querySelector('#route-distance');
                    const first = input.value;
                    input.value = '99'; input.dispatchEvent(new Event('input', {bubbles:true}));
                    select(54.7, 36.6);
                    setTimeout(() => {
                        const suggestion = form.querySelector('[data-route-destination-distance-target="suggestion"]');
                        const before = input.value;
                        const offered = suggestion.textContent;
                        suggestion.click();
                        const output = document.createElement('pre'); output.id = 'result';
                        output.textContent = JSON.stringify({first, before, offered, chosen:input.value, requests}); document.body.append(output);
                    }, 700);
                }, 700);
            }, 300);
        </script></body></html>`;
        const file = path.join(directory, 'modal.html');
        fs.writeFileSync(file, html);
        const output = execFileSync(process.env.CHROME_BIN, ['--headless=new', '--disable-gpu', '--no-sandbox', '--allow-file-access-from-files', '--disable-background-networking', '--virtual-time-budget=5000', `--user-data-dir=${path.join(directory, 'profile')}`, '--dump-dom', pathToFileURL(file).href], { encoding: 'utf8', timeout: 30000, stdio: ['ignore', 'pipe', 'ignore'] });
        const match = output.match(/<pre id="result">([^<]+)<\/pre>/);
        assert.ok(match, output.slice(-2000));
        const result = JSON.parse(match[1]);
        assert.equal(result.first, '371');
        assert.equal(result.before, '99');
        assert.equal(result.offered, 'Использовать 45 км');
        assert.equal(result.chosen, '45');
        assert.deepEqual(result.requests.map(request => request.points[0]), [{ latitude: 56.8, longitude: 60.6 }, { latitude: 56.8, longitude: 60.6 }]);
    } finally {
        fs.rmSync(directory, { recursive: true, force: true });
    }
});
