import { Controller } from '@hotwired/stimulus';
import { showToast } from '../flash_toast.js';

/**
 * Явное сохранение точки справочника из карточки поездки. Открывается по кнопке
 * «Изменить точку»; без JS используется серверная форма в путевом листе.
 * После сохранения обновляет все поездки с этой точкой и подпись увиденных данных,
 * чтобы утверждение не требовало перезагрузки и потери введённых значений.
 */
export default class extends Controller {
    static targets = ['form', 'country', 'cityType', 'city', 'street', 'house', 'enterprise', 'latitude', 'longitude', 'receipt', 'proof', 'errorBox', 'conflictBox', 'conflictAddress'];

    connect() {
        this.element.querySelectorAll('[data-role="location-edit"]').forEach((trigger) => {
            trigger.hidden = !trigger.dataset.locationId || trigger.dataset.locationCanEdit !== 'true';
        });
    }

    open(event) {
        event.preventDefault();
        const anchor = event.currentTarget;
        const data = anchor.dataset;
        this.activeId = data.locationId ?? '';
        this.formTarget.action = data.updateUrl ?? '';
        this.fill({
            country: data.locationCountry ?? '',
            cityType: data.locationCityType ?? '',
            city: data.locationCity ?? '',
            street: data.locationStreet ?? '',
            house: data.locationHouse ?? '',
            enterprise: data.locationEnterprise ?? '',
            latitude: data.locationLatitude ?? '',
            longitude: data.locationLongitude ?? '',
        });
        this.originalAddress = this.address();
        if (this.hasReceiptTarget) this.receiptTarget.value = this.currentReceipt();
        if (this.hasProofTarget) this.proofTarget.value = data.locationProof ?? '';
        this.hideError();
        this.hideConflict();
        window.bootstrap?.Modal?.getOrCreateInstance(this.element.querySelector('#locationEditModal'))?.show();
    }

