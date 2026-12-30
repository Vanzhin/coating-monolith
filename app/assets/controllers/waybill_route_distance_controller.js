import { Controller } from '@hotwired/stimulus';

const locationFields = ['locationId', 'country', 'city', 'cityType', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude'];
const coordinateInputDelay = 400;

export default class extends Controller {
    static values = { url: String };

    connect() {
        this.states = new Map();
        this.rows().forEach((row) => this.states.set(row, this.newState(row)));
    }

    disconnect() {
        for (const state of this.states.values()) {
            state.abort?.abort();
            clearTimeout(state.timer);
        }
        this.states.clear();
    }

    get form() {
        return this.application.getControllerForElementAndIdentifier(this.element, 'waybill-form');
    }

    rows() {
        return this.form?.tripRows() ?? [];
    }

    pair(row) {
        const rows = this.rows();
        const index = rows.indexOf(row);
        if (index < 0) return null;
        const from = index ? this.form.destination(rows[index - 1]) : this.form.initialLocationValue;
        const to = this.form.destination(row);
        return [from, to].map((location) => Object.fromEntries(locationFields.map((field) => [field, String(location[field] ?? (field === 'locationId' ? location.id : '') ?? '')])));
    }

    key(row) {
        return JSON.stringify(this.pair(row));
    }

    newState(row) {
        return { key: this.key(row), revision: 0, edited: false, abort: null, pending: false, timer: null };
    }

    tripsChanged() {
        const rows = this.rows();
        const previous = Array.from(this.states.keys());
        for (const [row, state] of this.states) {
            if (!rows.includes(row)) {
                state.abort?.abort();
                clearTimeout(state.timer);
                this.states.delete(row);
            }
        }
        rows.forEach((row, index) => {
            const state = this.states.get(row);
            if (!state) {
                this.states.set(row, this.newState(row));
                this.schedule(row, true);
                return;
            }
            if (state.key === this.key(row)) return;
            this.invalidate(row, state);
            if (previous.indexOf(row) > 0 && previous[previous.indexOf(row) - 1] !== rows[index - 1]) this.schedule(row);
        });
    }

    invalidate(row, state) {
        state.abort?.abort();
        state.key = this.key(row);
        state.revision++;
        state.pending = false;
        state.edited = false;
        this.clearOptions(row);
        const filled = Boolean(this.form.input(row, 'distance')?.value);
        this.show(row, filled ? 'Точки изменились. Проверьте расстояние.' : '', filled);
    }

    locationSelected(event) {
        const row = event.target.closest?.('[data-waybill-form-target~="tripRow"]');
        if (row) {
            clearTimeout(this.states.get(row)?.timer);
            this.scheduleAffected(row);
        }
    }

    locationChanged(event) {
        if (!/\[(latitude|longitude|locationId)\]$/.test(event.target.name ?? '')) return;
        const row = event.target.closest?.('[data-waybill-form-target~="tripRow"]');
        if (row) {
            clearTimeout(this.states.get(row)?.timer);
            this.scheduleAffected(row);
        }
    }

    coordinateInput(event) {
        if (!event.isTrusted || !/\[(latitude|longitude)\]$/.test(event.target.name ?? '')) return;
        const row = event.target.closest?.('[data-waybill-form-target~="tripRow"]');
        const state = this.states.get(row);
        if (!state) return;
        this.tripsChanged();
        clearTimeout(state.timer);
        state.timer = setTimeout(() => this.scheduleAffected(row), coordinateInputDelay);
    }

    locationSaved(event) {
        if (event.target !== this.element.closest('.wb-sheet-screen')) return;
        Promise.resolve().then(() => {
            this.tripsChanged();
            this.rows().forEach((row) => {
                if (this.pair(row)?.some((point) => point.locationId === event.detail.location.id)) this.schedule(row, true);
            });
        });
    }

    distanceChanged(event) {
        if (!/\[distance\]$/.test(event.target.name ?? '')) return;
        const row = event.target.closest?.('[data-waybill-form-target~="tripRow"]');
        const state = this.states.get(row);
        if (state) state.edited = true;
    }

    scheduleAffected(row) {
        const rows = this.rows();
        const index = rows.indexOf(row);
        this.schedule(row, true);
        if (index >= 0 && rows[index + 1]) this.schedule(rows[index + 1], true);
    }

    schedule(row, includeFilled = false) {
        Promise.resolve().then(() => {
            if (!this.states.has(row) || this.element.isConnected === false) return;
            this.tripsChanged();
            if (includeFilled || !this.form.input(row, 'distance')?.value) this.calculate(row);
        });
    }

    coordinates(location) {
        if (!location || location.latitude.trim() === '' || location.longitude.trim() === '') return null;
        const latitude = Number(location.latitude);
        const longitude = Number(location.longitude);
        if (!Number.isFinite(latitude) || !Number.isFinite(longitude) || Math.abs(latitude) > 90 || Math.abs(longitude) > 180) return null;
        return { latitude, longitude };
    }

    async calculate(row) {
        const state = this.states.get(row);
        if (!state || this.form.input(row, 'origin')?.value === 'automatic' || state.pending) return;
        const pair = this.pair(row);
        const points = pair?.map((location) => this.coordinates(location));
        if (!points || points.some((point) => !point)) {
            this.show(row, 'Нет координат точки. Укажите расстояние вручную.', false);
            return;
        }

        const key = this.key(row);
        const revision = ++state.revision;
        state.key = key;
        state.pending = true;
        state.edited = false;
        state.abort = new AbortController();
        this.clearOptions(row);
        this.show(row, 'Рассчитываем расстояние…', false);
        try {
            const response = await fetch(this.urlValue, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify({ points, alternates: 2 }),
                signal: state.abort.signal,
            });
            if (!response.ok) throw new Error('route unavailable');
            const result = await response.json();
            if (!this.current(row, state, key, revision)) return;
            if (!Array.isArray(result.data?.routes)) throw new Error('invalid route response');
            const kilometers = [...new Set(result.data.routes
                .map((route) => route.distanceMeters)
                .filter((meters) => Number.isSafeInteger(meters) && meters >= 500)
                .map((meters) => Math.round(meters / 1000)))];
            if (!kilometers.length) {
                this.show(row, 'Не удалось предложить расстояние. Укажите его вручную.', true);
                return;
            }
            this.showOptions(row, kilometers);
            const distance = this.form.input(row, 'distance');
            const main = result.data.routes[0]?.distanceMeters;
            if (distance && !distance.value && !state.edited && Number.isSafeInteger(main) && main >= 500) {
                distance.value = String(kilometers[0]);
                distance.dispatchEvent(new Event('input', { bubbles: true }));
            }
            this.show(row, 'Расстояние по дорогам. Можно выбрать вариант или указать своё.', false);
        } catch (error) {
            if (this.current(row, state, key, revision)) this.show(row, 'Не удалось рассчитать расстояние. Укажите его вручную.', true);
        } finally {
            if (this.states.get(row) === state && state.revision === revision) {
                state.pending = false;
                state.abort = null;
            }
        }
    }

    current(row, state, key, revision) {
        return this.element.isConnected !== false && row.isConnected !== false && this.states.get(row) === state
            && state.revision === revision && this.key(row) === key;
    }

    recalculate(event) {
        const row = event.currentTarget.closest('[data-waybill-form-target~="tripRow"]');
        if (row) this.calculate(row);
    }

    choose(event) {
        const row = event.currentTarget.closest('[data-waybill-form-target~="tripRow"]');
        const state = this.states.get(row);
        if (!state || state.key !== this.key(row)) return;
        const distance = this.form.input(row, 'distance');
        if (!distance) return;
        distance.value = event.currentTarget.dataset.kilometers;
        distance.dispatchEvent(new Event('input', { bubbles: true }));
    }

    showOptions(row, kilometers) {
        const options = row.querySelector('[data-role="route-distance-options"]');
        const template = row.querySelector('[data-role="route-distance-option"]');
        if (!options || !template) return;
        options.replaceChildren();
        for (const value of kilometers) {
            const button = template.content.firstElementChild.cloneNode(true);
            button.dataset.kilometers = String(value);
            button.textContent = `${value} км`;
            options.appendChild(button);
        }
        options.hidden = false;
    }

    clearOptions(row) {
        const options = row.querySelector('[data-role="route-distance-options"]');
        if (!options) return;
        options.replaceChildren();
        options.hidden = true;
    }

    show(row, message, retry) {
        const hint = row.querySelector('[data-role="route-distance-hint"]');
        const button = row.querySelector('[data-role="route-distance-retry"]');
        if (hint) {
            hint.textContent = message;
            hint.hidden = !message;
        }
        if (button) button.hidden = !retry;
    }
}
