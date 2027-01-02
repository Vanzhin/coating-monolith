import { Controller } from '@hotwired/stimulus';
import { showToast } from '../flash_toast.js';
import { updateLocationRouteState } from '../location_card.js';
import { formatStreet } from '../location_address.js';
import { conflictValues } from '../location_conflict.js';
import { withPending } from '../pending';

/**
 * Одна модалка «Новая точка» / «Редактирование точки» для «Моих маршрутов».
 * В режиме редактирования поля уже заполнены адресом точки, скрытый index
 * указывает, какую точку обновить (пусто — создание новой).
 *
 * Создание/редактирование/удаление точки при работающем JS идёт асинхронно
 * в существующие endpoints без перезагрузки основной формы листа: сервер
 * возвращает актуальный фрагмент списка и счётчики.
 */
export default class extends Controller {
    static values = { draft: Boolean };
    static targets = ['modal', 'title', 'submit', 'index', 'country', 'cityType', 'city', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude', 'addressFields', 'distance', 'distanceField', 'selected', 'list', 'count', 'locationProof', 'conflictBox', 'conflictAddress', 'conflictProposed', 'draftCards', 'draftFields', 'draftFieldsTemplate', 'draftCardTemplate', 'baseCard', 'baseFields'];

    addressFields() {
        return this.application.getControllerForElementAndIdentifier(this.addressFieldsTarget, 'location-fields');
    }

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
        if (!this.draftValue) {
            this.onLocationSaved = (event) => this.locationSaved(event);
            this.element.addEventListener?.('location-edit:saved', this.onLocationSaved);
        }
    }

    disconnect() {
        this.deleteForm?.removeEventListener('submit', this.onDelete);
        this.deleteModal?.removeEventListener('show.bs.modal', this.onDeleteOpen);
        if (this.onLocationSaved) this.element.removeEventListener?.('location-edit:saved', this.onLocationSaved);
    }

    /** Добавление уже выбранной в поездке точки в «Мои маршруты»: расстояние вводится отдельно. */
    addLocation(event) {
        this.setAddressEditing(true);
        this.originalLocationId = '';
        const data = event.currentTarget.dataset;
        this.fill({
            country: data.routeCountry ?? '',
            cityType: data.routeCityType ?? '',
            city: data.routeCity ?? '',
            streetType: data.routeStreetType ?? '',
            street: data.routeStreet ?? '',
            house: data.routeHouse ?? '',
            enterprise: data.routeEnterprise ?? '',
            latitude: data.routeLatitude ?? '',
            longitude: data.routeLongitude ?? '',
            distance: '',
            index: '',
        }, 'Новый адрес', 'Добавить точку');
        this.setCatalogId(data.routeId ?? '');
        this.setLocationProof(data.routeProof ?? '');
        this.hideConflict();
        if (this.hasSelectedTarget) this.selectedTarget.hidden = false;
    }

