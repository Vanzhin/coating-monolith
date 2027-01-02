import { Controller } from '@hotwired/stimulus';
import { withPending } from '../pending';
import { showToast } from '../flash_toast.js';
import { conflictValues } from '../location_conflict.js';

/**
 * Явное сохранение точки справочника из карточки поездки. Открывается по кнопке
 * «Изменить точку»; без JS используется серверная страница редактирования.
 * После сохранения сообщает результат вызывающему контексту.
 */
export default class extends Controller {
    static targets = ['form', 'addressFields', 'proof', 'errorBox', 'conflictBox', 'conflictAddress', 'conflictProposed', 'submit'];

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

    /** Открывает редактор из любого контекста с данными выбранной точки. */
    openLocation(data) {
        if (this.busy) return;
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
        if (this.hasProofTarget) this.proofTarget.value = data.locationProof ?? '';
        this.hideError();
        this.hideConflict();
        window.bootstrap?.Modal?.getOrCreateInstance(this.element.querySelector('#locationEditModal'))?.show();
    }

    async submit(event, confirmation = null) {
        event.preventDefault();
        if (this.busy) return;
        return withPending(this.submitTarget, async () => {
            this.busy = true;
            let controls = [];
            try {
                const fields = this.application.getControllerForElementAndIdentifier(this.addressFieldsTarget, 'location-fields');
                if (!await fields.ensureCoordinates()) return;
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
                if (!response.ok || !payload || payload.id !== this.activeId) {
                    this.showError(envelope?.message ?? 'Не удалось сохранить адрес. Попробуйте ещё раз.');
                    const current = envelope?.current ?? payload?.current;
                    const proposed = envelope?.proposed ?? payload?.proposed;
                    const resultProof = envelope?.reviewResultProof ?? payload?.reviewResultProof;
                    if (current && typeof current.id === 'string' && proposed && resultProof) this.showConflict(current, proposed, resultProof);
                    else this.hideConflict();
                    return;
                }
                this.hideConflict();
                this.dispatch('saved', { detail: { location: payload } });
                this.allowModalHide = true;
                try {
                    window.bootstrap?.Modal?.getOrCreateInstance(this.element.querySelector('#locationEditModal'))?.hide();
                } finally {
                    this.allowModalHide = false;
                }
                showToast('Адрес сохранён.', 'success');
            } catch {
                this.showError('Не удалось сохранить адрес. Проверьте связь и повторите.');
            } finally {
                this.busy = false;
                for (const [control, disabled] of controls) control.disabled = disabled;
            }
        });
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
