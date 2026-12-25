import { Controller } from '@hotwired/stimulus';
import { updateLocationCard } from '../location_card.js';
import { coordinateParts, clearCoordinatesOnAddressChange } from '../location_address.js';

const addressFields = ['country', 'city', 'cityType', 'streetType', 'street', 'house', 'enterprise'];
const coordinates = coordinateParts;

export default class extends Controller {
    static targets = [...addressFields, ...coordinates, 'locationId', 'linked', 'locationProof', 'searchInput', 'clearButton', 'selectedIndicator', 'manualDetails', 'manualIndicator', 'fallbackDetails'];
    static values = { card: Boolean };

    connect() {
        if (this.cardValue && this.hasFallbackDetailsTarget) this.fallbackDetailsTarget.hidden = true;
        if (this.cardValue && this.hasManualDetailsTarget) this.manualDetailsTarget.open = false;
        this.refresh();
    }

    fill(values, preserveEnterprise = false, notify = false) {
        for (const field of [...addressFields, ...coordinates]) {
            if (preserveEnterprise && field === 'enterprise') continue;
            if (!this.hasTarget(field)) continue;
            const input = this[`${field}Target`];
            input.value = values[field] ?? '';
            if (notify) input.dispatchEvent(new Event('input', { bubbles: true }));
        }
    }

    read() {
        return Object.fromEntries([...addressFields, ...coordinates]
            .filter((field) => this.hasTarget(field))
            .map((field) => [field, this[`${field}Target`].value]));
    }

    manualInput(event) {
        clearCoordinatesOnAddressChange(this, event.target);
    }

    select(event) {
        if (event.target && event.target.closest('[data-controller~="location-fields"]') !== this.element) return;
        this.searchController()?.acceptManualInput();
        const location = event.detail;
        const candidate = location.source === 'dadata';
        if (candidate && this.hasLocationIdTarget) this.locationIdTarget.value = '';
        this._restoringSelection = true;
        try {
            this.fill(location, candidate, true);
        } finally {
            this._restoringSelection = false;
        }
        if (this.hasLinkedTarget) this.linkedTarget.value = candidate ? '0' : '1';
        const proof = this.locationProofInput();
        if (proof) proof.value = candidate ? '' : (location.approvalProof ?? location.locationProof ?? '');
        const original = this.element?.closest?.('[data-trip-location-id]')?.querySelector?.('input[name$="[coordinateOriginal]"]');
        if (original) {
            const snapshot = {
                id: location.id ?? null,
                country: location.country ?? '',
                city: location.city ? { name: location.city, type: location.cityType || null } : null,
                street: location.street ?? '',
                house: location.house ?? '',
                enterprise: location.enterprise || null,
                latitude: location.latitude == null || location.latitude === '' ? null : Number(location.latitude),
                longitude: location.longitude == null || location.longitude === '' ? null : Number(location.longitude),
            };
            if (location.streetType) snapshot.streetType = location.streetType;
            original.value = candidate ? '' : JSON.stringify(snapshot);
        }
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
        const original = this.element?.closest?.('[data-trip-location-id]')?.querySelector?.('input[name$="[coordinateOriginal]"]');
        if (original) original.value = '';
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