    create() {
        this.setAddressEditing(true);
        this.originalLocationId = '';
        this.setBaseMode(false);
        this.fill({
            country: 'Россия', cityType: this.cityTypeTarget.dataset.defaultCityType, city: '', streetType: '', street: '', house: '', enterprise: '',
            latitude: '', longitude: '', distance: '', index: '',
        }, 'Новый адрес', 'Добавить точку');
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
        this.setProfileAddressEditing(!this.draftInput(this.draftRow, 'id')?.value);
        const values = {};
        for (const field of ['country', 'cityType', 'city', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude', 'distance']) {
            values[field] = this.draftInput(this.draftRow, field)?.value ?? '';
        }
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
        this.baseCardTarget.querySelector('.address-card__title').textContent = value('enterprise') || value('city') || value('street') || 'Базовый адрес';
        this.baseCardTarget.querySelector('.address-card__address').textContent = [value('country'), value('city'), formatStreet(value('street'), value('streetType')), value('house')].filter(Boolean).join(', ');
        const editPoint = this.baseCardTarget.querySelector('[data-profile-base-point]');
        if (editPoint) editPoint.hidden = !this.canEditProfileLocation(value('id'));
        this.baseCardTarget.hidden = false;
        this.baseFieldsTarget.hidden = true;
    }

    editBase(event) {
        this.setProfileAddressEditing(!this.draftInput(this.baseFieldsTarget, 'id')?.value);
        if (event.type === 'keydown' && event.key === ' ') event.preventDefault();
        this.setBaseMode(true);
        const values = {};
        for (const field of ['country', 'cityType', 'city', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude']) {
            values[field] = this.draftInput(this.baseFieldsTarget, field)?.value ?? '';
        }
        this.fill({ ...values, distance: '', index: '' }, 'Базовый адрес', 'Сохранить');
        this.setCatalogId(this.draftInput(this.baseFieldsTarget, 'id')?.value ?? '');
        this.setLocationProof(this.draftInput(this.baseFieldsTarget, 'locationProof')?.value ?? '');
        this.hideConflict();
    }

    editProfileLocation(event) {
        event.preventDefault();
        const card = event.currentTarget.closest('.wb-route-row');
        const row = event.currentTarget.hasAttribute('data-profile-base-point')
            ? this.baseFieldsTarget
            : this.draftFieldsTargets.find((item) => item.dataset.draftKey === card?.dataset.draftKey);
        if (!row) return;
        const id = this.draftInput(row, 'id')?.value ?? '';
        if (!id) return;
        const values = { locationId: id, locationProof: this.draftInput(row, 'locationProof')?.value ?? '' };
        for (const field of ['country', 'cityType', 'city', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude']) {
            values[`location${field.charAt(0).toUpperCase()}${field.slice(1)}`] = this.draftInput(row, field)?.value ?? '';
        }
        values.updateUrl = this.element.dataset.locationUpdateUrlTemplate.replace('00000000-0000-0000-0000-000000000000', id);
        this.application.getControllerForElementAndIdentifier(this.element, 'location-edit')?.openLocation(values);
    }

    locationSaved(event) {
        const location = event.detail?.location;
        if (!location?.id) return;
        this.rememberProfilePermission(location);
        if (!this.draftValue) {
            this.updateDestinationCards(location);
            return;
        }
        for (const row of [this.baseFieldsTarget, ...this.draftFieldsTargets]) {
            if (this.draftInput(row, 'id')?.value !== location.id) continue;
            const host = row.querySelector('[data-controller~="location-fields"]');
            this.application.getControllerForElementAndIdentifier(host, 'location-fields')?.applyLocation(location);
        }
        this.renderBaseCard();
        this.renderDraftCards();
    }

    updateDestinationCards(location) {
        if (!this.hasListTarget) return;
        const fields = ['country', 'cityType', 'city', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude'];
        const address = location.address;
        const title = location.title ?? location.enterprise ?? location.city ?? location.street ?? '';
        for (const row of this.listTarget.querySelectorAll('.wb-route-row')) {
            if (row.dataset.routeId !== location.id) continue;
            const targets = [row, ...row.querySelectorAll('[data-route-id]')];
            for (const target of targets) {
                if (target.dataset.routeId !== location.id) continue;
                for (const field of fields) target.dataset[`route${field.charAt(0).toUpperCase()}${field.slice(1)}`] = location[field] ?? '';
                target.dataset.routeProof = location.approvalProof ?? '';
            }
            const heading = row.querySelector('.address-card__title');
            const description = row.querySelector('.address-card__address');
            if (heading) heading.textContent = title;
            if (description && typeof address === 'string') description.textContent = address;
        }
        const list = this.element.querySelector('[data-destination-selection-target="list"]');
        for (const row of list?.querySelectorAll('.wb-select-row') ?? []) {
            if (row.dataset.destinationId !== location.id) continue;
            row.dataset.destinationText = `${title} ${address ?? ''} ${location.country ?? ''}`.toLowerCase();
            const heading = row.querySelector('strong');
            const description = row.querySelector('small');
            const checkbox = row.querySelector('input[type="checkbox"]');
            if (heading) heading.textContent = title;
            if (description && typeof address === 'string') description.textContent = address;
            if (checkbox && typeof address === 'string') checkbox.setAttribute('aria-label', `В автоподбор: ${title}, ${address}, ${row.querySelector('.wb-select-km')?.textContent ?? ''}`);
        }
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
            card.querySelector('.address-card__title').textContent = value('enterprise') || value('city') || value('street') || 'Новая точка';
            card.querySelector('.address-card__address').textContent = [value('country'), value('city'), formatStreet(value('street'), value('streetType')), value('house')].filter(Boolean).join(', ');
            card.querySelector('.wb-route-km').textContent = `${value('distance')} км`;
            const editPoint = card.querySelector('[data-profile-destination-point]');
            if (editPoint) editPoint.hidden = !this.canEditProfileLocation(value('id'));
            this.draftCardsTarget.append(card);
        });
    }

    saveDraft() {
        if (this.baseMode) {
            for (const field of ['country', 'cityType', 'city', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude']) {
                const input = this.draftInput(this.baseFieldsTarget, field);
                if (input && this[`${field}Target`]) input.value = this[`${field}Target`].value;
            }
            const id = this.draftInput(this.baseFieldsTarget, 'id');
            if (id) id.value = this.modalTarget.querySelector('input[name="id"]')?.value ?? '';
            const proof = this.draftInput(this.baseFieldsTarget, 'locationProof');
            if (proof) proof.value = this.locationProofTarget.value;
            this.refreshDraftFields(this.baseFieldsTarget);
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
        for (const field of ['country', 'cityType', 'city', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude', 'distance']) {
            const input = this.draftInput(this.draftRow, field);
            if (input && this[`${field}Target`]) input.value = this[`${field}Target`].value;
        }
        const id = this.draftInput(this.draftRow, 'id');
        if (id) id.value = this.modalTarget.querySelector('input[name="id"]')?.value ?? '';
        const proof = this.draftInput(this.draftRow, 'locationProof');
        if (proof) proof.value = this.locationProofTarget.value;
        this.refreshDraftFields(this.draftRow);
        this.renderDraftCards();
        window.bootstrap.Modal.getOrCreateInstance(this.modalTarget).hide();
    }

    refreshDraftFields(row) {
        const host = row.querySelector?.('[data-controller~="location-fields"]');
        if (host) this.application.getControllerForElementAndIdentifier(host, 'location-fields')?.refresh();
    }

    rowEdit(event) {
        if (event.target.closest('.dropdown')) return;
        if (event.type === 'keydown' && event.key === ' ') event.preventDefault?.();
        this.editLocation(event);
    }

    /** Адрес существующей точки сохраняется отдельно от настройки направления. */
    editLocation(event) {
        const row = event.currentTarget.closest('.wb-route-row');
        const data = row?.dataset;
        if (!data?.routeId) return;
        const editor = this.application.getControllerForElementAndIdentifier(this.element, 'location-edit');
        const values = { locationId: data.routeId, locationProof: data.routeProof ?? '' };
        for (const field of ['Country', 'CityType', 'City', 'StreetType', 'Street', 'House', 'Enterprise', 'Latitude', 'Longitude']) {
            values[`location${field}`] = data[`route${field}`] ?? '';
        }
        values.updateUrl = this.element.dataset.locationUpdateUrlTemplate.replace('00000000-0000-0000-0000-000000000000', data.routeId);
        editor?.openLocation(values);
    }

    edit(event) {
        this.setAddressEditing(false);
        const data = event.currentTarget.dataset;
        this.originalLocationId = data.routeId ?? '';
        this.fill({
            country: data.routeCountry ?? '',
            cityType: data.routeCityType ?? '',
            city: data.routeCity ?? '',
            streetType: data.routeStreetType ?? '',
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

    setAddressEditing(enabled) {
        this.modalTarget?.querySelectorAll?.('[data-role="route-address-fields"]').forEach((field) => { field.hidden = !enabled; });
    }

    setProfileAddressEditing(enabled) {
        this.setAddressEditing(true);
        this.modalTarget?.querySelectorAll?.('.row[data-role="route-address-fields"]').forEach((fields) => { fields.hidden = !enabled; });
    }

    profileSelection(event) {
        if (!this.draftValue || !this.modalTarget?.contains(event.target)) return;
        this.rememberProfilePermission(event.detail);
        this.setProfileAddressEditing(!event.detail?.id || event.detail?.source === 'dadata');
    }

    rememberProfilePermission(location) {
        if (!location?.id || typeof location.canEdit !== 'boolean') return;
        const permissions = this.profilePermissions();
        permissions[location.id] = location.canEdit;
        this.element.dataset.locationPermissions = JSON.stringify(permissions);
    }

    profilePermissions() {
        try {
            const permissions = JSON.parse(this.element.dataset.locationPermissions || '{}');
            return permissions && !Array.isArray(permissions) && typeof permissions === 'object' ? permissions : {};
        } catch {
            return {};
        }
    }

    canEditProfileLocation(id) {
        return !!id && this.profilePermissions()[id] === true;
    }

    setCatalogId(value) {
        const hidden = this.modalTarget?.querySelector?.('input[name="id"]');
        if (hidden) hidden.value = value ?? '';
    }

    setLocationProof(value) {
        if (this.hasLocationProofTarget) this.locationProofTarget.value = value ?? '';
    }

    showConflict(location) {
        this.conflict = { location };
        if (this.hasConflictAddressTarget) this.conflictAddressTarget.textContent = conflictValues(location, true);
        this.conflictProposed = this.proposedConflictValues();
        if (this.hasConflictProposedTarget) this.conflictProposedTarget.textContent = this.conflictProposed;
        if (this.hasConflictBoxTarget) this.conflictBoxTarget.classList.remove('d-none');
    }

    proposedConflictValues() {
        const values = Object.fromEntries(['country', 'cityType', 'city', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude', 'distance'].map(field => [field, this[`${field}Target`]?.value ?? '']));
        return conflictValues(values, true);
    }

    hideConflict() {
        this.conflict = null;
        if (this.hasConflictAddressTarget) this.conflictAddressTarget.textContent = '';
        if (this.hasConflictBoxTarget) this.conflictBoxTarget.classList.add('d-none');
    }

    async retryWithCurrent(event) {
        event?.preventDefault?.();
        if (this.busy || !this.conflict?.location?.approvalProof) return;
        const proposed = this.proposedConflictValues();
        if (proposed !== this.conflictProposed) {
            this.conflictProposed = proposed;
            if (this.hasConflictProposedTarget) this.conflictProposedTarget.textContent = proposed;
            return;
        }
        const form = this.modalTarget?.querySelector?.('form');
        if (form) await this.send(form, this.modalTarget, this.conflict);
    }

    createFromSearch(event) {
        if (event.target?.id !== 'route-search') return;
        if (this.draftValue) this.setProfileAddressEditing(true);
        showToast('Укажите адрес в отдельных полях. Поисковый запрос не переносится в адрес.', 'info');
        this.cityTarget.focus();
    }

    searchController() {
        const search = this.modalTarget?.querySelector?.('#route-search');
        return search ? this.application?.getControllerForElementAndIdentifier(search, 'typeahead') : null;
    }

    preventBusyHide(event) {
        if ((this.busy || this.checkingCoordinates) && event.target === this.modalTarget) event.preventDefault();
    }

    fill(values, title, submit, keepHint = false) {
        this.addressFields().fill(values);
        for (const field of ['distance', 'index']) {
            const target = `has${field.charAt(0).toUpperCase() + field.slice(1)}Target`;
            if (this[target] && field in values) this[`${field}Target`].value = values[field] ?? '';
        }
        if (title && this.hasTitleTarget) this.titleTarget.textContent = title;
        if (submit && this.hasSubmitTarget) {
            const label = this.submitTarget.querySelector?.('.pending-button__label') ?? this.submitTarget;
            label.textContent = submit;
        }
        if (this.hasSelectedTarget && !keepHint) this.selectedTarget.hidden = true;
        if (!keepHint) {
            this.searchController()?.acceptManualInput();
            const search = this.modalTarget?.querySelector?.('#route-search');
            if (search) search.value = ['country', 'city', 'street', 'house', 'enterprise'].map(field => values[field] ?? '').filter(Boolean).join(', ');
        }
        this.application?.getControllerForElementAndIdentifier?.(this.addressFieldsTarget, 'route-destination-distance')?.reset();
        window.bootstrap?.Modal?.getOrCreateInstance(this.modalTarget)?.show();
    }

    async submit(event) {
        event.preventDefault();
        if (this.busy || this.checkingCoordinates) return;
        if (this.searchController()?.ensureSelection() === false) return;
        if (this.draftValue) {
            this.saveDraft();
            return;
        }
        await withPending(this.submitTarget, async () => {
            this.checkingCoordinates = true;
            try {
                const id = this.modalTarget?.querySelector?.('input[name="id"]')?.value ?? '';
                if (!id && !await this.addressFields().ensureCoordinates()) return;
            } finally {
                this.checkingCoordinates = false;
            }
            await this.send(event.currentTarget, this.modalTarget);
        });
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

    async send(form, modal, confirmedConflict = null) {
        if (this.busy) return;
        if (modal === this.modalTarget && this.searchController()?.ensureSelection() === false) return;
        this.busy = true;
        const fillButton = this.element.querySelector('button[name="action"][value="fill_route"]');
        const wasDisabled = fillButton?.disabled;
        if (fillButton) fillButton.disabled = true;
        const selectionState = this.selectionState();
        let controls = [];
        try {
            const data = this.formData(form);
            if (modal === this.modalTarget && this.originalLocationId) data.set('originalLocationId', this.originalLocationId);
            if (modal?.id === 'deleteModal' && this.deleteLocationId) data.set('locationId', this.deleteLocationId);
            if (confirmedConflict) {
                data.set('locationProof', confirmedConflict.location.approvalProof);
            }
            if (modal === this.modalTarget) {
                this.searchController()?.cancelSearch();
                controls = Array.from(modal.querySelectorAll?.('input, select, textarea, button') ?? [], control => [control, control.disabled]);
                for (const [control] of controls) control.disabled = true;
            }
            const response = await fetch(form.action, {
                method: 'POST',
                headers: { 'X-Waybill-Async': '1', 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                body: data,
            });
            const payload = await response.json().catch(() => null);
            if (!response.ok && response.status < 500 && payload?.result === 'error' && typeof payload.message === 'string') {
                showToast(payload.message, 'danger');
                if (payload.data?.current?.id) {
                    this.showConflict(payload.data.current);
                }
                return;
            }
            if (!response.ok || payload?.result !== 'success' || !this.validResult(payload.data)) {
                await this.recover();
                return;
            }
            const selectionChanged = selectionState !== this.selectionState();
            this.hideConflict();
            const requiresSelection = this.applyResult(payload.data, selectionChanged);
            this.busy = false;
            window.bootstrap?.Modal?.getOrCreateInstance(modal)?.hide();
            if (selectionChanged || requiresSelection) {
                showToast('Список направлений изменился во время сохранения. Проверьте его и выберите направления заново.', 'warning');
            } else {
                showToast('Мои адреса обновлены.', 'success');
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
            const selectionState = this.selectionState();
            const query = new URLSearchParams(this.selectionParameters());
            const response = await fetch(`${url}${url.includes('?') ? '&' : '?'}${query}`, { headers: { 'X-Waybill-Async': '1', 'Accept': 'application/json' } });
            const payload = await response.json().catch(() => null);
            if (!response.ok || payload?.result !== 'success' || !this.validResult(payload.data)) return false;
            if (selectionState !== this.selectionState()) return false;
            return this.applyResult(payload.data) ? 'changed' : true;
        } catch {
            return false;
        }
    }

    formData(form) {
        const data = new FormData(form);
        data.delete('snapshotSignature');
        for (const [name, value] of Object.entries(this.selectionParameters())) data.set(name, value);
        return data;
    }

    selectionParameters() {
        const form = this.hasListTarget ? this.listTarget.closest('form') : null;
        return {
            selectionMode: form?.querySelector('input[name="destinationSelectionMode"]')?.value ?? 'all',
            selectionJson: form?.querySelector('input[name="destinationSelection"]')?.value ?? '[]',
        };
    }

    selectionState() {
        return JSON.stringify(this.selectionParameters());
    }

    validResult(payload) {
        return !!payload && typeof payload === 'object' && typeof payload.html === 'string'
            && typeof payload.selectionHtml === 'string' && Number.isSafeInteger(payload.count) && payload.count >= 0;
    }

    applyResult(payload, requireSelection = false) {
        if (this.hasListTarget) this.listTarget.innerHTML = payload.html;
        if (this.hasListTarget && this.listTarget.querySelectorAll && this.element.querySelectorAll) {
            const ids = new Set(Array.from(this.listTarget.querySelectorAll('.wb-route-row'), (row) => row.dataset.routeId).filter(Boolean));
            this.element.dataset.routeLocationIds = [...ids].join(',');
            for (const card of this.element.querySelectorAll('[data-location-card]')) {
                updateLocationRouteState(card, this.element);
            }
        }
        const selectionList = this.element.querySelector('[data-destination-selection-target="list"]');
        if (selectionList && 'selectionHtml' in payload) {
            const selection = this.application?.getControllerForElementAndIdentifier?.(this.element, 'destination-selection');
            if (selection?.replaceList) requireSelection = !selection.replaceList(payload.selectionHtml, false) || requireSelection;
            else selectionList.innerHTML = payload.selectionHtml;
        }
        if (this.hasCountTarget) this.countTarget.textContent = String(payload.count);
        this.element.dispatchEvent?.(new Event('waybill:destinations-updated'));

        return requireSelection;
    }
}
