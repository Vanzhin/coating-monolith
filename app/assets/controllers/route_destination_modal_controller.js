import { Controller } from '@hotwired/stimulus';
import { showToast } from '../flash_toast.js';
import { updateLocationRouteState } from '../location_card.js';
import { formatDestinationSelection } from './destination_selection_controller.js';

/**
 * Одна модалка «Новая точка» / «Редактирование точки» для «Моих маршрутов».
 * В режиме редактирования поля уже заполнены адресом точки, скрытый index
 * указывает, какую точку обновить (пусто — создание новой).
 *
 * Создание/редактирование/удаление точки при работающем JS идёт асинхронно
 * в существующие endpoints без перезагрузки основной формы листа: сервер
 * возвращает актуальный фрагмент списка, новый отпечаток и счётчики.
 */
export default class extends Controller {
    static values = { draft: Boolean };
    static targets = ['modal', 'title', 'submit', 'index', 'country', 'cityType', 'city', 'street', 'house', 'enterprise', 'latitude', 'longitude', 'distance', 'distanceField', 'selected', 'list', 'count', 'locationProof', 'receipt', 'conflictBox', 'conflictAddress', 'draftCards', 'draftFields', 'draftFieldsTemplate', 'draftCardTemplate', 'baseCard', 'baseFields'];

    connect() {
        this.busy = false;
        if (this.draftValue && window.bootstrap?.Modal) {
            this.renderDraftCards();
            this.renderBaseCard();
        }
        this.deleteForm = this.element.querySelector('#deleteModal form[data-role="confirm-form"]');
        this.deleteModal = this.element.querySelector('#deleteModal');
        this.onDelete = (event) => this.remove(event);
        this.deleteHint = this.deleteModal?.querySelector('.modal-body p');
        this.defaultDeleteHint = this.deleteHint?.textContent ?? '';
        this.onDeleteOpen = (event) => {
            const trigger = event.relatedTarget;
            this.deleteLocationId = trigger?.dataset.bsLocationId ?? '';
            this.deleteTripTrigger = trigger?.hasAttribute('data-waybill-delete-trip') ? trigger : null;
            this.deleteDraftTrigger = this.draftValue && trigger?.hasAttribute('data-draft-destination-delete') ? trigger : null;
            if (this.deleteHint) this.deleteHint.textContent = this.deleteTripTrigger || this.deleteDraftTrigger
                ? (this.deleteDraftTrigger ? 'Направление будет удалено при сохранении профиля.' : 'Поездка будет удалена при сохранении черновика.')
                : this.defaultDeleteHint;
        };
        this.deleteForm?.addEventListener('submit', this.onDelete);
        this.deleteModal?.addEventListener('show.bs.modal', this.onDeleteOpen);
    }

    disconnect() {
        this.deleteForm?.removeEventListener('submit', this.onDelete);
        this.deleteModal?.removeEventListener('show.bs.modal', this.onDeleteOpen);
    }

    /** Добавление уже выбранной в поездке точки в «Мои маршруты»: расстояние вводится отдельно. */
    addLocation(event) {
        this.useCurrentSnapshot();
        const data = event.currentTarget.dataset;
        this.fill({
            country: data.routeCountry ?? '',
            cityType: data.routeCityType ?? '',
            city: data.routeCity ?? '',
            street: data.routeStreet ?? '',
            house: data.routeHouse ?? '',
            enterprise: data.routeEnterprise ?? '',
            latitude: data.routeLatitude ?? '',
            longitude: data.routeLongitude ?? '',
            distance: '',
            index: '',
        }, 'Новая точка', 'Добавить точку');
        this.setCatalogId(data.routeId ?? '');
        this.setLocationProof(data.routeProof ?? '');
        this.hideConflict();
        if (this.hasSelectedTarget) this.selectedTarget.hidden = false;
    }

