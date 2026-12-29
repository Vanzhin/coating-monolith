import { Controller } from '@hotwired/stimulus';

/**
 * Общий компонент «поиск-выбор» (typeahead) для всего приложения. Поле — обычный редактируемый текст:
 * значение видно, клик его не трогает; правка (дописал/удалил) с minLength-го символа запускает поиск
 * по эндпоинту (debounce). Выпадайка — штатный Bootstrap .dropdown-menu (в теме приложения): строки
 * «основное поле + вспомогательные» + опция «+ Создать». Скролл догружает следующую страницу, если
 * эндпоинт отдаёт hasMore (иначе — одна страница). Пишет один hidden-input (hiddenName) с id выбранного
 * и title-компаньон (<name>Title) для восстановления при ошибке валидации.
 *
 * ВАЖНО: НЕ переносим свой элемент в новую обёртку — Stimulus на перемещение узла передёргивает
 * connect/disconnect по кругу (страница виснет). Hidden-поля вставляем рядом с инпутом, а выпадайку
 * вешаем на document.body с position:fixed (её не режут overflow-контейнеры формы).
 *
 * Настройка через data-typeahead-*-value: endpoint, hidden-name, main-field, display-field,
 * vertical-results, aux-fields [{field,label,requiresDisplay}],
 * create-url, create-modal (идентификатор Stimulus-контроллера модалки), allow-create, counterparty-name,
 * existing {id,title}, page-size, min-length.
 */
export default class extends Controller {
    static values = {
        endpoint: { type: String, default: '' },
        hiddenName: { type: String, default: '' },
        mainField: { type: String, default: 'title' },
        auxFields: { type: Array, default: [] },
        displayField: { type: String, default: '' },
        verticalResults: { type: Boolean, default: false },
        createUrl: { type: String, default: '' },
        createModal: { type: String, default: '' },
        createEvent: { type: Boolean, default: false },
        createLabel: { type: String, default: '' },
        requireSelection: { type: Boolean, default: false },
        allowCreate: { type: Boolean, default: true },
        counterpartyName: { type: String, default: '' },
        existing: { type: Object, default: {} },
        pageSize: { type: Number, default: 10 },
        minLength: { type: Number, default: 3 },
        secondaryEndpoint: { type: String, default: '' },
        partyEndpoint: { type: String, default: '' },
        secondaryCsrf: { type: String, default: '' },
        secondarySource: { type: String, default: '' },
        // Водопад: имя поля-родителя (напр. 'organizationId'), ключ параметра для поиска И создания
        // (напр. 'companyId'), плейсхолдер пока родитель не выбран. Пусто → обычный независимый typeahead.
        parentField: { type: String, default: '' },
        parentParam: { type: String, default: '' },
        parentEmptyPlaceholder: { type: String, default: '' },
    };