    async submit(event) {
        event.preventDefault();
        if (this.busy) return;
        this.busy = true;
        const submitButton = this.formTarget.querySelector('button[type="submit"]');
        if (submitButton) submitButton.disabled = true;
        try {
            const body = new FormData(this.formTarget);
            if (this.address() !== this.originalAddress) {
                body.set('location[latitude]', '');
                body.set('location[longitude]', '');
            }
            const response = await fetch(this.formTarget.action, {
                method: 'POST',
                headers: { 'X-Waybill-Async': '1', 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                body,
            });
            const envelope = await response.json().catch(() => null);
            const payload = envelope?.data ?? envelope;
            if (!response.ok || !payload || typeof payload.id !== 'string') {
                this.showError(envelope?.message ?? 'Не удалось сохранить точку. Попробуйте ещё раз.');
                const current = envelope?.current ?? payload?.current;
                if (current && typeof current.id === 'string') this.showConflict(current);
                else this.hideConflict();
                return;
            }
            this.hideConflict();
            this.apply(payload);
            const routes = this.element.dataset.destinationsUrl
                ? this.application.getControllerForElementAndIdentifier(this.element, 'route-destination-modal')
                : null;
            const refreshed = routes ? await routes.refreshRoutes() : true;
            window.bootstrap?.Modal?.getOrCreateInstance(this.element.querySelector('#locationEditModal'))?.hide();
            showToast('Точка маршрута сохранена.', 'success');
            if (refreshed === 'changed') showToast('Список направлений изменился. Выберите направления заново.', 'warning');
            else if (!refreshed) showToast('Точка сохранена, но список маршрутов не удалось обновить. Повторно откройте лист.', 'warning');
        } catch {
            this.showError('Не удалось сохранить точку. Проверьте связь и повторите.');
        } finally {
            this.busy = false;
            if (submitButton) submitButton.disabled = false;
        }
    }

    async retryWithCurrent(event) {
        event?.preventDefault?.();
        if (this.busy || !this.conflictLocation?.approvalProof) return;
        if (this.hasProofTarget) this.proofTarget.value = this.conflictLocation.approvalProof;
        this.hideConflict();
        await this.submit({ preventDefault() {} });
    }

    showConflict(location) {
        this.conflictLocation = location;
        if (this.hasConflictAddressTarget) this.conflictAddressTarget.textContent = location.title ?? '';
        if (this.hasConflictBoxTarget) this.conflictBoxTarget.classList.remove('d-none');
    }

    hideConflict() {
        this.conflictLocation = null;
        if (this.hasConflictAddressTarget) this.conflictAddressTarget.textContent = '';
        if (this.hasConflictBoxTarget) this.conflictBoxTarget.classList.add('d-none');
    }

    apply(location) {
        const id = location.id ?? this.activeId;
        const waybillForm = document.querySelector('[data-controller~="waybill-form"]');
        const waybill = waybillForm && this.application.getControllerForElementAndIdentifier(waybillForm, 'waybill-form');
        if (waybill?.initialLocationValue?.id === id) {
            waybill.initialLocationValue = { ...waybill.initialLocationValue, ...location };
        }
        for (const row of document.querySelectorAll('[data-trip-location-id]')) {
            if (row.dataset.tripLocationId !== id) continue;
            const destination = row.querySelector('[data-role="destination"]');
            if (destination) destination.textContent = location.title ?? location.street ?? '';
            const host = row.querySelector('[data-controller~="location-fields"]');
            if (!host) continue;
            this.application.getControllerForElementAndIdentifier(host, 'location-fields')?.applyLocation?.(location);
        }
        for (const trigger of document.querySelectorAll(`[data-location-id="${CSS.escape(id)}"]`)) {
            trigger.dataset.locationCountry = location.country ?? '';
            trigger.dataset.locationCityType = location.cityType ?? '';
            trigger.dataset.locationCity = location.city ?? '';
            trigger.dataset.locationStreet = location.street ?? '';
            trigger.dataset.locationHouse = location.house ?? '';
            trigger.dataset.locationEnterprise = location.enterprise ?? '';
            trigger.dataset.locationLatitude = location.latitude ?? '';
            trigger.dataset.locationLongitude = location.longitude ?? '';
            trigger.dataset.locationProof = location.approvalProof ?? location.locationProof ?? '';
        }
        for (const row of document.querySelectorAll(`[data-route-id="${CSS.escape(id)}"]`)) {
            row.dataset.routeProof = location.approvalProof ?? location.locationProof ?? '';
            for (const field of ['country', 'cityType', 'city', 'street', 'house', 'enterprise', 'latitude', 'longitude']) {
                const suffix = field.charAt(0).toUpperCase() + field.slice(1);
                row.dataset[`route${suffix}`] = location[field] ?? '';
            }
            const title = row.querySelector('.wb-route-title');
            if (title) title.textContent = location.enterprise || location.city || location.street || '';
            const address = row.querySelector('.wb-route-addr');
            if (address) address.textContent = location.title ?? '';
        }
        if (typeof location.receipt === 'string' && location.receipt !== '') {
            const receipt = document.querySelector('[data-role="locations-receipt"]');
            if (receipt) receipt.value = location.receipt;
            if (this.hasReceiptTarget) this.receiptTarget.value = location.receipt;
        }
        waybill?.refreshTrips?.(false);
    }

    currentReceipt() {
        return document.querySelector('[data-role="locations-receipt"]')?.value ?? '';
    }

    address() {
        return JSON.stringify(['country', 'cityType', 'city', 'street', 'house'].map((field) => {
            const target = `has${field.charAt(0).toUpperCase() + field.slice(1)}Target`;
            return this[target] ? this[`${field}Target`].value.trim() : '';
        }));
    }

    fill(values) {
        for (const [field, value] of Object.entries(values)) {
            const target = `has${field.charAt(0).toUpperCase() + field.slice(1)}Target`;
            if (this[target]) this[`${field}Target`].value = value ?? '';
        }
    }

    showError(message) {
        if (!this.hasErrorBoxTarget) return;
        this.errorBoxTarget.textContent = message;
        this.errorBoxTarget.classList.remove('d-none');
    }

    hideError() {
        if (!this.hasErrorBoxTarget) return;
        this.errorBoxTarget.textContent = '';
        this.errorBoxTarget.classList.add('d-none');
    }
}
