import { Controller } from '@hotwired/stimulus';

const addressFields = ['country', 'city', 'cityType', 'street', 'streetType', 'house', 'latitude', 'longitude'];
const coordinateDelay = 400;

export default class extends Controller {
    static targets = ['distance', 'hint', 'suggestion'];
    static values = { url: String, base: Object };

    connect() {
        this.modal = this.element.closest('.modal');
        this.onHide = () => this.cancel();
        this.modal?.addEventListener('hide.bs.modal', this.onHide);
    }

    disconnect() {
        this.cancel();
        this.modal?.removeEventListener('hide.bs.modal', this.onHide);
    }

    reset() {
        this.cancel();
        this.edited = false;
        this.key = this.addressKey();
        this.clearSuggestion();
        this.schedule();
    }

    cancel() {
        clearTimeout(this.timer);
        this.abort?.abort();
        this.abort = null;
        this.revision = (this.revision || 0) + 1;
    }

    changed(event) {
        const name = event.target.name;
        if (name === 'distance') {
            if (!this.applying) this.edited = true;
            return;
        }
        if (!addressFields.includes(name)) return;
        const key = this.addressKey();
        if (key !== this.key) {
            this.cancel();
            this.key = key;
            this.clearSuggestion();
        }
        if (name === 'latitude' || name === 'longitude') this.schedule();
    }

    selected() {
        Promise.resolve().then(() => {
            if (this.modal && !this.modal.classList.contains('show')) return;
            const key = this.addressKey();
            if (key !== this.key) {
                this.cancel();
                this.key = key;
                this.clearSuggestion();
            }
            this.schedule();
        });
    }

    baseSaved(event) {
        const location = event.detail?.location;
        if (!location?.id || location.id !== this.baseValue.id) return;
        this.baseValue = { id: location.id, latitude: location.latitude, longitude: location.longitude };
        this.cancel();
        this.key = this.addressKey();
        this.clearSuggestion();
        if (this.modal?.classList.contains('show')) this.schedule();
    }

    schedule() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.calculate(), coordinateDelay);
    }

    addressKey() {
        return JSON.stringify([this.baseValue, ...addressFields.map((field) => this.element.elements[field]?.value ?? '')]);
    }

    coordinates(latitude, longitude) {
        if (latitude == null || longitude == null || String(latitude).trim() === '' || String(longitude).trim() === '') return null;
        const decimal = /^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d+)?$/i;
        if (!decimal.test(String(latitude).trim()) || !decimal.test(String(longitude).trim())) return null;
        const lat = Number(latitude);
        const lon = Number(longitude);
        if (!Number.isFinite(lat) || !Number.isFinite(lon) || Math.abs(lat) > 90 || Math.abs(lon) > 180) return null;
        return { latitude: lat, longitude: lon };
    }

    async calculate() {
        if (this.modal && !this.modal.classList.contains('show')) return;
        const base = this.coordinates(this.baseValue.latitude, this.baseValue.longitude);
        if (!base) {
            this.showHint('Укажите координаты базы или введите расстояние вручную.');
            return;
        }
        const destination = this.coordinates(this.element.elements.latitude?.value, this.element.elements.longitude?.value);
        if (!destination) {
            this.showHint('Укажите координаты адреса или введите расстояние вручную.');
            return;
        }

        this.cancel();
        const revision = this.revision;
        const key = this.addressKey();
        this.key = key;
        this.abort = new AbortController();
        this.showHint('Рассчитываем расстояние…');
        try {
            const response = await fetch(this.urlValue, {
                method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify({ points: [base, destination], alternates: 0 }), signal: this.abort.signal,
            });
            if (!response.ok) throw new Error('route unavailable');
            const payload = await response.json();
            if (!this.isCurrent(key, revision)) return;
            const meters = payload.data?.routes?.[0]?.distanceMeters;
            if (!Number.isSafeInteger(meters) || meters < 500) throw new Error('invalid distance');
            const kilometers = Math.round(meters / 1000);
            if (!this.distanceTarget.value && !this.edited) {
                this.applying = true;
                this.distanceTarget.value = String(kilometers);
                this.distanceTarget.dispatchEvent(new Event('input', { bubbles: true }));
                this.applying = false;
                this.showHint('Расстояние по дорогам. При необходимости измените его.');
            } else {
                this.suggestionTarget.dataset.kilometers = String(kilometers);
                this.suggestionTarget.textContent = `Использовать ${kilometers} км`;
                this.suggestionTarget.hidden = false;
                this.showHint('Предложено расстояние по дорогам.');
            }
        } catch {
            if (this.isCurrent(key, revision)) this.showHint('Не удалось рассчитать расстояние. Укажите его вручную.');
        } finally {
            if (this.revision === revision) this.abort = null;
        }
    }

    choose() {
        if (this.addressKey() !== this.key || this.suggestionTarget.hidden) return;
        this.distanceTarget.value = this.suggestionTarget.dataset.kilometers;
        this.distanceTarget.dispatchEvent(new Event('input', { bubbles: true }));
        this.suggestionTarget.hidden = true;
    }

    isCurrent(key, revision) {
        return this.element.isConnected !== false && this.revision === revision && this.addressKey() === key;
    }

    clearSuggestion() {
        this.suggestionTarget.hidden = true;
        this.showHint('');
    }

    showHint(message) {
        this.hintTarget.textContent = message;
        this.hintTarget.hidden = !message;
    }
}