    create() {
        this.setBaseMode(false);
        this.useCurrentSnapshot();
        this.fill({
            country: 'Россия', cityType: this.cityTypeTarget.dataset.defaultCityType, city: '', street: '', house: '', enterprise: '',
            latitude: '', longitude: '', distance: '', index: '',
        }, 'Новая точка', 'Добавить точку');
        this.setCatalogId('');
        this.setLocationProof('');
        this.hideConflict();
    }

    openDraft(event) {
        if (!this.draftValue || !window.bootstrap?.Modal) return;
        event.preventDefault();
        this.draftRow = null;
        this.create();
    }

    editDraft(event) {
        if (event.target.closest('.dropdown') && event.currentTarget.classList.contains('wb-route-row')) return;
        if (event.type === 'keydown' && event.key === ' ') event.preventDefault();
        this.setBaseMode(false);
        const card = event.currentTarget.closest('.wb-route-row');
        this.draftRow = this.draftFieldsTargets.find((row) => row.dataset.draftKey === card?.dataset.draftKey);
        if (!this.draftRow) return;
        const values = {};
        for (const field of ['country', 'cityType', 'city', 'street', 'house', 'enterprise', 'distance']) {
            values[field] = this.draftInput(this.draftRow, field)?.value ?? '';
        }
        values.latitude = '';
        values.longitude = '';
        this.fill(values, 'Редактирование точки', 'Сохранить');
        this.setCatalogId(this.draftInput(this.draftRow, 'id')?.value ?? '');
        this.setLocationProof(this.draftInput(this.draftRow, 'locationProof')?.value ?? '');
        this.hideConflict();
    }

    draftInput(row, field) {
        return row.querySelector(`[name$="[${field}]"]${field === 'id' ? '[data-location-fields-target="locationId"]' : ''}`);
    }

    setBaseMode(base) {
        this.baseMode = base;
        if (this.hasDistanceFieldTarget) this.distanceFieldTarget.hidden = base;
        if (this.hasDistanceTarget) this.distanceTarget.required = !base;
    }

    renderBaseCard() {
        if (!this.hasBaseCardTarget || !this.hasBaseFieldsTarget) return;
        const value = (field) => this.draftInput(this.baseFieldsTarget, field)?.value.trim() ?? '';
        this.baseCardTarget.querySelector('.wb-route-title').textContent = value('enterprise') || value('city') || value('street') || 'Базовая точка';
        this.baseCardTarget.querySelector('.wb-route-addr').textContent = ['country', 'city', 'street', 'house'].map(value).filter(Boolean).join(', ');
        this.baseCardTarget.hidden = false;
        this.baseFieldsTarget.hidden = true;
    }

    editBase(event) {
        if (event.type === 'keydown' && event.key === ' ') event.preventDefault();
        this.setBaseMode(true);
        const values = {};
        for (const field of ['country', 'cityType', 'city', 'street', 'house', 'enterprise']) {
            values[field] = this.draftInput(this.baseFieldsTarget, field)?.value ?? '';
        }
        this.fill({ ...values, latitude: '', longitude: '', distance: '', index: '' }, 'Базовая точка', 'Сохранить');
        this.setCatalogId(this.draftInput(this.baseFieldsTarget, 'id')?.value ?? '');
        this.setLocationProof(this.draftInput(this.baseFieldsTarget, 'locationProof')?.value ?? '');
        this.hideConflict();
    }

