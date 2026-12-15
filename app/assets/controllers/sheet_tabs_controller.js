import { Controller } from '@hotwired/stimulus';

const STORAGE_KEY = 'waybill-sheet-tab';

/**
 * Запоминает активную вкладку записей листа в адресной строке (#trips,
 * #refuel, #absences, #routes) и в sessionStorage: после перезагрузки
 * пользователь остаётся на той же вкладке, а не на «Поездках».
 */
export default class extends Controller {
    connect() {
        const approve = this.element.querySelector('[data-bs-target="#approveWaybillModal"]');
        if (approve) approve.hidden = false;
        const key = window.location.hash.slice(1) || window.sessionStorage?.getItem(STORAGE_KEY) || 'trips';
        this.show(key);
    }

    remember(event) {
        const key = this.keyFor(event.target);
        if (null === key) return;
        window.history.replaceState(null, '', `#${key}`);
        window.sessionStorage?.setItem(STORAGE_KEY, key);
    }

    open(event) {
        event.preventDefault();
        this.show(event.params.key ?? 'trips');
    }

    show(key) {
        const button = this.element.querySelector(`[data-bs-target="#sec-${key}"]`);
        if (!button || !window.bootstrap?.Tab) return;
        window.bootstrap.Tab.getOrCreateInstance(button).show();
        window.history.replaceState(null, '', `#${key}`);
    }

    keyFor(button) {
        const target = button?.getAttribute?.('data-bs-target') ?? '';
        return target.startsWith('#sec-') ? target.slice(5) : null;
    }
}
