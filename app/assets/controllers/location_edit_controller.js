import { Controller } from '@hotwired/stimulus';
import { showToast } from '../flash_toast.js';
import { conflictValues } from '../location_conflict.js';

/**
 * Явное сохранение точки справочника из карточки поездки. Открывается по кнопке
 * «Изменить точку»; без JS используется серверная форма в путевом листе.
 * После сохранения обновляет все поездки с этой точкой и подпись увиденных данных,
 * чтобы утверждение не требовало перезагрузки и потери введённых значений.
 */
export default class extends Controller {
    static targets = ['form', 'addressFields', 'receipt', 'proof', 'errorBox', 'conflictBox', 'conflictAddress', 'conflictProposed'];

    connect() {
        this.modal = this.element.querySelector('#locationEditModal');
        this.onModalHide = (event) => {
            if (this.busy && !this.allowModalHide) event.preventDefault();
        };
        this.modal?.addEventListener('hide.bs.modal', this.onModalHide);
        this.element.querySelectorAll('[data-role="location-edit"]').forEach((trigger) => {
            trigger.hidden = !trigger.dataset.locationId || trigger.dataset.locationCanEdit !== 'true';
        });
    }

    disconnect() {
        this.modal?.removeEventListener('hide.bs.modal', this.onModalHide);
    }

    open(event) {
        event.preventDefault();
        if (this.busy) return;
        const anchor = event.currentTarget;
        const data = anchor.dataset;
        this.activeId = data.locationId ?? '';
        this.formTarget.action = data.updateUrl ?? '';
        this.application.getControllerForElementAndIdentifier(this.addressFieldsTarget, 'location-fields').fill({
            country: data.locationCountry ?? '',
            cityType: data.locationCityType ?? '',
            city: data.locationCity ?? '',
            streetType: data.locationStreetType ?? '',
            street: data.locationStreet ?? '',
            house: data.locationHouse ?? '',
            enterprise: data.locationEnterprise ?? '',
            latitude: data.locationLatitude ?? '',
            longitude: data.locationLongitude ?? '',
        });
        this.originalLocation = { id: this.activeId, ...this.application.getControllerForElementAndIdentifier(this.addressFieldsTarget, 'location-fields').read() };
        if (this.hasReceiptTarget) this.receiptTarget.value = this.currentReceipt();
        if (this.hasProofTarget) this.proofTarget.value = data.locationProof ?? '';
        this.hideError();
        this.hideConflict();
        window.bootstrap?.Modal?.getOrCreateInstance(this.element.querySelector('#locationEditModal'))?.show();
    }

