import { Controller } from '@hotwired/stimulus';

/**
 * Модалка выбора направлений для автоподбора. Checkbox модалки — черновик:
 * только «Применить» переносит его в скрытые поля формы (компактный JSON + режим);
 * отмена/закрытие не меняют применённый выбор.
 */
export default class extends Controller {
    static targets = ['modal', 'list', 'search', 'filter', 'selectVisible', 'selectedCount', 'visibleCount', 'allCount', 'selectedFilterCount', 'unselectedCount', 'totalCount', 'cardState', 'cardList', 'empty', 'format', 'compact', 'fallback', 'openButton', 'updateNotice', 'noticeMessage', 'previousContainer', 'previousSelection', 'refreshButton', 'applyButton'];

    connect() {
        this.applied = this.readApplied();
        this.draftOpen = false;
        this.pendingSelectionHtml = null;
        this.restoreFocus = () => this.returnFocus?.focus({ preventScroll: true });
        this.focusSearch = () => { if (this.hasSearchTarget) this.searchTarget.focus({ preventScroll: true }); };
        this.closeDraft = () => {
            this.draftOpen = false;
            if (this.pendingSelectionHtml !== null) this.acceptUpdatedList();
            this.hideUpdateNotice();
        };
        this.modalTarget.addEventListener('hidden.bs.modal', this.restoreFocus);
        this.modalTarget.addEventListener('hide.bs.modal', this.closeDraft);
        this.modalTarget.addEventListener('shown.bs.modal', this.focusSearch);
        if (window.bootstrap?.Modal && this.hasFormatTarget && this.hasFallbackTarget && this.hasOpenButtonTarget && this.hasCompactTarget) {
            this.fallbackTarget.disabled = true;
            this.fallbackTarget.hidden = true;
            this.compactTargets.forEach((input) => { input.disabled = false; });
            this.formatTarget.value = 'compact';
            this.openButtonTarget.hidden = false;
        }
    }

    disconnect() {
        this.modalTarget.removeEventListener('hidden.bs.modal', this.restoreFocus);
        this.modalTarget.removeEventListener('hide.bs.modal', this.closeDraft);
        this.modalTarget.removeEventListener('shown.bs.modal', this.focusSearch);
    }

    refresh() {
        this.applied = this.readApplied();
        this.updateCard();
    }

    open(event) {
        event.preventDefault();
        this.returnFocus = event.currentTarget;
        this.applied = this.readApplied();
        this.draftOpen = true;
        if (this.hasSearchTarget) this.searchTarget.value = '';
        this.setFilter('all');
        this.renderDraft();
        window.bootstrap?.Modal?.getOrCreateInstance(this.modalTarget)?.show();
    }

    apply() {
        if (this.pendingSelectionHtml !== null) return;
        const checked = this.checkboxIndexes(true);
        const unchecked = this.checkboxIndexes(false);
        const mode = this.modeFor(checked, unchecked);

        this.writeApplied(mode, checked.length <= unchecked.length ? checked : unchecked);
        this.applied = this.readApplied();
        this.updateCard();
        this.draftOpen = false;
        window.bootstrap?.Modal?.getOrCreateInstance(this.modalTarget)?.hide();
    }

    /** Обновляет список, не применяя незавершённые отметки к форме листа. */
    replaceList(html, sameSnapshot = false) {
        if (!this.hasListTarget) return true;
        if (!this.draftOpen) {
            this.listTarget.innerHTML = html;
            this.pendingSelectionHtml = null;
            this.hideUpdateNotice();

            return true;
        }
        if (sameSnapshot && this.pendingSelectionHtml === null) return true;

        const previous = this.draftRows(this.listTarget);
        const replacement = this.listTarget.cloneNode(false);
        replacement.innerHTML = html;
        const current = this.draftRows(replacement);
        if (!this.hasUniqueIds(previous) || !this.hasUniqueIds(current)) {
            this.pendingSelectionHtml = html;
            this.showUpdateNotice('Список изменился, но однозначно перенести отметки нельзя. Сверьте прежний выбор и откройте обновлённый список.', previous, true);

            return false;
        }

        const selected = new Map(previous.map((row) => [row.id, row.checked]));
        const focusedId = previous.find((row) => row.box === this.listTarget.ownerDocument?.activeElement)?.id;
        const currentIds = new Set(current.map((row) => row.id));
        for (const row of current) row.box.checked = selected.get(row.id) ?? false;
        this.listTarget.replaceChildren(...replacement.childNodes);
        this.pendingSelectionHtml = null;
        this.showUpdateNotice('Список обновился. Проверьте отметки перед применением.', previous.filter((row) => !currentIds.has(row.id)), false);
        this.renderVisibility();
        if (focusedId) {
            const focused = current.find((row) => row.id === focusedId)?.box;
            if (focused && !focused.closest('.wb-select-row')?.hidden) focused.focus({ preventScroll: true });
            else if (this.hasSearchTarget) this.searchTarget.focus({ preventScroll: true });
        }

        return true;
    }