    connect() {
        this.element.classList.add('form-control');
        this.element.setAttribute('type', 'text');
        this.element.setAttribute('autocomplete', 'off');

        this._debounce = null;
        this._seq = 0;
        this._items = [];
        this._activeIndex = -1;
        this._query = '';
        this._page = 1;
        this._hasMore = false;
        this._loadingMore = false;
        this._pendingSelection = false;

        // hidden с id — рядом с инпутом (тот же родитель → уходит в форму). Элемент НЕ переносим.
        this._hidden = Array.from(this.element.parentElement.querySelectorAll('input[type="hidden"]')).find(input => input.name === this.hiddenNameValue);
        if (!this._hidden) {
            this._hidden = document.createElement('input');
            this._hidden.type = 'hidden';
            this._hidden.name = this.hiddenNameValue;
            this.element.insertAdjacentElement('afterend', this._hidden);
        }

        // title-компаньон: бэк восстанавливает чип из формы при ошибке валидации.
        // Title подставляем внутрь последних скобок ([id] → [title], locationId] → locationTitle])
        // и перед [] (x[] → xTitle[]): иначе PHP сворачивает компаньон в поле id.
        this._hiddenTitle = document.createElement('input');
        this._hiddenTitle.type = 'hidden';
        if (/\[id\]$/.test(this.hiddenNameValue)) {
            this._hiddenTitle.name = this.hiddenNameValue.replace(/\[id\]$/, '[title]');
        } else if (/Id\]?$/.test(this.hiddenNameValue)) {
            this._hiddenTitle.name = this.hiddenNameValue.replace(/Id(\]?)$/, 'Title$1');
        } else if (/\[\]$/.test(this.hiddenNameValue)) {
            this._hiddenTitle.name = this.hiddenNameValue.replace(/\[\]$/, 'Title[]');
        } else {
            this._hiddenTitle.name = this.hiddenNameValue + 'Title';
        }
        this._hidden.insertAdjacentElement('afterend', this._hiddenTitle);

        // подсказка о незавершённом вводе — под инпутом
        this._hint = document.createElement('div');
        this._hint.className = 'form-text text-warning d-none';
        this._hint.textContent = 'Выберите из списка или нажмите «+ Создать» — иначе не сохранится.';
        this._hiddenTitle.insertAdjacentElement('afterend', this._hint);

        // выпадайка на body (fixed) — не режется overflow формы
        this._menu = document.createElement('div');
        this._menu.className = 'dropdown-menu typeahead-menu shadow';
        document.body.appendChild(this._menu);
        if (this.secondaryEndpointValue) {
            this._menu.id = `typeahead-menu-${Math.random().toString(36).slice(2)}`;
            this.element.setAttribute('aria-controls', this._menu.id);
            this.element.setAttribute('aria-expanded', 'false');
            this.element.setAttribute('aria-autocomplete', 'list');
            this._disabledObserver = new MutationObserver(() => { if (this.element.disabled) this._hide(); });
            this._disabledObserver.observe(this.element, { attributes: true, attributeFilter: ['disabled'] });
        }

        if (this.existingValue && this.existingValue.id) {
            this.element.value = this.existingValue.title || '';
            this._hidden.value = this.existingValue.id;
            this._hiddenTitle.value = this.existingValue.title || '';
        }

        // Базовый плейсхолдер — чтобы вернуть его, когда родитель водопада выбран.
        this._basePlaceholder = this.element.getAttribute('placeholder') || '';

        // Водопад: зависимый пикер (parentField задан) слушает смену родителя (change всплывает
        // до document) и на старте — после connect соседей — синхронизирует доступность.
        if (this.parentFieldValue) {
            this._onParentChange = this._onParentChange.bind(this);
            document.addEventListener('change', this._onParentChange);
            setTimeout(() => this._syncParentState(), 0);
        }

        this._onInput = this._onInput.bind(this);
        this._onKeydown = this._onKeydown.bind(this);
        this._onBlur = this._onBlur.bind(this);
        this._onScroll = this._onScroll.bind(this);
        this._onDocPointer = this._onDocPointer.bind(this);
        this._reposition = this._reposition.bind(this);
        this.element.addEventListener('input', this._onInput);
        this.element.addEventListener('keydown', this._onKeydown);
        this.element.addEventListener('blur', this._onBlur);
        this._form = this.element.form;
        this._onFormSubmit = (event) => {
            if (this.ensureSelection()) return;
            event.preventDefault();
            event.stopImmediatePropagation();
        };
        this._form?.addEventListener('submit', this._onFormSubmit, true);
        this._menu.addEventListener('scroll', this._onScroll);
        document.addEventListener('pointerdown', this._onDocPointer);
    }

    disconnect() {
        this._cancelGrouped();
        this._disabledObserver?.disconnect();
        this._seq += 1;
        if (this._debounce) clearTimeout(this._debounce);
        document.removeEventListener('pointerdown', this._onDocPointer);
        this._form?.removeEventListener('submit', this._onFormSubmit, true);
        if (this.parentFieldValue) document.removeEventListener('change', this._onParentChange);
        this._detachReposition();
        if (this._menu) this._menu.remove();
    }

    _onInput() {
        this._cancelGrouped();
        this._seq += 1;
        if (this.requireSelectionValue) this._pendingSelection = true;
        if (this.element.dataset) delete this.element.dataset.manualAddress;
        this._hidden.value = ''; // правка инвалидирует выбор, пока не выбрана новая строка
        this._hiddenTitle.value = '';
        this._clearHint();
        this._emitChange(); // выбор сброшен — зависимые пикеры пересчитают доступность

        const q = this.element.value.trim();
        if (this.partyEndpointValue) {
            this._startLocationSearch(q);
            return;
        }
        if (this.secondaryEndpointValue) {
            this._startGrouped(q);
            return;
        }
        if (this._debounce) clearTimeout(this._debounce);
        if (q.length < this.minLengthValue) {
            this._hide();
            return;
        }
        this._loadingState();
        this._debounce = setTimeout(() => this._fetch(q, 1, false), 250);
    }

    async _fetch(q, page, append) {
        this._seq += 1;
        const mySeq = this._seq;
        this._query = q;
        this._page = page;

        let items = [];
        let hasMore = false;
        try {
            const url = new URL(this.endpointValue, window.location.origin);
            url.searchParams.set('q', q);
            url.searchParams.set('page', String(page));
            if (this.parentFieldValue) {
                url.searchParams.set(this.parentParamValue || 'parentId', this._parentValue());
            }
            const resp = await fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (resp.ok) {
                const json = await resp.json();
                const data = json.data ?? json;
                items = Array.isArray(data) ? data : (Array.isArray(data.items) ? data.items : []);
                hasMore = true === (data.hasMore ?? false);
            }
        } catch (e) {
            // сеть недоступна → останется только «+ Создать»
        }
        if (mySeq !== this._seq) return;

        this._hasMore = hasMore;
        this._loadingMore = false;
        this._render(items, q, append);
    }

    // Два независимых запроса: состояние и отмена принадлежат конкретному экземпляру виджета.
    _cancelGrouped() {
        this._groupGeneration = (this._groupGeneration || 0) + 1;
        if (this._secondaryDebounce) clearTimeout(this._secondaryDebounce);
        this._secondaryDebounce = null;
        this._localAbort?.abort();
        this._secondaryAbort?.abort();
        this._partyAbort?.abort();
        this._localAbort = null;
        this._secondaryAbort = null;
        this._partyAbort = null;
        this._groupLoadingMore = false;
        this._locationPending?.clear();
    }

    // Отдельные контейнеры сохраняют порядок источников, не пересоздавая уже показанные строки.
    _startLocationSearch(q) {
        if (this._debounce) clearTimeout(this._debounce);
        this._debounce = null;
        this._menu.replaceChildren();
        this._activeIndex = -1;
        this._groupQuery = q;
        this._groupPage = 0;
        this._groupHasMore = false;
        this._locationRetry = null;
        this._localItems = [];
        this._localGroup = document.createElement('div');
        this._secondaryGroup = document.createElement('div');
        this._partyGroup = document.createElement('div');
        this._menu.appendChild(this._localGroup);
        this._menu.appendChild(this._secondaryGroup);
        this._menu.appendChild(this._partyGroup);
        this._locationPending = new Set();
        this._locationLoading = document.createElement('div');
        this._locationLoading.className = 'typeahead-location-loading';
        this._locationLoading.setAttribute('role', 'status');
        this._locationLoading.hidden = true;
        const loadingTemplate = document.getElementById('typeahead-loading-template');
        if (loadingTemplate) {
            this._locationLoading.appendChild(loadingTemplate.content.cloneNode(true));
            const spinner = this._locationLoading.querySelector('.spinner-border');
            spinner?.removeAttribute('role');
            spinner?.setAttribute('aria-hidden', 'true');
            const label = this._locationLoading.querySelector('[aria-hidden="true"]:not(.spinner-border)');
            if (label) {
                label.removeAttribute('aria-hidden');
                label.textContent = 'Ищем ещё варианты…';
            }
        } else {
            this._locationLoading.textContent = 'Ищем ещё варианты…';
        }
        this._menu.appendChild(this._locationLoading);
        if (this.allowCreateValue && (this.createUrlValue || this.createModalValue || this.createEventValue)) {
            const create = document.createElement('button');
            create.type = 'button';
            create.className = 'dropdown-item typeahead-item typeahead-location-create';
            create.textContent = this.createLabelValue || `+ Создать «${q}»`;
            create.addEventListener('mousedown', e => { e.preventDefault(); this._create(q); });
            this._menu.appendChild(create);
        }
        if (q.length >= this.minLengthValue) {
            this._setLocationPending('local', true);
            this._debounce = setTimeout(() => this._fetchLocationLocal(q, 1), 250);
        } else {
            this._groupMessage(this._localGroup, 'Ничего не найдено');
        }
        if (Array.from(q.replace(/\s/g, '')).length >= 3) {
            this._setLocationPending('address', true);
            this._setLocationPending('party', true);
            this._secondaryDebounce = setTimeout(() => {
                this._fetchLocationExternal(q, 'address');
                this._fetchLocationExternal(q, 'party');
            }, 300);
        } else {
            this._groupMessage(this._secondaryGroup, 'Введите не менее 3 символов');
        }
        this._show();
    }

    _setLocationPending(source, pending) {
        if (pending) this._locationPending.add(source);
        else this._locationPending.delete(source);
        this._locationLoading.hidden = this._locationPending.size === 0;
    }

    async _fetchLocationLocal(q, page) {
        const generation = this._groupGeneration;
        const group = this._localGroup;
        const controller = new AbortController();
        this._localAbort = controller;
        this._groupLoadingMore = true;
        this._locationRetry?.remove();
        this._locationRetry = null;
        this._setLocationPending('local', true);
        if (page === 1) group.replaceChildren();
        const timeout = setTimeout(() => controller.abort(), 15000);
        this._reposition();
        try {
            const url = new URL(this.endpointValue, window.location.origin);
            url.searchParams.set('q', q);
            url.searchParams.set('page', String(page));
            if (this.parentFieldValue) url.searchParams.set(this.parentParamValue || 'parentId', this._parentValue());
            const response = await fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' }, signal: controller.signal });
            if (!response.ok || response.redirected) throw new Error('Search unavailable');
            const json = await response.json();
            const data = json.data ?? json;
            const items = Array.isArray(data) ? data : data.items;
            if (!Array.isArray(items)) throw new Error('Invalid response');
            if (generation !== this._groupGeneration) return;
            this._groupPage = page;
            this._groupHasMore = data.hasMore === true;
            this._localItems.push(...items);
            items.forEach(item => this._appendGroupedItem(group, item, false, true));
            if (!this._localItems.length) this._groupMessage(group, 'Точки не найдены');
        } catch (error) {
            if (generation !== this._groupGeneration) return;
            this._groupHasMore = false;
            if (page === 1) group.replaceChildren();
            const retry = document.createElement('button');
            retry.type = 'button';
            retry.className = 'dropdown-item typeahead-item';
            retry.textContent = 'Поиск точек временно недоступен. Повторить';
            retry.addEventListener('mousedown', e => { e.preventDefault(); this._fetchLocationLocal(q, page); });
            this._locationRetry = retry;
            group.appendChild(retry);
        } finally {
            clearTimeout(timeout);
            if (generation === this._groupGeneration) {
                this._groupLoadingMore = false;
                this._localAbort = null;
                this._setLocationPending('local', false);
                this._reposition();
            }
        }
    }

    async _fetchLocationExternal(q, source) {
        const generation = this._groupGeneration;
        const party = source === 'party';
        const group = party ? this._partyGroup : this._secondaryGroup;
        const abortField = party ? '_partyAbort' : '_secondaryAbort';
        const label = party ? 'организаций' : 'адресов';
        const controller = new AbortController();
        this[abortField] = controller;
        const timeout = setTimeout(() => controller.abort(), 15000);
        this._setLocationPending(source, true);
        this._reposition();
        try {
            const response = await fetch(party ? this.partyEndpointValue : this.secondaryEndpointValue, {
                method: 'POST', credentials: 'same-origin', signal: controller.signal,
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': this.secondaryCsrfValue },
                body: JSON.stringify({ query: q }),
            });
            if (!response.ok || response.redirected || !response.headers.get('content-type')?.toLowerCase().includes('application/json')) throw new Error('Search unavailable');
            const data = await response.json();
            if (!Array.isArray(data.items) || data.items.some(item => !item || typeof item.label !== 'string' || (this.secondarySourceValue && item.source !== this.secondarySourceValue))) throw new Error('Invalid response');
            if (generation !== this._groupGeneration) return;
            group.replaceChildren();
            data.items.forEach(item => this._appendGroupedItem(group, item, true, true));
            if (!data.items.length) this._groupMessage(group, `Подсказки ${label} не найдены`);
        } catch (error) {
            if (generation !== this._groupGeneration) return;
            this._groupMessage(group, `Поиск ${label} временно недоступен`);
        } finally {
            clearTimeout(timeout);
            if (generation === this._groupGeneration) {
                this[abortField] = null;
                this._setLocationPending(source, false);
                this._reposition();
            }
        }
    }

    _startGrouped(q) {
        if (this._debounce) clearTimeout(this._debounce);
        this._debounce = null;
        this._menu.replaceChildren();
        this._menu.classList.add('typeahead-grouped');
        this._activeIndex = -1;
        this._groupQuery = q;
        this._groupPage = 0;
        this._groupHasMore = false;
        this._localItems = [];
        this._localGroup = this._makeGroup('Мои точки');
        this._secondaryGroup = this._makeGroup('Адресные подсказки', false);
        if (this.allowCreateValue && (this.createUrlValue || this.createModalValue || this.createEventValue)) {
            const create = document.createElement('button');
            create.type = 'button';
            create.className = 'dropdown-item typeahead-item text-primary';
            create.textContent = this.createLabelValue || `+ Создать «${q}»`;
            create.addEventListener('mousedown', e => { e.preventDefault(); this._create(q); });
            this._menu.appendChild(create);
        }
        if (q.length >= this.minLengthValue) {
            this._groupMessage(this._localGroup, 'Ожидание поиска…');
            this._debounce = setTimeout(() => this._fetchGroupedLocal(q, 1), 250);
        } else {
            this._groupMessage(this._localGroup, 'Ничего не найдено');
        }
        if (Array.from(q.replace(/\s/g, '')).length < 3) {
            this._groupMessage(this._secondaryGroup, 'Введите не менее 3 символов');
        } else {
            this._groupMessage(this._secondaryGroup, 'Ожидание поиска…');
            this._secondaryDebounce = setTimeout(() => this._fetchSecondary(q), 300);
        }
        this._show();
    }

    _makeGroup(title, showHeading = true) {
        const block = document.createElement('div');
        block.className = 'typeahead-group-block rounded p-1 mx-2 mb-2';
        block.setAttribute('role', 'group');
        block.setAttribute('aria-label', title);
        if (showHeading) {
            const heading = document.createElement('div');
            heading.className = 'dropdown-header';
            heading.textContent = title;
            block.appendChild(heading);
        }
        const group = document.createElement('div');
        group.className = 'typeahead-group';
        group.addEventListener('scroll', () => {
            if (group !== this._localGroup || !this._groupHasMore || this._groupLoadingMore) return;
            if (group.scrollTop + group.clientHeight >= group.scrollHeight - 24) this._fetchGroupedLocal(this._groupQuery, this._groupPage + 1);
        });
        block.appendChild(group);
        this._menu.appendChild(block);
        return group;
    }

    _groupMessage(group, text, append = false) {
        if (!append) group.replaceChildren();
        const message = document.createElement('div');
        message.className = 'dropdown-item-text text-body-secondary';
        message.textContent = text;
        group.appendChild(message);
        return message;
    }

    _groupSpinner(group, append, label) {
        if (!append) group.replaceChildren();
        const container = document.createElement('div');
        container.className = 'dropdown-item-text text-body-secondary';
        const template = document.getElementById('typeahead-loading-template');
        if (template) {
            container.appendChild(template.content.cloneNode(true));
            const accessible = container.querySelector('.visually-hidden');
            if (accessible) accessible.textContent = label;
        } else {
            container.textContent = label;
            container.setAttribute('role', 'status');
        }
        group.appendChild(container);
        return container;
    }

    async _fetchGroupedLocal(q, page) {
        const generation = this._groupGeneration;
        const group = this._localGroup;
        const controller = new AbortController();
        this._localAbort = controller;
        this._groupLoadingMore = true;
        const spinner = this._groupSpinner(group, page > 1, 'Загрузка точек…');
        this._reposition();
        try {
            const url = new URL(this.endpointValue, window.location.origin);
            url.searchParams.set('q', q);
            url.searchParams.set('page', String(page));
            if (this.parentFieldValue) url.searchParams.set(this.parentParamValue || 'parentId', this._parentValue());
            const response = await fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' }, signal: controller.signal });
            if (!response.ok || response.redirected) throw new Error('Search unavailable');
            const json = await response.json();
            const data = json.data ?? json;
            const items = Array.isArray(data) ? data : data.items;
            if (!Array.isArray(items)) throw new Error('Invalid response');
            if (generation !== this._groupGeneration) return;
            spinner.remove();
            this._groupPage = page;
            this._groupHasMore = data.hasMore === true;
            this._localItems.push(...items);
            items.forEach(item => this._appendGroupedItem(group, item, false));
            if (!this._localItems.length) this._groupMessage(group, 'Ничего не найдено');
        } catch (error) {
            if (generation !== this._groupGeneration) return;
            spinner.remove();
            this._groupHasMore = false;
            this._groupMessage(group, 'Поиск временно недоступен', page > 1);
        } finally {
            if (generation === this._groupGeneration) {
                this._groupLoadingMore = false;
                this._localAbort = null;
                this._reposition();
            }
        }
    }

    async _fetchSecondary(q) {
        const generation = this._groupGeneration;
        const group = this._secondaryGroup;
        const controller = new AbortController();
        this._secondaryAbort = controller;
        const timeout = setTimeout(() => controller.abort(), 15000);
        this._groupSpinner(group, false, 'Загрузка адресов DaData…');
        this._reposition();
        try {
            const response = await fetch(this.secondaryEndpointValue, {
                method: 'POST', credentials: 'same-origin', signal: controller.signal,
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': this.secondaryCsrfValue },
                body: JSON.stringify({ query: q }),
            });
            if (!response.ok || response.redirected || !response.headers.get('content-type')?.toLowerCase().includes('application/json')) throw new Error('Search unavailable');
            const data = await response.json();
            if (!Array.isArray(data.items) || data.items.some(item => !item || typeof item.label !== 'string' || (this.secondarySourceValue && item.source !== this.secondarySourceValue))) throw new Error('Invalid response');
            if (generation !== this._groupGeneration) return;
            group.replaceChildren();
            data.items.slice(0, 10).forEach(item => this._appendGroupedItem(group, item, true));
            if (!data.items.length) this._groupMessage(group, 'Ничего не найдено');
        } catch (error) {
            if (generation !== this._groupGeneration) return;
            this._groupMessage(group, 'Подсказки временно недоступны');
        } finally {
            clearTimeout(timeout);
            if (generation === this._groupGeneration) {
                this._secondaryAbort = null;
                this._reposition();
            }
        }
    }

    _appendGroupedItem(group, item, secondary, flat = false) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'dropdown-item typeahead-item rounded mb-1';
        if (flat) button.className += ' typeahead-location-item';
        else if (!secondary && this.verticalResultsValue) button.className += ' flex-column align-items-start gap-0';
        const content = flat ? document.createElement('span') : button;
        if (flat) {
            content.className = 'typeahead-location-content';
            button.appendChild(content);
        }
        const main = document.createElement('span');
        const details = [];
        main.className = (!secondary || flat) && this.verticalResultsValue ? 'ta-main text-break' : 'ta-main';
        const display = !secondary && this.displayFieldValue && item[this.displayFieldValue];
        main.textContent = secondary ? item.label : (display || item[this.mainFieldValue] || '');
        content.appendChild(main);
        if (flat && secondary && (item.enterprise || (item.country && !item.label.includes(item.country)))) {
            const aux = document.createElement('span');
            aux.className = 'ta-aux text-wrap text-break';
            aux.textContent = [item.country && !item.label.includes(item.country) ? item.country : '', item.enterprise].filter(Boolean).join(', ');
            content.appendChild(aux);
            details.push(aux.textContent);
        }
        if (!secondary) this.auxFieldsValue.forEach(a => {
            if (!item[a.field] || (a.requiresDisplay && !display)) return;
            const aux = document.createElement('span');
            aux.className = this.verticalResultsValue ? 'ta-aux text-wrap text-break' : 'ta-aux';
            aux.textContent = (a.label ? a.label + ' ' : '') + item[a.field];
            content.appendChild(aux);
            details.push(aux.textContent);
        });
        if (flat) button.title = [main.textContent, ...details].filter(Boolean).join(' — ');
        if (flat && !secondary && item.isRoute === true) {
            const star = document.createElement('i');
            star.className = 'bi bi-star-fill typeahead-location-star';
            star.setAttribute('role', 'img');
            star.setAttribute('aria-label', 'В моих маршрутах');
            button.appendChild(star);
        }
        button.addEventListener('mousedown', e => { e.preventDefault(); this._choose(item); });
        group.appendChild(button);
    }

    _render(items, q, append) {
        if (!append) {
            this._menu.innerHTML = '';
            this._items = [];
            this._activeIndex = -1;
        }
        const startIdx = this._items.length;
        this._items = this._items.concat(items);

        items.forEach((it, i) => {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'dropdown-item typeahead-item';
            if (this.verticalResultsValue) btn.className += ' flex-column align-items-start gap-0';
            const main = document.createElement('span');
            main.className = this.verticalResultsValue ? 'ta-main text-break' : 'ta-main';
            const display = this.displayFieldValue && it[this.displayFieldValue];
            main.textContent = display || it[this.mainFieldValue] || '';
            btn.appendChild(main);
            this.auxFieldsValue.forEach(a => {
                const val = it[a.field];
                if (val && (!a.requiresDisplay || display)) {
                    const aux = document.createElement('span');
                    aux.className = this.verticalResultsValue ? 'ta-aux text-wrap text-break' : 'ta-aux';
                    aux.textContent = (a.label ? a.label + ' ' : '') + val;
                    btn.appendChild(aux);
                }
            });
            const idx = startIdx + i;
            btn.addEventListener('mousedown', e => { e.preventDefault(); this._choose(this._items[idx]); });
            this._menu.appendChild(btn);
        });

        if (!append) {
            const exact = this._items.some(it => String(it[this.mainFieldValue] ?? '').toLocaleLowerCase() === q.toLocaleLowerCase());
            if (this.allowCreateValue && (this.createUrlValue || this.createModalValue || this.createEventValue) && !exact) {
                const c = document.createElement('button');
                c.type = 'button';
                c.className = 'dropdown-item typeahead-item text-primary';
                const span = document.createElement('span');
                span.textContent = this.createLabelValue || `+ Создать «${q}»`;
                c.appendChild(span);
                c.addEventListener('mousedown', e => { e.preventDefault(); this._create(q); });
                this._menu.appendChild(c);
            }
            if (0 === this._menu.children.length) {
                const n = document.createElement('span');
                n.className = 'dropdown-item-text text-body-secondary';
                n.textContent = 'Ничего не найдено.';
                this._menu.appendChild(n);
            }
        }
        this._show();
    }

    _onScroll() {
        if (this.partyEndpointValue) {
            const m = this._menu;
            if (this._groupHasMore && !this._groupLoadingMore && m.scrollTop + m.clientHeight >= m.scrollHeight - 24) {
                this._fetchLocationLocal(this._groupQuery, this._groupPage + 1);
            }
            return;
        }
        if (!this._hasMore || this._loadingMore) return;
        const m = this._menu;
        if (m.scrollTop + m.clientHeight >= m.scrollHeight - 24) {
            this._loadingMore = true;
            this._fetch(this._query, this._page + 1, true);
        }
    }

    _choose(item) {
        if (!item) return;
        this._pendingSelection = false;
        this.element.value = item[this.mainFieldValue] ?? item.label ?? '';
        this._hidden.value = item.id ?? '';
        this._hiddenTitle.value = item[this.mainFieldValue] ?? item.label ?? '';
        this.element.dispatchEvent(new CustomEvent('typeahead:selected', { detail: item, bubbles: true }));
        this._clearHint();
        this._hide();
        this._emitChange();
    }

    _create(title) {
        const trimmed = title.trim();
        if ('' === trimmed) return;
        this._hide();

        if (this.createEventValue) {
            this.element.dispatchEvent(new CustomEvent('typeahead:create', { detail: { query: trimmed }, bubbles: true }));
            return;
        }
        if (this.createModalValue) {
            this._openCreateModal(trimmed);
            return;
        }
        if (this.createUrlValue) {
            this._quickCreate(trimmed);
        }
    }

    async _quickCreate(title) {
        const body = { title };
        if (this.parentFieldValue) {
            const pv = this._parentValue();
            if ('' === pv) { alert('Сначала выберите вышестоящее поле.'); return; }
            body[this.parentParamValue || 'parentId'] = pv;
        }
        if ('' !== this.counterpartyNameValue) {
            const cp = document.querySelector(`input[name="${this.counterpartyNameValue}"]`);
            if (!cp || '' === cp.value) {
                alert('Сначала выберите заказчика — новый проект создаётся под ним.');
                return;
            }
            body.counterpartyId = cp.value;
        }

        try {
            const resp = await fetch(this.createUrlValue, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify(body),
            });
            const json = await resp.json();
            if (201 === resp.status) {
                this._choose(json.data ?? json);
                return;
            }
            alert(json.message || 'Не удалось создать запись.');
        } catch (e) {
            alert('Сетевая ошибка при создании.');
        }
    }

    _openCreateModal(prefillTitle) {
        const el = document.querySelector(`[data-controller~="${this.createModalValue}"]`);
        const app = window.Stimulus;
        if (!el || !app) {
            alert('Форма создания недоступна на этой странице.');
            return;
        }
        const ctrl = app.getControllerForElementAndIdentifier(el, this.createModalValue);
        if (ctrl && typeof ctrl.open === 'function') ctrl.open(prefillTitle, this);
    }

    // Колбэк из модалки создания: подставить созданную сущность ({id, title, …}).
    addCreated(created) {
        this._choose(created);
    }

    // Ручная правка адреса подтверждает переход к отдельным полям, не сбрасывая их значения.
    acceptManualInput() {
        this._pendingSelection = false;
        this._hide();
        this._clearHint();
    }

    cancelSearch() {
        this._hide();
    }

    ensureSelection() {
        if (!this._pendingSelection) return true;
        this._hint.classList.remove('d-none');
        this.element.dispatchEvent(new CustomEvent('typeahead:invalid', { bubbles: true }));
        this.element.focus();
        return false;
    }

    _emitChange() {
        this._hidden.dispatchEvent(new Event('change', { bubbles: true }));
    }

    _parentValue() {
        const p = this.parentFieldValue ? document.querySelector(`input[name="${this.parentFieldValue}"]`) : null;
        return p ? p.value.trim() : '';
    }

    // Родитель водопада сменился (change всплыл до document) — сбрасываем свой выбор и пересчитываем доступность.
    _onParentChange(e) {
        if (!e.target || e.target.name !== this.parentFieldValue) return;
        this._clearSelection();
        this._syncParentState();
    }

    // Доступность зависимого поля: есть значение родителя → включено; нет → выключено с подсказкой.
    _syncParentState() {
        if (!this.parentFieldValue) return;
        const has = '' !== this._parentValue();
        this.element.disabled = !has;
        this.element.placeholder = has
            ? this._basePlaceholder
            : (this.parentEmptyPlaceholderValue || 'Сначала выберите вышестоящее поле');
    }

    _clearSelection() {
        this.element.value = '';
        this._hidden.value = '';
        this._hiddenTitle.value = '';
        this._clearHint();
        this._hide();
        this._emitChange();
    }

    _onKeydown(e) {
        if (!this._menu.classList.contains('show')) return;
        const btns = Array.from(this._menu.querySelectorAll('button.dropdown-item'));
        if ('ArrowDown' === e.key) { e.preventDefault(); this._move(1, btns); }
        else if ('ArrowUp' === e.key) { e.preventDefault(); this._move(-1, btns); }
        else if ('Enter' === e.key) {
            const active = btns.find(button => button.classList.contains('active'));
            if (active) { e.preventDefault(); active.dispatchEvent(new MouseEvent('mousedown')); }
        } else if ('Escape' === e.key) { this._hide(); }
    }

    _move(dir, btns) {
        if (0 === btns.length) return;
        const current = btns.findIndex(button => button.classList.contains('active'));
        this._activeIndex = (current + dir + btns.length) % btns.length;
        btns.forEach((b, i) => b.classList.toggle('active', i === this._activeIndex));
        btns[this._activeIndex].scrollIntoView({ block: 'nearest' });
    }

    _onBlur() {
        if (this.element.dataset?.manualAddress === 'true') return;
        if ('' !== this.element.value.trim() && '' === this._hidden.value) {
            this._hint.classList.remove('d-none');
        }
    }

    _onDocPointer(e) {
        if (this.element.contains(e.target) || this._menu.contains(e.target)) return;
        this._hide();
    }

    _loadingState() {
        this._menu.innerHTML = '<span class="dropdown-item-text text-body-secondary">Идёт поиск…</span>';
        this._show();
    }

    _reposition(event) {
        if (event?.target?.nodeType && this._menu.contains(event.target)) return;
        const r = this.element.getBoundingClientRect();
        this._menu.style.position = 'fixed';
        this._menu.style.left = `${Math.round(r.left)}px`;
        this._menu.style.width = `${Math.round(r.width)}px`;
        if (!this.secondaryEndpointValue || !this._menu.classList.contains('show')) {
            this._menu.style.top = `${Math.round(r.bottom + 4)}px`;
            return;
        }

        const viewport = window.visualViewport;
        const left = viewport?.offsetLeft ?? 0;
        const width = Math.min(r.width, viewport?.width ?? window.innerWidth);
        const right = left + (viewport?.width ?? window.innerWidth);
        this._menu.style.left = `${Math.round(Math.max(left, Math.min(r.left, right - width)))}px`;
        this._menu.style.width = `${Math.round(width)}px`;
        const top = viewport?.offsetTop ?? 0;
        const bottom = top + (viewport?.height ?? window.innerHeight);
        const above = Math.max(0, r.top - top - 4);
        const below = Math.max(0, bottom - r.bottom - 4);
        this._menu.style.maxHeight = '';
        const height = this._menu.getBoundingClientRect().height;
        const openAbove = height > below && above > below;
        const available = openAbove ? above : below;
        this._menu.style.maxHeight = this.partyEndpointValue ? `min(18rem, ${Math.floor(available)}px)` : `${Math.floor(available)}px`;
        this._menu.style.top = `${Math.round(openAbove ? r.top - 4 - Math.min(height, available) : r.bottom + 4)}px`;
    }

    _attachReposition() {
        window.addEventListener('scroll', this._reposition, true);
        window.addEventListener('resize', this._reposition);
        if (this.secondaryEndpointValue) {
            window.visualViewport?.addEventListener('scroll', this._reposition);
            window.visualViewport?.addEventListener('resize', this._reposition);
        }
    }

    _detachReposition() {
        window.removeEventListener('scroll', this._reposition, true);
        window.removeEventListener('resize', this._reposition);
        if (this.secondaryEndpointValue) {
            window.visualViewport?.removeEventListener('scroll', this._reposition);
            window.visualViewport?.removeEventListener('resize', this._reposition);
        }
    }

    _show() {
        this._menu.classList.add('show');
        this._reposition();
        if (this.secondaryEndpointValue) this.element.setAttribute('aria-expanded', 'true');
        this._attachReposition();
    }

    _hide() {
        this._cancelGrouped();
        this._seq += 1;
        this._loadingMore = false;
        if (this._debounce) {
            clearTimeout(this._debounce);
            this._debounce = null;
        }
        this._menu.classList.remove('show');
        if (this.secondaryEndpointValue) this.element.setAttribute('aria-expanded', 'false');
        this._menu.classList.remove('typeahead-grouped');
        if (this.secondaryEndpointValue) this._menu.replaceChildren();
        this._activeIndex = -1;
        this._detachReposition();
    }

    _clearHint() { this._hint.classList.add('d-none'); }
}