    async submit(event, confirmation = null) {
        event.preventDefault();
        if (this.busy) return;
        this.busy = true;
        let controls = [];
        try {
            const body = new FormData(this.formTarget);
            body.set('originalLocation', JSON.stringify(this.originalLocation));
            if (confirmation !== null) {
                body.set('reviewProof', confirmation.proof);
                body.set('reviewResultProof', confirmation.resultProof);
            }
            controls = Array.from(this.formTarget.querySelectorAll('input, select, textarea, button'), (control) => [control, control.disabled]);
            for (const [control] of controls) control.disabled = true;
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
                const proposed = envelope?.proposed ?? payload?.proposed;
                const resultProof = envelope?.reviewResultProof ?? payload?.reviewResultProof;
                if (current && typeof current.id === 'string' && proposed && resultProof) this.showConflict(current, proposed, resultProof);
                else this.hideConflict();
                return;
            }
            this.hideConflict();
            this.apply(payload);
            const routes = this.element.dataset.destinationsUrl
                ? this.application.getControllerForElementAndIdentifier(this.element, 'route-destination-modal')
                : null;
            const refreshed = routes ? await routes.refreshRoutes() : true;
            this.allowModalHide = true;
            try {
                window.bootstrap?.Modal?.getOrCreateInstance(this.element.querySelector('#locationEditModal'))?.hide();
            } finally {
                this.allowModalHide = false;
            }
            showToast('Точка маршрута сохранена.', 'success');
            if (refreshed === 'changed') showToast('Список направлений изменился. Выберите направления заново.', 'warning');
            else if (!refreshed) showToast('Точка сохранена, но список маршрутов не удалось обновить. Повторно откройте лист.', 'warning');
        } catch {
            this.showError('Не удалось сохранить точку. Проверьте связь и повторите.');
        } finally {
            this.busy = false;
            for (const [control, disabled] of controls) control.disabled = disabled;
        }
    }

    async retryWithCurrent(event) {
        event?.preventDefault?.();
        if (this.busy || !this.conflictLocation?.approvalProof || !this.conflictResultProof) return;
        const proposed = conflictValues(this.application.getControllerForElementAndIdentifier(this.addressFieldsTarget, 'location-fields').read());
        if (proposed !== this.conflictInput) {
            this.hideConflict();
            this.showError('Введённые данные изменились. Сохраните их снова, чтобы проверить актуальный результат.');
            return;
        }
        await this.submit({ preventDefault() {} }, { proof: this.conflictLocation.approvalProof, resultProof: this.conflictResultProof });
    }

    showConflict(location, proposed, resultProof) {
        this.conflictLocation = location;
        this.conflictResultProof = resultProof;
        if (this.hasConflictAddressTarget) this.conflictAddressTarget.textContent = conflictValues(location);
        this.conflictInput = conflictValues(this.application.getControllerForElementAndIdentifier(this.addressFieldsTarget, 'location-fields').read());
        this.conflictProposed = conflictValues(proposed);
        if (this.hasConflictProposedTarget) this.conflictProposedTarget.textContent = this.conflictProposed;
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
        const preservedRows = new Set();
        for (const row of document.querySelectorAll('[data-trip-location-id]')) {
            if (row.dataset.tripLocationId !== id) continue;
            const host = row.querySelector('[data-controller~="location-fields"]');
            const fields = host && this.application.getControllerForElementAndIdentifier(host, 'location-fields');
            if (this.hasPendingInput(row, fields)) {
                preservedRows.add(row);
                continue;
            }
            const destination = row.querySelector('[data-role="destination"]');
            if (destination) destination.textContent = location.title ?? location.street ?? '';
            if (!host) continue;
            fields?.applyLocation?.(location);
        }
        for (const trigger of document.querySelectorAll(`[data-location-id="${CSS.escape(id)}"]`)) {
            if (preservedRows.has(trigger.closest?.('[data-trip-location-id]'))) continue;
            trigger.dataset.locationCountry = location.country ?? '';
            trigger.dataset.locationCityType = location.cityType ?? '';
            trigger.dataset.locationCity = location.city ?? '';
            trigger.dataset.locationStreetType = location.streetType ?? '';
            trigger.dataset.locationStreet = location.street ?? '';
            trigger.dataset.locationHouse = location.house ?? '';
            trigger.dataset.locationEnterprise = location.enterprise ?? '';
            trigger.dataset.locationLatitude = location.latitude ?? '';
            trigger.dataset.locationLongitude = location.longitude ?? '';
            trigger.dataset.locationProof = location.approvalProof ?? location.locationProof ?? '';
        }
        for (const row of document.querySelectorAll(`[data-route-id="${CSS.escape(id)}"]`)) {
            row.dataset.routeProof = location.approvalProof ?? location.locationProof ?? '';
            for (const field of ['country', 'cityType', 'city', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude']) {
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
        if (preservedRows.size) showToast('В некоторых поездках сохранён незавершённый ввод. Проверьте их перед утверждением.', 'warning');
    }

    hasPendingInput(row, fields) {
        const original = row.querySelector('input[name$="[coordinateOriginal]"]')?.value;
        if (!original || !fields?.read) return true;
        try {
            const snapshot = JSON.parse(original);
            const proof = fields.locationProofInput?.()?.value;
            if (!proof || proof !== this.proofTarget?.value || snapshot.id !== row.dataset.tripLocationId) return true;
            const values = fields.read();
            const expected = { ...snapshot, city: snapshot.city?.name, cityType: snapshot.city?.type };
            return Object.entries(values).some(([field, value]) => {
                const previous = expected[field] ?? '';
                if (field === 'latitude' || field === 'longitude') {
                    return value === '' || previous === '' ? value !== String(previous) : Number(value) !== Number(previous);
                }
                return String(value ?? '') !== String(previous);
            });
        } catch {
            return true;
        }
    }

    currentReceipt() {
        return document.querySelector('[data-role="locations-receipt"]')?.value ?? '';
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
