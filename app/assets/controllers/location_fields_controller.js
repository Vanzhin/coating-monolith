import { Controller } from '@hotwired/stimulus';
import { updateLocationCard } from '../location_card.js';
import { addressParts, coordinateParts, clearCoordinatesOnAddressChange } from '../location_address.js';

const addressFields = ['country', 'city', 'cityType', 'streetType', 'street', 'house', 'enterprise'];
const coordinates = coordinateParts;

export default class extends Controller {
    static targets = [...addressFields, ...coordinates, 'locationId', 'linked', 'locationProof', 'searchInput', 'clearButton', 'selectedIndicator', 'manualDetails', 'manualIndicator', 'fallbackDetails', 'referenceFields', 'coordinatesDetails', 'coordinatesError'];
    static values = { card: Boolean };

    connect() {
        if (this.cardValue && this.hasFallbackDetailsTarget) this.fallbackDetailsTarget.hidden = true;
        if (this.cardValue && this.hasManualDetailsTarget) this.manualDetailsTarget.open = false;
        this.refresh();
    }

    fill(values, preserveEnterprise = false, notify = false) {
        this.coordinatesRevision = (this.coordinatesRevision || 0) + 1;
        for (const field of [...addressFields, ...coordinates]) {
            if (preserveEnterprise && field === 'enterprise') continue;
            if (!this.hasTarget(field)) continue;
            const input = this[`${field}Target`];
            input.value = values[field] ?? '';
            if (notify) input.dispatchEvent(new Event('input', { bubbles: true }));
        }
    }

    fillSuggestion(suggestion, notify = false) {
        this.fill(suggestion, !suggestion.enterprise, notify);
    }

    read() {
        return Object.fromEntries([...addressFields, ...coordinates]
            .filter((field) => this.hasTarget(field))
            .map((field) => [field, this[`${field}Target`].value]));
    }

    manualInput(event) {
        this.coordinatesInputChanged(event.target);
        clearCoordinatesOnAddressChange(this, event.target);
    }

    coordinatesInputChanged(target) {
        if (![...addressParts, ...coordinates].some((field) => this.hasTarget(field) && this[`${field}Target`] === target)) return;
        this.coordinatesRevision = (this.coordinatesRevision || 0) + 1;
        if (this.hasCoordinatesErrorTarget) this.coordinatesErrorTarget.hidden = true;
    }

    /** Проверка общей точки перед явным сохранением; поиск не изменяет адрес. */
    async ensureCoordinates() {
        const values = this.read();
        const lat = String(values.latitude ?? '').trim();
        const lon = String(values.longitude ?? '').trim();
        if (lat || lon) {
            if (this.validCoordinates(lat, lon)) return true;
            this.showCoordinatesError('Укажите корректные широту и долготу.');
            return false;
        }

        const details = this.hasCoordinatesDetailsTarget ? this.coordinatesDetailsTarget : null;
        const url = details?.dataset.addressSuggestUrl;
        const token = details?.dataset.addressSuggestToken;
        const query = this.coordinateAddressQuery(values);
        if (!url || !token || !query) {
            this.showCoordinatesError('Не удалось определить координаты. Укажите широту и долготу вручную.');
            return false;
        }

        const revision = this.coordinatesRevision || 0;
        const unchanged = () => {
            if (revision !== (this.coordinatesRevision || 0) || this.element?.isConnected === false) return false;
            const current = this.read();
            return [...addressParts, ...coordinates].every((field) => String(values[field] ?? '') === String(current[field] ?? ''));
        };
        try {
            const response = await fetch(url, {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': token },
                body: JSON.stringify({ query }),
            });
            if (!response.ok) throw new Error('address unavailable');
            const data = await response.json();
            if (!unchanged()) return false;
            const candidates = Array.isArray(data.items) ? data.items.filter((item) => this.matchesCoordinateAddress(values, item)) : [];
            const coordinatePairs = new Set(candidates
                .filter((candidate) => this.validCoordinates(candidate.latitude, candidate.longitude))
                .map((candidate) => JSON.stringify([Number(candidate.latitude), Number(candidate.longitude)])));
            if (candidates.length === 0 || candidates.some((candidate) => !this.validCoordinates(candidate.latitude, candidate.longitude)) || coordinatePairs.size !== 1) {
                this.showCoordinatesError('Не удалось определить координаты по адресу. Укажите широту и долготу вручную.');
                return false;
            }
            for (const field of coordinates) {
                this[`${field}Target`].value = String(candidates[0][field]);
                this[`${field}Target`].dispatchEvent(new Event('input', { bubbles: true }));
            }
            if (this.hasCoordinatesErrorTarget) this.coordinatesErrorTarget.hidden = true;
            return true;
        } catch {
            if (unchanged()) {
                this.showCoordinatesError('Не удалось определить координаты по адресу. Укажите широту и долготу вручную.');
            }
            return false;
        }
    }