    renderDraftCards() {
        if (!this.hasDraftCardsTarget) return;
        this.draftCardsTarget.hidden = false;
        this.draftCardsTarget.replaceChildren();
        const empty = this.element.querySelector('#driver-destinations > .wb-empty');
        if (empty) empty.classList.toggle('d-none', this.draftFieldsTargets.length > 0);
        const count = this.element.querySelector('#driver-destinations .wb-sec-count');
        if (count) count.textContent = this.draftFieldsTargets.length;
        this.draftFieldsTargets.forEach((row) => {
            row.hidden = true;
            row.dataset.draftKey = this.draftInput(row, 'distance').name.match(/^destinations\[([^\]]+)\]/)[1];
            const card = this.draftCardTemplateTarget.content.firstElementChild.cloneNode(true);
            card.dataset.draftKey = row.dataset.draftKey;
            const value = (field) => this.draftInput(row, field)?.value.trim() ?? '';
            card.querySelector('.wb-route-title').textContent = value('enterprise') || value('city') || value('street') || 'Новая точка';
            card.querySelector('.wb-route-addr').textContent = ['country', 'city', 'street', 'house'].map(value).filter(Boolean).join(', ');
            card.querySelector('.wb-route-km').textContent = `${value('distance')} км`;
            this.draftCardsTarget.append(card);
        });
    }

    saveDraft() {
        if (this.baseMode) {
            for (const field of ['country', 'cityType', 'city', 'street', 'house', 'enterprise']) {
                const input = this.draftInput(this.baseFieldsTarget, field);
                if (input) input.value = this[`${field}Target`].value;
            }
            const id = this.draftInput(this.baseFieldsTarget, 'id');
            if (id) id.value = this.modalTarget.querySelector('input[name="id"]')?.value ?? '';
            const proof = this.draftInput(this.baseFieldsTarget, 'locationProof');
            if (proof) proof.value = this.locationProofTarget.value;
            this.renderBaseCard();
            window.bootstrap.Modal.getOrCreateInstance(this.modalTarget).hide();
            return;
        }
        if (!this.draftRow) {
            const keys = this.draftFieldsTargets.map((row) => Number(row.dataset.draftKey)).filter(Number.isSafeInteger);
            const key = keys.length ? Math.max(...keys) + 1 : 0;
            const template = document.createElement('template');
            template.innerHTML = this.draftFieldsTemplateTarget.innerHTML.replaceAll('__INDEX__', String(key));
            this.draftRow = template.content.firstElementChild;
            this.element.querySelector('#driver-destinations').append(this.draftRow);
        }
        for (const field of ['country', 'cityType', 'city', 'street', 'house', 'enterprise', 'distance']) {
            const input = this.draftInput(this.draftRow, field);
            if (input) input.value = this[`${field}Target`].value;
        }
        const id = this.draftInput(this.draftRow, 'id');
        if (id) id.value = this.modalTarget.querySelector('input[name="id"]')?.value ?? '';
        const proof = this.draftInput(this.draftRow, 'locationProof');
        if (proof) proof.value = this.locationProofTarget.value;
        this.renderDraftCards();
        window.bootstrap.Modal.getOrCreateInstance(this.modalTarget).hide();
    }

    rowEdit(event) {
        if (event.target.closest('.dropdown')) return;
        if (event.type === 'keydown' && event.key === ' ') event.preventDefault?.();
        this.edit(event);
    }

    edit(event) {
        this.useCurrentSnapshot();
        const data = event.currentTarget.dataset;
        this.fill({
            country: data.routeCountry ?? '',
            cityType: data.routeCityType ?? '',
            city: data.routeCity ?? '',
            street: data.routeStreet ?? '',
            house: data.routeHouse ?? '',
            enterprise: data.routeEnterprise ?? '',
            latitude: data.routeLatitude ?? '',
            longitude: data.routeLongitude ?? '',
            distance: data.routeDistance ?? '',
            index: data.routeIndex ?? '',
        }, 'Редактирование точки', 'Сохранить');
        this.setCatalogId(data.routeId ?? '');
        this.setLocationProof(data.routeProof ?? '');
        this.hideConflict();
    }

    setCatalogId(value) {
        const hidden = this.modalTarget?.querySelector?.('input[name="id"]');
        if (hidden) hidden.value = value ?? '';
    }

    setLocationProof(value) {
        if (this.hasLocationProofTarget) this.locationProofTarget.value = value ?? '';
    }

    showConflict(location, signature) {
        this.conflict = { location, signature };
        if (this.hasConflictAddressTarget) this.conflictAddressTarget.textContent = location.title ?? '';
        if (this.hasConflictBoxTarget) this.conflictBoxTarget.classList.remove('d-none');
    }

    hideConflict() {
        this.conflict = null;
        if (this.hasConflictAddressTarget) this.conflictAddressTarget.textContent = '';
        if (this.hasConflictBoxTarget) this.conflictBoxTarget.classList.add('d-none');
    }

    async retryWithCurrent(event) {
        event?.preventDefault?.();
        if (this.busy || !this.conflict?.location?.approvalProof || !this.conflict.signature) return;
        this.setLocationProof(this.conflict.location.approvalProof);
        const signature = this.modalTarget?.querySelector?.('input[name="snapshotSignature"]');
        if (signature) signature.value = this.conflict.signature;
        this.hideConflict();
        const form = this.modalTarget?.querySelector?.('form');
        if (form) await this.send(form, this.modalTarget);
    }

    useCurrentSnapshot() {
        const input = this.modalTarget?.querySelector?.('input[name="snapshotSignature"]');
        if (input) input.value = this.element?.dataset.destinationCurrentSignature ?? '';
    }

    select(event) {
        if (event.target && event.target.id !== 'route-search') return;
        const location = event.detail ?? {};
        this.fill({
            country: location.country ?? '',
            cityType: location.cityType ?? '',
            city: location.city ?? '',
            street: location.street ?? '',
            house: location.house ?? '',
            enterprise: location.enterprise ?? '',
            latitude: location.latitude ?? '',
            longitude: location.longitude ?? '',
        }, null, null, true);
        this.setLocationProof(location.approvalProof ?? location.locationProof ?? '');
        if (this.hasSelectedTarget) this.selectedTarget.hidden = false;
    }

    searchChanged(event) {
        if (event.target.name !== 'id' || event.target.value || !this.modalTarget.contains(event.target)) return;
        this.setLocationProof('');
        if (this.hasSelectedTarget) this.selectedTarget.hidden = true;
    }

    createFromSearch(event) {
        if (event.target?.id !== 'route-search') return;
        showToast('Укажите адрес в отдельных полях. Поисковый запрос не переносится в адрес.', 'info');
        this.cityTarget.focus();
    }

    manualInput(event) {
        if (!['country', 'cityType', 'city', 'street', 'house', 'enterprise'].some(field => this[`${field}Target`] === event.target)) return;
        this.searchController()?.acceptManualInput();
    }

    searchController() {
        const search = this.modalTarget?.querySelector?.('#route-search');
        return search ? this.application?.getControllerForElementAndIdentifier(search, 'typeahead') : null;
    }

    preventBusyHide(event) {
        if (this.busy && event.target === this.modalTarget) event.preventDefault();
    }

    fill(values, title, submit, keepHint = false) {
        for (const [field, value] of Object.entries(values)) {
            const target = `has${field.charAt(0).toUpperCase() + field.slice(1)}Target`;
            if (this[target]) this[`${field}Target`].value = value ?? '';
        }
        if (title && this.hasTitleTarget) this.titleTarget.textContent = title;
        if (submit && this.hasSubmitTarget) this.submitTarget.textContent = submit;
        if (this.hasSelectedTarget && !keepHint) this.selectedTarget.hidden = true;
        if (!keepHint) {
            this.searchController()?.acceptManualInput();
            const search = this.modalTarget?.querySelector?.('#route-search');
            if (search) search.value = ['country', 'city', 'street', 'house', 'enterprise'].map(field => values[field] ?? '').filter(Boolean).join(', ');
        }
        this.originalAddress = this.address();
        window.bootstrap?.Modal?.getOrCreateInstance(this.modalTarget)?.show();
    }

    async submit(event) {
        event.preventDefault();
        if (this.searchController()?.ensureSelection() === false) return;
        if (this.draftValue) {
            this.saveDraft();
            return;
        }
        await this.send(event.currentTarget, this.modalTarget);
    }

    async remove(event) {
        event.preventDefault();
        if (this.deleteDraftTrigger) {
            const trigger = this.deleteDraftTrigger;
            this.deleteDraftTrigger = null;
            const card = trigger.isConnected ? trigger.closest('.wb-route-row') : null;
            if (card) {
                this.draftFieldsTargets.find((row) => row.dataset.draftKey === card.dataset.draftKey)?.remove();
                this.renderDraftCards();
            }
            window.bootstrap?.Modal?.getOrCreateInstance(this.deleteModal)?.hide();
            return;
        }
        if (this.deleteTripTrigger) {
            const trigger = this.deleteTripTrigger;
            this.deleteTripTrigger = null;
            const form = trigger.isConnected && trigger.closest('[data-controller~="waybill-form"]');
            const waybill = form && this.application.getControllerForElementAndIdentifier(form, 'waybill-form');
            if (waybill) waybill.remove({ currentTarget: trigger, params: { kind: 'trip' } });
            window.bootstrap?.Modal?.getOrCreateInstance(this.deleteModal)?.hide();
            return;
        }
        await this.send(event.currentTarget, document.getElementById('deleteModal'));
    }

    async send(form, modal) {
        if (this.busy) return;
        if (modal === this.modalTarget && this.searchController()?.ensureSelection() === false) return;
        const mainForm = this.hasListTarget ? this.listTarget.closest('form') : null;
        const selectionSignature = mainForm?.querySelector('input[name="destinationSnapshotSignature"]');
        if (selectionSignature && selectionSignature.value !== this.element.dataset.destinationCurrentSignature) {
            showToast('Список направлений изменился. Выберите направления заново перед изменением точки.', 'warning');
            return;
        }
        this.busy = true;
        const fillButton = this.element.querySelector('button[name="action"][value="fill_route"]');
        const wasDisabled = fillButton?.disabled;
        if (fillButton) fillButton.disabled = true;
        if (this.hasReceiptTarget) this.receiptTarget.value = mainForm?.querySelector('[data-role="locations-receipt"]')?.value ?? '';
        const selectionState = this.selectionState();
        const requestSignature = this.element.dataset.destinationCurrentSignature ?? '';
        let controls = [];
        try {
            const data = this.formData(form);
            if (modal === this.modalTarget) {
                this.searchController()?.cancelSearch();
                controls = Array.from(modal.querySelectorAll?.('input, select, textarea, button') ?? [], control => [control, control.disabled]);
                for (const [control] of controls) control.disabled = true;
            }
            if (modal?.id === 'deleteModal' && this.deleteLocationId) {
                data.set('snapshotSignature', this.element.dataset.destinationCurrentSignature ?? '');
            }
            const response = await fetch(form.action, {
                method: 'POST',
                headers: { 'X-Waybill-Async': '1', 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                body: data,
            });
            const payload = await response.json().catch(() => null);
            if (!response.ok && response.status < 500 && payload?.result === 'error' && typeof payload.message === 'string') {
                showToast(payload.message, 'danger');
                if (payload.data?.current?.id && typeof payload.data?.signature === 'string' && payload.data.signature !== '') {
                    this.showConflict(payload.data.current, payload.data.signature);
                }
                return;
            }
            if (!response.ok || payload?.result !== 'success' || !this.validResult(payload.data)) {
                await this.recover();
                return;
            }
            const selectionChanged = selectionState !== this.selectionState()
                || requestSignature !== (this.element.dataset.destinationCurrentSignature ?? '');
            this.hideConflict();
            const requiresSelection = this.applyResult(payload.data, selectionChanged);
            this.useCurrentSnapshot();
            this.busy = false;
            window.bootstrap?.Modal?.getOrCreateInstance(modal)?.hide();
            if (selectionChanged || requiresSelection) {
                showToast('Список направлений изменился во время сохранения. Проверьте его и выберите направления заново.', 'warning');
            } else {
                showToast('Мои маршруты обновлены.', 'success');
            }
        } catch (error) {
            await this.recover();
        } finally {
            for (const [control, disabled] of controls) control.disabled = disabled;
            this.busy = false;
            if (fillButton) fillButton.disabled = wasDisabled;
        }
    }

    async recover() {
        const refreshed = await this.refreshRoutes();
        showToast(refreshed === 'changed'
            ? 'Результат изменения неизвестен. Список изменился: проверьте точки и выберите направления заново.'
            : refreshed
                ? 'Результат изменения неизвестен. Список обновлён из профиля — проверьте результат.'
                : 'Не удалось подтвердить сохранение и обновить список. Повторно откройте точку после восстановления связи.', 'warning');
    }

    async refreshRoutes() {
        try {
            const url = this.element.dataset.destinationsUrl;
            if (!url) return false;
            const snapshot = this.element.dataset.destinationCurrentSignature ?? '';
            const selectionState = this.selectionState();
            const selectionSignature = this.hasListTarget ? this.listTarget.closest('form')?.querySelector('input[name="destinationSnapshotSignature"]') : null;
            const needsSelection = selectionSignature && selectionSignature.value !== snapshot;
            const query = new URLSearchParams({ snapshotSignature: snapshot });
            if (!needsSelection) for (const index of this.appliedSelection()) query.append('selection[]', String(index));
            const response = await fetch(`${url}${url.includes('?') ? '&' : '?'}${query}`, { headers: { 'X-Waybill-Async': '1', 'Accept': 'application/json' } });
            const payload = await response.json().catch(() => null);
            if (!response.ok || payload?.result !== 'success' || !this.validResult(payload.data)) return false;
            if (snapshot !== (this.element.dataset.destinationCurrentSignature ?? '') || selectionState !== this.selectionState()) return false;
            const changed = !snapshot || snapshot !== payload.data.signature;
            if ((changed || needsSelection) && payload.data.selectedCount !== 0) return false;
            const requiresSelection = this.applyResult(payload.data, changed || needsSelection);

            return changed || needsSelection || requiresSelection ? 'changed' : true;
        } catch {
            return false;
        }
    }

    formData(form) {
        const data = new FormData(form);
        if (data.has('latitude') && this.originalAddress !== this.address()) {
            data.set('latitude', '');
            data.set('longitude', '');
        }
        for (const index of this.appliedSelection()) {
            data.append('selection[]', String(index));
        }
        return data;
    }

    address() {
        return JSON.stringify(['country', 'cityType', 'city', 'street', 'house'].map((field) => {
            const target = `has${field.charAt(0).toUpperCase() + field.slice(1)}Target`;
            return this[target] ? String(this[`${field}Target`].value).trim() : '';
        }));
    }

    appliedSelection() {
        const mainForm = this.hasListTarget ? this.listTarget.closest('form') : null;
        if (!mainForm) return [];
        const mode = mainForm.querySelector('input[name="destinationSelectionMode"]')?.value ?? 'all';
        const raw = mainForm.querySelector('input[name="destinationSelection"]')?.value ?? '[]';
        let indexes = [];
        try { indexes = JSON.parse(raw) || []; } catch (e) { /* пусто */ }
        const count = this.hasListTarget ? this.listTarget.querySelectorAll('.wb-route-row').length : 0;
        if (mode === 'all') return Array.from({ length: count }, (_, i) => i);
        if (mode === 'exclude') {
            const excluded = new Set(indexes);
            return Array.from({ length: count }, (_, i) => i).filter((i) => !excluded.has(i));
        }
        return indexes.filter((i) => i < count);
    }

    selectionState() {
        const form = this.hasListTarget ? this.listTarget.closest('form') : null;
        return JSON.stringify(['destinationSnapshotSignature', 'destinationSelectionMode', 'destinationSelection']
            .map((name) => form?.querySelector(`input[name="${name}"]`)?.value ?? ''));
    }

    validResult(payload) {
        if (!payload || typeof payload !== 'object' || typeof payload.html !== 'string' || typeof payload.selectionHtml !== 'string'
            || typeof payload.signature !== 'string' || !payload.signature || !Number.isSafeInteger(payload.count) || payload.count < 0
            || !Number.isSafeInteger(payload.selectedCount) || payload.selectedCount < 0 || payload.selectedCount > payload.count
            || !['all', 'include', 'exclude'].includes(payload.selectionMode) || typeof payload.selectionJson !== 'string') return false;
        try {
            const indexes = JSON.parse(payload.selectionJson);
            if (!Array.isArray(indexes) || indexes.some((index) => !Number.isSafeInteger(index) || index < 0 || index >= payload.count)
                || new Set(indexes).size !== indexes.length) return false;
            const selectedCount = payload.selectionMode === 'all' ? payload.count : payload.selectionMode === 'include' ? indexes.length : payload.count - indexes.length;
            return selectedCount === payload.selectedCount && (payload.selectionMode !== 'all' || indexes.length === 0);
        } catch {
            return false;
        }
    }

    applyResult(payload, requireSelection = false) {
        const sameSnapshot = this.element.dataset.destinationCurrentSignature === payload.signature;
        this.element.dataset.destinationCurrentSignature = payload.signature ?? '';
        if (this.hasListTarget) this.listTarget.innerHTML = payload.html;
        if (this.hasListTarget && this.listTarget.querySelectorAll && this.element.querySelectorAll) {
            const ids = new Set(Array.from(this.listTarget.querySelectorAll('.wb-route-row'), (row) => row.dataset.routeId).filter(Boolean));
            this.element.dataset.routeLocationIds = [...ids].join(',');
            for (const card of this.element.querySelectorAll('[data-location-card]')) {
                updateLocationRouteState(card, this.element);
            }
            for (const button of this.listTarget.querySelectorAll('[data-bs-snapshot]')) button.dataset.bsSnapshot = payload.signature;
        }
        const selectionList = this.element.querySelector('[data-destination-selection-target="list"]');
        if (selectionList && 'selectionHtml' in payload) {
            const selection = this.application?.getControllerForElementAndIdentifier?.(this.element, 'destination-selection');
            if (selection?.replaceList) requireSelection = !selection.replaceList(payload.selectionHtml, sameSnapshot) || requireSelection;
            else selectionList.innerHTML = payload.selectionHtml;
        }
        if (this.hasCountTarget) this.countTarget.textContent = String(payload.count);
        const mainForm = this.hasListTarget ? this.listTarget.closest('form') : null;
        if (mainForm) {
            const signature = mainForm.querySelector('input[name="destinationSnapshotSignature"]');
            if (signature && !requireSelection) signature.value = payload.signature;
            const mode = mainForm.querySelector('input[name="destinationSelectionMode"]');
            if (mode && !requireSelection) mode.value = payload.selectionMode;
            const selection = mainForm.querySelector('input[name="destinationSelection"]');
            if (selection && !requireSelection) selection.value = payload.selectionJson;
        }
        const cardState = this.element.querySelector('[data-destination-selection-target="cardState"]');
        if (cardState) {
            const total = Number(payload.count ?? 0);
            const signature = mainForm?.querySelector('input[name="destinationSnapshotSignature"]')?.value;
            const selected = requireSelection
                ? (signature === payload.signature ? this.appliedSelection().length : 0)
                : Number(payload.selectedCount ?? 0);
            cardState.textContent = formatDestinationSelection(selected, total);
        }
        if (typeof payload.receipt === 'string' && payload.receipt !== '') {
            const receipt = mainForm?.querySelector('[data-role="locations-receipt"]');
            if (receipt) receipt.value = payload.receipt;
            if (this.hasReceiptTarget) this.receiptTarget.value = payload.receipt;
        }
        if (payload.location && typeof payload.location.id === 'string') {
            const locationEdit = this.application?.getControllerForElementAndIdentifier?.(this.element, 'location-edit');
            locationEdit?.apply?.({ ...payload.location, receipt: payload.receipt ?? '' });
        }
        this.element.dispatchEvent?.(new Event('waybill:destinations-updated'));

        return requireSelection;
    }
}
