import { Controller } from '@hotwired/stimulus';

const addressFields = ['country', 'city', 'cityType', 'street', 'house', 'enterprise'];

export default class extends Controller {
    static targets = [...addressFields, 'locationId', 'searchInput', 'clearButton', 'selectedIndicator', 'manualDetails', 'manualIndicator'];
    static values = { card: Boolean };

    connect() {
        if (this.cardValue && this.hasManualDetailsTarget) this.manualDetailsTarget.open = false;
        this.refresh();
    }

    select(event) {
        const location = event.detail;
        this._restoringSelection = true;
        try {
            for (const field of addressFields) {
                const target = `has${field.charAt(0).toUpperCase() + field.slice(1)}Target`;
                if (!this[target]) continue;
                const input = this[`${field}Target`];
                input.value = location[field] ?? '';
                input.dispatchEvent(new Event('input', { bubbles: true }));
            }
        } finally {
            this._restoringSelection = false;
        }
        if (this.cardValue && this.hasManualDetailsTarget) this.manualDetailsTarget.open = false;
        this.refresh();
    }

    addCreated(location) {
        this.locationIdTarget.value = location.id ?? '';
        this.locationIdTarget.dispatchEvent(new Event('change', { bubbles: true }));
        this.select({ detail: location });
    }

    clear() {
        if (!this.cardValue) return;
        for (const field of ['locationId', ...addressFields]) {
            const input = this[`${field}Target`];
            input.value = '';
            input.dispatchEvent(new Event('input', { bubbles: true }));
            if (field === 'locationId') input.dispatchEvent(new Event('change', { bubbles: true }));
        }
        if (this.hasSearchInputTarget) this.searchInputTarget.value = '';
        if (this.hasManualDetailsTarget) this.manualDetailsTarget.open = true;
        this.refresh();
    }

    refresh(event) {
        if (event && !this._restoringSelection && this.isAddressField(event.target)) {
            if (this.hasLocationIdTarget) {
                this.locationIdTarget.value = '';
                this.locationIdTarget.dispatchEvent(new Event('change', { bubbles: true }));
            }
        }
        const hasCatalogSelection = this.hasLocationIdTarget && this.locationIdTarget.value !== '';
        if (this.hasSearchInputTarget && !hasCatalogSelection) {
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

        return addressFields.some((field) => this[`${field}Target`].value.trim() !== '');
    }
}