    acceptUpdatedList() {
        if (this.pendingSelectionHtml === null) return;
        const previous = this.draftRows(this.listTarget);
        this.listTarget.innerHTML = this.pendingSelectionHtml;
        this.pendingSelectionHtml = null;
        this.eachCheckbox((box) => { box.checked = false; });
        this.showUpdateNotice('Сверьте прежний выбор и отметьте направления заново.', previous, false);
        this.renderVisibility();
    }

    draftRows(list) {
        return Array.from(list.querySelectorAll('.wb-select-row'), (row) => ({
            id: row.dataset.destinationId ?? '',
            title: [row.querySelector('strong')?.textContent, row.querySelector('small')?.textContent].filter(Boolean).join(' — '),
            box: row.querySelector('input[type="checkbox"]'),
        })).filter((row) => row.box).map((row) => ({ ...row, checked: row.box.checked }));
    }

    hasUniqueIds(rows) {
        const ids = rows.map((row) => row.id);
        return ids.every((id) => id !== '') && new Set(ids).size === ids.length;
    }

    showUpdateNotice(message, previous, pending) {
        if (this.hasUpdateNoticeTarget) this.updateNoticeTarget.hidden = false;
        if (this.hasNoticeMessageTarget) this.noticeMessageTarget.textContent = message;
        if (this.hasPreviousContainerTarget) this.previousContainerTarget.hidden = previous.length === 0;
        if (this.hasPreviousSelectionTarget) {
            this.previousSelectionTarget.textContent = previous.map((row) => `${row.title}: ${row.checked ? 'выбрано' : 'не выбрано'}`).join('; ');
        }
        if (this.hasRefreshButtonTarget) this.refreshButtonTarget.hidden = !pending;
        if (this.hasApplyButtonTarget) this.applyButtonTarget.disabled = pending;
    }

    hideUpdateNotice() {
        if (this.hasUpdateNoticeTarget) this.updateNoticeTarget.hidden = true;
        if (this.hasPreviousContainerTarget) {
            this.previousContainerTarget.hidden = true;
            this.previousContainerTarget.open = false;
        }
        if (this.hasPreviousSelectionTarget) this.previousSelectionTarget.textContent = '';
        if (this.hasRefreshButtonTarget) this.refreshButtonTarget.hidden = true;
        if (this.hasApplyButtonTarget) this.applyButtonTarget.disabled = false;
    }

    search() {
        this.renderVisibility();
    }

    filter(event) {
        this.setFilter(event.currentTarget.dataset.filter);
        this.renderVisibility();
    }

    setFilter(filter) {
        this.filterTargets.forEach((button) => {
            const active = button.dataset.filter === filter;
            button.classList.toggle('active', active);
            button.setAttribute('aria-pressed', active ? 'true' : 'false');
        });
    }

    change(event) {
        this.renderVisibility();
        if (this.hasSearchTarget && event.currentTarget.closest('.wb-select-row')?.hidden) this.searchTarget.focus({ preventScroll: true });
    }

    selectAll() {
        this.eachCheckbox((box) => { box.checked = true; });
        this.renderVisibility();
    }

    clearAll() {
        this.eachCheckbox((box) => { box.checked = false; });
        this.renderVisibility();
    }

    selectVisible() {
        const query = (this.hasSearchTarget ? this.searchTarget.value : '').trim().toLowerCase();
        const filter = this.activeFilter();
        const matches = [];
        this.eachCheckbox((box, row) => {
            if (this.matches(row, query, filter, box)) matches.push(box);
        });
        matches.forEach((box) => { box.checked = true; });
        this.renderVisibility();
    }

    // --- helpers ---

    readApplied() {
        const form = this.modalTarget.closest('.wb-sheet-screen').querySelector('#waybill-form') || this.element.closest('form');
        const signature = form?.querySelector('input[name="destinationSnapshotSignature"]')?.value ?? '';
        if (signature !== (this.element.dataset.destinationCurrentSignature ?? '')) return new Set();
        const mode = form?.querySelector('input[name="destinationSelectionMode"]')?.value ?? 'all';
        const raw = form?.querySelector('input[name="destinationSelection"]')?.value ?? '[]';
        let indexes = [];
        try { indexes = JSON.parse(raw) || []; } catch (e) { /* пустой список */ }
        const count = this.checkboxCount();
        const selected = new Set();
        if (mode === 'all') {
            for (let i = 0; i < count; i++) selected.add(i);
        } else if (mode === 'include') {
            for (const i of indexes) selected.add(i);
        } else if (mode === 'exclude') {
            const excluded = new Set(indexes);
            for (let i = 0; i < count; i++) if (!excluded.has(i)) selected.add(i);
        }
        return selected;
    }