    validCoordinates(latitude, longitude) {
        if (latitude == null || longitude == null || String(latitude).trim() === '' || String(longitude).trim() === '') return false;
        const decimal = /^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d+)?$/i;
        const latText = String(latitude).trim();
        const lonText = String(longitude).trim();
        if (!decimal.test(latText) || !decimal.test(lonText)) return false;
        const lat = Number(latText);
        const lon = Number(lonText);
        return Number.isFinite(lat) && Number.isFinite(lon) && Math.abs(lat) <= 90 && Math.abs(lon) <= 180;
    }

    coordinateAddressQuery(values) {
        if (['country', 'city', 'street', 'house'].some((field) => !String(values[field] ?? '').trim())) return '';
        const abbreviation = (field) => this[`${field}Target`]?.selectedOptions?.[0]?.dataset?.abbreviation ?? '';
        return [values.country, [abbreviation('cityType'), values.city].filter(Boolean).join(' '), [abbreviation('streetType'), values.street].filter(Boolean).join(' '), `д. ${values.house}`].join(', ');
    }

    matchesCoordinateAddress(values, item) {
        if (!item || typeof item !== 'object') return false;
        const normalize = (value) => String(value ?? '').normalize('NFKC').toLocaleLowerCase('ru').replaceAll('ё', 'е').trim().replace(/\s+/gu, ' ');
        return ['country', 'city', 'street', 'house'].every((field) => {
            const expected = normalize(values[field]);
            const actual = normalize(item[field]);
            return expected !== '' && (field === 'house' ? expected.replace(/\s/gu, '') === actual.replace(/\s/gu, '') : expected === actual);
        }) && ['cityType', 'streetType'].every((field) => !values[field] || values[field] === item[field]);
    }

    showCoordinatesError(message) {
        if (this.hasCoordinatesDetailsTarget) this.coordinatesDetailsTarget.open = true;
        if (this.hasCoordinatesErrorTarget) {
            this.coordinatesErrorTarget.textContent = message;
            this.coordinatesErrorTarget.hidden = false;
        }
        this.latitudeTarget?.focus();
    }

    select(event) {
        if (event.target && event.target.closest('[data-controller~="location-fields"]') !== this.element) return;
        this.searchController()?.acceptManualInput();
        const location = event.detail;
        const candidate = location.source === 'dadata';
        if (candidate && this.hasLocationIdTarget) this.locationIdTarget.value = '';
        this._restoringSelection = true;
        try {
            if (candidate) this.fillSuggestion(location, true);
            else this.fill(location, false, true);
        } finally {
            this._restoringSelection = false;
        }
        if (this.hasLinkedTarget) this.linkedTarget.value = candidate ? '0' : '1';
        const proof = this.locationProofInput();
        if (proof) proof.value = candidate ? '' : (location.approvalProof ?? location.locationProof ?? '');
        this.clearSeenAddress();
        if (this.hasManualDetailsTarget) this.manualDetailsTarget.open = candidate;
        this.refresh();
        this.afterSelect(location);
        if (this.hasLocationIdTarget && this.element?.closest?.('[data-trip-location-id]')) this.locationIdTarget.dispatchEvent(new Event('change', { bubbles: true }));
    }

    /** Обновление карточки поездки после выбора точки: адрес, идентификатор и состояние «В моих маршрутах». */
    afterSelect(location) {
        const row = this.element?.closest?.('[data-trip-location-id]');
        if (!row || !location?.id) return;
        row.dataset.tripLocationId = location.id;
        const destination = row.querySelector('[data-role="destination"]');
        if (destination) destination.textContent = location.title ?? this.manualAddressText();
        updateLocationCard(row.querySelector('[data-location-card="destination"]'), {
            ...location,
            locationProof: location.approvalProof ?? location.locationProof ?? this.locationProofInput()?.value ?? '',
        }, row.closest('.wb-sheet-screen'));
    }

    /** Обновление связанной точки после её явного сохранения в справочнике. */
    applyLocation(location) {
        if (this.hasLocationIdTarget) {
            this.locationIdTarget.value = location.id ?? '';
            this.locationIdTarget.dispatchEvent(new Event('change', { bubbles: true }));
        }
        this.select({ detail: location });
        this.setSeenAddress(location);
        const proof = this.locationProofInput();
        if (proof) proof.value = location.approvalProof ?? location.locationProof ?? '';
        if (this.hasSearchInputTarget) this.searchInputTarget.value = location.title ?? this.manualAddressText();
    }

    addCreated(location) {
        this.locationIdTarget.value = location.id ?? '';
        this.locationIdTarget.dispatchEvent(new Event('change', { bubbles: true }));
        this.select({ detail: location });
    }

    clear() {
        if (!this.cardValue) return;
        this.searchController()?.acceptManualInput();
        for (const field of ['locationId', ...addressFields, ...coordinates]) {
            if (!this.hasTarget(field)) continue;
            const input = this[`${field}Target`];
            input.value = '';
            input.dispatchEvent(new Event('input', { bubbles: true }));
            if (field === 'locationId') input.dispatchEvent(new Event('change', { bubbles: true }));
        }
        if (this.hasSearchInputTarget) this.searchInputTarget.value = '';
        if (this.hasLinkedTarget) this.linkedTarget.value = '0';
        this.clearLocationProof();
        if (this.hasManualDetailsTarget) this.manualDetailsTarget.open = true;
        this.refresh();
        this.clearCard();
        if (this.hasLocationIdTarget && this.element?.closest?.('[data-trip-location-id]')) this.locationIdTarget.dispatchEvent(new Event('change', { bubbles: true }));
    }

    refresh(event) {
        if (event && !this._restoringSelection) this.coordinatesInputChanged(event.target);
        if (event && !this._restoringSelection && this.isAddressField(event.target)) {
            clearCoordinatesOnAddressChange(this, event.target);
            this.searchController()?.acceptManualInput();
            if (this.hasLocationIdTarget) {
                this.locationIdTarget.value = '';
                this.locationIdTarget.dispatchEvent(new Event('change', { bubbles: true }));
            }
            if (this.hasLinkedTarget) this.linkedTarget.value = '0';
            this.clearLocationProof();
            this.clearCard();
        } else if (event && !this._restoringSelection && this.hasLocationIdTarget && event.target === this.locationIdTarget && !this.locationIdTarget.value) {
            if (this.hasLinkedTarget) this.linkedTarget.value = '0';
            this.clearLocationProof();
            this.clearCard();
        }
        const hasCatalogSelection = this.hasLocationIdTarget && this.locationIdTarget.value !== '';
        if (this.hasReferenceFieldsTarget) this.referenceFieldsTarget.disabled = hasCatalogSelection;
        if (this.cardValue) {
            const seen = this.seenAddressInput()?.value;
            const values = this.read();
            const address = addressFields.map(field => values[field] ?? '').join('|');
            const manualAddress = seen && address !== seen;
            for (const coordinate of coordinates) {
                if (this.hasTarget(coordinate)) this[`${coordinate}Target`].readOnly = hasCatalogSelection && !manualAddress && (!this.hasLinkedTarget || this.linkedTarget.value === '1');
            }
        }
        if (this.hasSearchInputTarget && !hasCatalogSelection && (!event || this.isAddressField(event.target))) {
            this.searchInputTarget.value = this.manualAddressText();
        }
        this.toggleManualFlag(hasCatalogSelection);
        if (this.hasManualIndicatorTarget) {
            this.manualIndicatorTarget.hidden = hasCatalogSelection || this.manualAddressText() === '';
        }
        if (this.hasSelectedIndicatorTarget) {
            this.selectedIndicatorTarget.hidden = !hasCatalogSelection;
        }
        if (!this.cardValue || !this.hasClearButtonTarget) return;
        this.clearButtonTarget.hidden = !this.hasLocation();
    }

    searchController() {
        return this.hasSearchInputTarget ? this.application?.getControllerForElementAndIdentifier(this.searchInputTarget, 'typeahead') : null;
    }

    showSearch(event) {
        if (event.target !== this.searchInputTarget) return;
        if (this.hasFallbackDetailsTarget) {
            this.fallbackDetailsTarget.hidden = false;
        }
        for (let parent = this.searchInputTarget.parentElement; parent; parent = parent.parentElement) {
            if (parent.tagName === 'DETAILS') parent.open = true;
        }
    }

    clearCard() {
        const row = this.element?.closest?.('[data-trip-location-id]');
        if (!row) return;
        const proof = this.locationProofInput();
        if (proof) proof.value = '';
        row.dataset.tripLocationId = '';
        updateLocationCard(row.querySelector('[data-location-card="destination"]'), {}, row.closest('.wb-sheet-screen'));
    }

    clearSeenAddress() {
        const seen = this.seenAddressInput();
        if (seen) seen.value = '';
    }

    setSeenAddress(location) {
        const seen = this.seenAddressInput();
        if (!seen) return;
        seen.value = [location.country ?? '', location.city ?? '', location.cityType ?? '', location.streetType ?? '', location.street ?? '', location.house ?? '', location.enterprise ?? ''].join('|');
    }

    seenAddressInput() {
        const row = this.element?.closest?.('[data-trip-location-id]');

        return row?.querySelector?.('input[name$="[seenAddress]"]') ?? null;
    }

    locationProofInput() {
        if (this.hasLocationProofTarget) return this.locationProofTarget;
        const row = this.element?.closest?.('[data-trip-location-id]');

        return row?.querySelector?.('input[name$="[locationProof]"]') ?? null;
    }

    clearLocationProof() {
        const proof = this.locationProofInput();
        if (proof) proof.value = '';
    }

    toggleManualFlag(hasCatalogSelection) {
        if (!this.hasSearchInputTarget || !this.searchInputTarget.dataset) return;
        if (hasCatalogSelection || this.manualAddressText() === '') delete this.searchInputTarget.dataset.manualAddress;
        else this.searchInputTarget.dataset.manualAddress = 'true';
    }

    manualAddressText() {
        return ['country', 'city', 'street', 'house', 'enterprise']
            .map((field) => (this.hasTarget(field) ? this[`${field}Target`].value : ''))
            .map((value) => (value || '').trim())
            .filter(Boolean)
            .join(', ');
    }

    hasTarget(field) {
        const target = `has${field.charAt(0).toUpperCase() + field.slice(1)}Target`;

        return this[target] === true;
    }

    isAddressField(target) {
        return addressFields.some((field) => {
            const targetName = `${field}Target`;
            const hasTarget = `has${field.charAt(0).toUpperCase() + field.slice(1)}Target`;

            return this[hasTarget] && this[targetName] === target;
        });
    }

    hasLocation() {
        if (this.hasLocationIdTarget && this.locationIdTarget.value) return true;

        return addressFields.filter((field) => field !== 'cityType' && field !== 'streetType').some((field) => this.hasTarget(field) && this[`${field}Target`].value.trim() !== '');
    }
}
