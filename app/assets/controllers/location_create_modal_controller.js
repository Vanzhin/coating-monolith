import { Controller } from '@hotwired/stimulus';
import { withPending } from '../pending';

export default class extends Controller {
    static targets = ['country', 'city', 'cityType', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude', 'addressFields', 'errorBox', 'title', 'searchPanel', 'formPanel', 'searchInput', 'createButton', 'backButton', 'submitButton'];

    addressFields() {
        return this.application.getControllerForElementAndIdentifier(this.addressFieldsTarget, 'location-fields');
    }

    connect() {
        this._modalElement = this.element.querySelector('#locationCreateModal');
        this._onShown = () => {
            this._modalShown = true;
            this._openPickerSearch();
        };
        this._onHide = () => {
            this._generation = (this._generation || 0) + 1;
            this._pickerOpening = false;
            this.application?.getControllerForElementAndIdentifier(this.searchInputTarget, 'typeahead')?.cancelSearch();
        };
        this._onHidden = () => {
            this._modalShown = false;
            this._generation = (this._generation || 0) + 1;
        };
        this._modalElement?.addEventListener('shown.bs.modal', this._onShown);
        this._modalElement?.addEventListener('hide.bs.modal', this._onHide);
        this._modalElement?.addEventListener('hidden.bs.modal', this._onHidden);
    }

    disconnect() {
        this._generation = (this._generation || 0) + 1;
        this._modalElement?.removeEventListener('shown.bs.modal', this._onShown);
        this._modalElement?.removeEventListener('hide.bs.modal', this._onHide);
        this._modalElement?.removeEventListener('hidden.bs.modal', this._onHidden);
    }

    open(_query, requester) {
        this._generation = (this._generation || 0) + 1;
        this._requester = requester || null;
        this._resetForm();
        this._showCreatePanel(false);
        this._modal().show();
        setTimeout(() => this.cityTarget.focus(), 200);
    }

    openPicker(requester) {
        this._generation = (this._generation || 0) + 1;
        this._requester = requester;
        this._resetForm();
        this.application?.getControllerForElementAndIdentifier(this.searchInputTarget, 'typeahead')?.cancelSearch();
        this.searchInputTarget.value = '';
        this._showSearchPanel();
        this._pickerOpening = true;
        if (this._modalShown) this._openPickerSearch();
        else this._modal().show();
    }

    _openPickerSearch() {
        if (!this._pickerOpening || this.searchPanelTarget.hidden) return;
        this._pickerOpening = false;
        this.searchInputTarget.dispatchEvent(new Event('input', { bubbles: true }));
        this.searchInputTarget.focus();
    }

    showCreate(event) {
        if (event?.type === 'typeahead:create' && event.target !== this.searchInputTarget) return;
        this.application?.getControllerForElementAndIdentifier(this.searchInputTarget, 'typeahead')?.cancelSearch();
        this._showCreatePanel(true);
        this.cityTarget.focus();
    }

    showSearch() {
        // Возврат к поиску создаёт новое состояние: ответ сохранения старой формы больше не применим.
        this._generation = (this._generation || 0) + 1;
        this._showSearchPanel();
        this.searchInputTarget.focus();
    }

    selectLocation(event) {
        if (!this._requester || this.searchPanelTarget.hidden || event.target !== this.searchInputTarget) return;
        if (event.detail?.source === 'dadata') {
            this.addressFields().fillSuggestion(event.detail);
            this._showCreatePanel(true);
            const firstMissing = ['country', 'cityType', 'city', 'street', 'house']
                .find(field => !this[`${field}Target`].value.trim());
            this[`${firstMissing ?? 'city'}Target`].focus();
            return;
        }
        this._requester.addCreated(event.detail);
        this._modal().hide();
    }

    async submit() {
        if (this._submitting) return;
        this._hideError();
        if (!this._requester || !this._requester.createUrlValue) {
            this._showError('Не удалось определить адрес создания.');
            return;
        }
        const requester = this._requester;
        const generation = this._generation;

        return withPending(this.submitButtonTarget, async () => {
            this._submitting = true;
            try {
                if (!await this.addressFields().ensureCoordinates() || generation !== this._generation || requester.element?.isConnected === false) return;
                const body = { _token: this.element?.dataset?.quickToken ?? '' };
                for (const [field, value] of Object.entries(this.addressFields().read())) body[field] = value.trim();
                const response = await fetch(this._requester.createUrlValue, {
                    method: 'POST', credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify(body),
                });
                const json = await response.json();
                if (generation !== this._generation || requester.element?.isConnected === false) return;
                if (response.status === 201) {
                    if (Object.entries(this.addressFields().read()).some(([field, value]) => value.trim() !== body[field])) {
                        this._showError('Данные изменились во время сохранения. Найдите созданную точку или повторите ввод.');
                        return;
                    }
                    requester.addCreated(json.data ?? json);
                    this._modal().hide();
                    return;
                }
                this._showError(json.message || 'Не удалось создать адрес.');
            } catch (error) {
                if (generation !== this._generation) return;
                this._showError('Сетевая ошибка. Попробуйте ещё раз.');
            } finally {
                this._submitting = false;
            }
        });
    }

    _resetForm() {
        this._hideError();
        this.addressFields().fill({ country: 'Россия', cityType: this.cityTypeTarget.dataset.defaultCityType });
    }

    _showSearchPanel() {
        this._hideError();
        this.titleTarget.textContent = 'Найти или создать адрес';
        this.searchPanelTarget.hidden = false;
        this.formPanelTarget.hidden = true;
        this.createButtonTarget.hidden = false;
        this.backButtonTarget.hidden = true;
        this.submitButtonTarget.hidden = true;
    }

    _showCreatePanel(withBack) {
        this._pickerOpening = false;
        this.titleTarget.textContent = 'Новый адрес';
        this.searchPanelTarget.hidden = true;
        this.formPanelTarget.hidden = false;
        this.createButtonTarget.hidden = true;
        this.backButtonTarget.hidden = !withBack;
        this.submitButtonTarget.hidden = false;
    }

    _showError(message) {
        this.errorBoxTarget.classList.remove('d-none');
        this.errorBoxTarget.textContent = message;
    }

    _hideError() {
        this.errorBoxTarget.classList.add('d-none');
        this.errorBoxTarget.textContent = '';
    }

    _modal() {
        return window.bootstrap.Modal.getOrCreateInstance(document.getElementById('locationCreateModal'));
    }
}