    renderDraft() {
        this.eachCheckbox((box, row) => {
            box.checked = this.applied.has(Number(row.dataset.destinationIndex));
        });
        this.renderVisibility();
    }

    renderVisibility() {
        if (this.pendingSelectionHtml !== null) {
            this.showUpdateNotice('Список изменился, но однозначно перенести отметки нельзя. Сверьте прежний выбор и откройте обновлённый список.', this.draftRows(this.listTarget), true);
        }
        const query = (this.hasSearchTarget ? this.searchTarget.value : '').trim().toLowerCase();
        const filter = this.activeFilter();
        let visible = 0;
        let selected = 0;
        let total = 0;
        this.eachCheckbox((box, row) => {
            total++;
            if (box.checked) selected++;
            const match = this.matches(row, query, filter, box);
            row.hidden = !match;
            if (match) visible++;
        });
        if (this.hasVisibleCountTarget) this.visibleCountTarget.textContent = String(visible);
        if (this.hasSelectedCountTarget) this.selectedCountTarget.textContent = String(selected);
        if (this.hasAllCountTarget) this.allCountTarget.textContent = String(total);
        if (this.hasSelectedFilterCountTarget) this.selectedFilterCountTarget.textContent = String(selected);
        if (this.hasUnselectedCountTarget) this.unselectedCountTarget.textContent = String(total - selected);
        if (this.hasTotalCountTarget) this.totalCountTarget.textContent = String(total);
        if (this.hasSelectVisibleTarget) {
            this.selectVisibleTarget.hidden = !query && filter === 'all';
            this.selectVisibleTarget.textContent = `Выбрать показанные (${visible})`;
        }
        if (this.hasEmptyTarget) this.emptyTarget.hidden = visible > 0 || total === 0;
    }

    matches(row, query, filter, box) {
        if (filter === 'selected' && !box.checked) return false;
        if (filter === 'unselected' && box.checked) return false;
        const text = row.dataset.destinationText || '';
        return text.toLowerCase().includes(query);
    }

    activeFilter() {
        const active = this.filterTargets.find((button) => button.classList.contains('active'));
        return active?.dataset.filter ?? 'all';
    }

    checkboxCount() {
        return this.hasListTarget ? this.listTarget.querySelectorAll('input[type="checkbox"]').length : 0;
    }

    eachCheckbox(fn) {
        if (!this.hasListTarget) return;
        this.listTarget.querySelectorAll('.wb-select-row').forEach((row) => {
            const box = row.querySelector('input[type="checkbox"]');
            if (box) fn(box, row);
        });
    }

    checkboxIndexes(checked) {
        const result = [];
        this.eachCheckbox((box, row) => {
            if (box.checked === checked) result.push(Number(row.dataset.destinationIndex));
        });
        result.sort((a, b) => a - b);
        return result;
    }

    modeFor(checked, unchecked) {
        const total = this.checkboxCount();
        if (checked.length === total) return 'all';
        if (checked.length === 0) return 'include';
        return checked.length <= unchecked.length ? 'include' : 'exclude';
    }

    writeApplied(mode, indexes) {
        const form = this.modalTarget.closest('.wb-sheet-screen').querySelector('#waybill-form') || this.element.closest('form');
        if (!form) return;
        const modeInput = form.querySelector('input[name="destinationSelectionMode"]');
        const selectionInput = form.querySelector('input[name="destinationSelection"]');
        const signatureInput = form.querySelector('input[name="destinationSnapshotSignature"]');
        if (modeInput) modeInput.value = mode;
        if (selectionInput) selectionInput.value = JSON.stringify(indexes);
        if (signatureInput) signatureInput.value = this.element.dataset.destinationCurrentSignature ?? '';
    }

    updateCard() {
        if (!this.hasCardStateTarget) return;
        const checked = this.applied ?? this.readApplied();
        const total = this.checkboxCount();
        if (checked.size === 0) {
            this.cardStateTarget.textContent = 'Направления не выбраны';
        } else if (checked.size === total) {
            this.cardStateTarget.textContent = `Все ${total} направлений`;
        } else {
            this.cardStateTarget.textContent = `Выбрано ${checked.size} из ${total}`;
        }
        if (this.hasCardListTarget) {
            const names = [];
            this.eachCheckbox((box, row) => {
                if (checked.has(Number(row.dataset.destinationIndex))) names.push(row.querySelector('strong')?.textContent ?? '');
            });
            this.cardListTarget.textContent = `${names.slice(0, 3).filter(Boolean).join(', ')}${names.length > 3 ? ` +${names.length - 3}` : ''}`;
        }
    }
}
