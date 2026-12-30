import { Controller } from '@hotwired/stimulus';
import { updateLocationCard, refreshLocationCardActions } from '../location_card.js';
import { formatStreet } from '../location_address.js';
import { showToast } from '../flash_toast.js';

const locationFields = ['locationId', 'country', 'city', 'cityType', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude'];
const settlementAbbreviations = { city: 'г.', village: 'д.', selo: 'с.', settlement: 'п.', khutor: 'х.', urban_settlement: 'пгт' };
const tripAnimationDuration = 200;
const earliestCalendarDate = '0001-01-01';
const latestCalendarDate = '9999-12-31';
const timelineMonths = ['янв', 'фев', 'мар', 'апр', 'мая', 'июн', 'июл', 'авг', 'сен', 'окт', 'ноя', 'дек'];
const journalMonths = ['января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
const timelineMaxDots = 3;
const timelineMinAbsenceWidth = 3;
const maxSafeOdometer = BigInt(Number.MAX_SAFE_INTEGER);

function calendarDate(value) {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value || '')) return null;
    const [year, month, day] = value.split('-').map(Number);
    const leap = year % 4 === 0 && (year % 100 !== 0 || year % 400 === 0);
    const days = [31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];

    return year >= 1 && month >= 1 && month <= 12 && day >= 1 && day <= days[month - 1] ? value : null;
}

function addCalendarDays(value, delta) {
    const [year, month, day] = value.split('-').map(Number);
    const shifted = new Date(Date.UTC(year, month - 1, day + delta));

    return `${shifted.getUTCFullYear()}-${String(shifted.getUTCMonth() + 1).padStart(2, '0')}-${String(shifted.getUTCDate()).padStart(2, '0')}`;
}

export default class WaybillFormController extends Controller {
    static targets = ['end', 'startOdometer', 'distance', 'calculated', 'difference', 'differenceText', 'targetRange', 'remaining', 'autopickRemaining', 'remainingLabel', 'autopickState', 'autopickBar', 'autopickBarFill', 'timelineTrack', 'timelineTemplate', 'timelineAbsenceTemplate', 'timelineAbsences', 'timelineDayInfo', 'timelineFrom', 'timelineTo', 'timelineTripCount', 'fuelRemaining', 'fuelNormValue', 'odometerNormValue', 'odometerNormIndicator'];
    static values = { start: String, initialLocation: Object, predecessorDate: String, consumptionRate: String, normStart: String, initialFuel: String, legacyRefuelingTotal: String };

    connect() {
        this.tripStates = new WeakMap();
        this.showJsControls();
        this.tripDetails().forEach((details) => this.prepareTrip(details));
        this.refreshTrips();
        this.refreshRefuelings();
        this.refreshCollectionState('absence');
    }

    disconnect() {
        const requested = this.tripDetails().find((details) => this.tripState(details).requestedOpen);
        this.tripDetails().forEach((details) => {
            this.cancelTripAnimation(details);
            const content = this.tripContent(details);
            details.open = details === requested;
            if (content) content.inert = !details.open;
        });
    }

    editLocation(event) {
        event.preventDefault();
        const screen = this.element.closest('.wb-sheet-screen');
        const editor = screen && this.application.getControllerForElementAndIdentifier(screen, 'location-edit');
        editor?.openLocation({ ...event.currentTarget.dataset });
    }

    locationSaved(event) {
        const screen = this.element.closest('.wb-sheet-screen');
        if (event.target !== screen) return;
        const location = event.detail.location;
        if (this.initialLocationValue?.id === location.id) {
            this.initialLocationValue = { ...this.initialLocationValue, ...location };
        }
        const preservedRows = new Set();
        for (const row of this.element.querySelectorAll('[data-trip-location-id]')) {
            if (row.dataset.tripLocationId !== location.id) continue;
            const host = row.querySelector('[data-controller~="location-fields"]');
            const fields = host && this.application.getControllerForElementAndIdentifier(host, 'location-fields');
            if (this.hasPendingLocationInput(row, fields)) {
                preservedRows.add(row);
                continue;
            }
            const destination = row.querySelector('[data-role="destination"]');
            if (destination) destination.textContent = location.title ?? location.street ?? '';
            fields?.applyLocation?.(location);
        }
        for (const trigger of this.element.querySelectorAll(`[data-location-id="${CSS.escape(location.id)}"]`)) {
            if (preservedRows.has(trigger.closest?.('[data-trip-location-id]'))) continue;
            for (const field of ['country', 'cityType', 'city', 'streetType', 'street', 'house', 'enterprise', 'latitude', 'longitude']) {
                trigger.dataset[`location${field.charAt(0).toUpperCase()}${field.slice(1)}`] = location[field] ?? '';
            }
            trigger.dataset.locationProof = location.approvalProof ?? location.locationProof ?? '';
        }
        this.refreshTrips(false);
        if (preservedRows.size) showToast('В некоторых поездках сохранён незавершённый ввод. Проверьте их перед утверждением.', 'warning');
    }

    hasPendingLocationInput(row, fields) {
        if (fields?.hasLocationIdTarget && fields.locationIdTarget.value !== row.dataset.tripLocationId) return true;
        if (fields?.hasLinkedTarget && fields.linkedTarget.value !== '1') return true;
        const seen = fields?.seenAddressInput?.()?.value;
        if (!seen || !fields?.read) return false;
        const address = fields.read();
        return ['country', 'city', 'cityType', 'streetType', 'street', 'house', 'enterprise']
            .map(field => address[field] ?? '').join('|') !== seen;
    }

    add(event) {
        const kind = event.params.kind;
        const rows = this.rows(kind);
        const template = this.template(kind);
        if (!rows || !template) return;

        if (kind === 'trip') this.refreshTrips();
        const source = kind === 'trip' ? this.lastTripRow() : null;
        rows.appendChild(template.content.cloneNode(true));
        const added = kind === 'trip' ? rows.lastElementChild : null;
        if (source && added) this.copyReturnTrip(source, added);
        if (added) this.prepareTrip(added.querySelector('details'));

        this.renumber(kind);
        this.showJsControls();
        if (kind === 'trip') this.refreshTrips();
        if (kind === 'refueling') this.refreshRefuelings();
        if (kind === 'absence') {
            this.refreshCollectionState('absence');
            this.element?.dispatchEvent?.(new Event('waybill:absences-changed', { bubbles: true }));
        }
        if (added) return this.revealTrip(added);
    }

    remove(event) {
        const kind = event.params.kind;
        const row = event.currentTarget.closest(`[data-waybill-form-target~="${kind}Row"]`);
        if (!row) return;

        const details = row.querySelector?.('details');
        if (details) this.cancelTripAnimation(details);
        row.remove();
        this.renumber(kind);
        if (kind === 'trip') this.refreshTrips();
        if (kind === 'refueling') this.refreshRefuelings();
        if (kind === 'absence') {
            this.refreshCollectionState('absence');
            this.element?.dispatchEvent?.(new Event('waybill:absences-changed', { bubbles: true }));
        }
    }

    insert(event) {
        const row = event.currentTarget.closest('[data-waybill-form-target~="tripRow"]');
        const template = this.template('trip');
        if (!row || !template) return;

        row.after(template.content.cloneNode(true));
        const inserted = row.nextElementSibling;
        if (!inserted) return;
        this.prepareTrip(inserted.querySelector('details'));
        this.input(inserted, 'date').value = this.input(row, 'date').value;
        this.renumber('trip');
        this.showJsControls();
        this.refreshTrips();

        return this.revealTrip(inserted);
    }

    revealTrip(row) {
        const details = row.querySelector('details');
        if (!details) return Promise.resolve(false);

        return this.requestTrip(details, true).then((opened) => {
            const summary = details.querySelector('summary');
            if (!opened || details.isConnected === false || !this.tripState(details).requestedOpen || !summary) return false;

            summary.focus({ preventScroll: true });
            const reducedMotion = details.ownerDocument?.defaultView?.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
            summary.scrollIntoView?.({ behavior: reducedMotion ? 'auto' : 'smooth', block: 'nearest', inline: 'nearest' });

            return true;
        });
    }

    showJsControls() {
        this.element?.querySelectorAll?.('[data-waybill-form-js-control]').forEach((control) => { control.hidden = false; });
    }

    async previewRoute(event) {
        event.preventDefault();
        const button = event.currentTarget;
        if (button.disabled) return;
        button.disabled = true;
        const data = new FormData(this.element);
        const snapshot = JSON.stringify(Array.from(data.entries()));
        let changed = false;
        const markChanged = () => { changed = true; };
        this.element.addEventListener('input', markChanged, true);
        this.element.addEventListener('change', markChanged, true);
        try {
            const response = await fetch(button.dataset.previewUrl, {
                method: 'POST', body: data, headers: { Accept: 'application/json' }, cache: 'no-store',
            });
            const result = await response.json();
            if (!response.ok) {
                if (result.error === 'destination_selection_outdated') {
                    if (changed || snapshot !== JSON.stringify(Array.from(new FormData(this.element).entries())) || this.element.isConnected === false) {
                        showToast('Форма изменилась во время подбора. Проверьте выбор и повторите подбор маршрута.', 'warning');
                        return;
                    }
                    const screen = this.element.closest('.wb-sheet-screen');
                    const routes = screen && this.application?.getControllerForElementAndIdentifier(screen, 'route-destination-modal');
                    const refreshed = await routes?.refreshRoutes();
                    showToast(refreshed
                        ? 'Список направлений обновлён. Проверьте выбор и повторите подбор.'
                        : 'Не удалось обновить список направлений или выбор изменился. Проверьте ввод и попробуйте ещё раз.', 'warning');
                    return;
                }
                throw new Error(result.message || 'Не удалось подобрать маршрут.');
            }
            const rows = this.element.querySelector('[data-waybill-form-target~="tripRows"]');
            const receipt = this.element.querySelector('[name="fillReceipt"]');
            const summary = this.element.querySelector('[data-waybill-form-target~="autopickResult"]');
            if (!rows || !receipt || !summary || typeof result.tripsHtml !== 'string'
                || typeof result.resultHtml !== 'string' || typeof result.fillReceipt !== 'string'
                || !result.initialLocation || typeof result.initialLocation !== 'object') {
                throw new Error('Не удалось подобрать маршрут.');
            }
            if (changed || snapshot !== JSON.stringify(Array.from(new FormData(this.element).entries())) || this.element.isConnected === false) {
                showToast('Форма изменилась во время подбора. Повторите подбор маршрута.', 'warning');
                return;
            }
            rows.innerHTML = result.tripsHtml;
            summary.innerHTML = result.resultHtml;
            receipt.value = result.fillReceipt;
            this.initialLocationValue = result.initialLocation;
            this.tripDetails().forEach((details) => this.prepareTrip(details));
            this.showJsControls();
            this.refreshTrips();
        } catch (error) {
            showToast(error.message || 'Не удалось подобрать маршрут.', 'warning');
        } finally {
            this.element.removeEventListener('input', markChanged, true);
            this.element.removeEventListener('change', markChanged, true);
            button.disabled = false;
        }
    }

    toggleTrip(event) {
        event.preventDefault();
        const details = event.currentTarget.closest('details');
        if (!details) return;
        this.requestTrip(details, !this.tripState(details).requestedOpen);
    }

    requestTrip(details, open) {
        const state = this.tripState(details);
        state.requestedOpen = open;
        const revision = ++state.revision;
        if (!open) return this.animateTrip(details, open);

        const closing = this.tripDetails()
            .filter((other) => other !== details && (other.open || this.tripState(other).requestedOpen))
            .map((other) => this.requestTrip(other, false));
        if (!closing.length) return this.animateTrip(details, open);

        return Promise.all(closing).then(() => {
            if (state.revision !== revision || !state.requestedOpen || details.isConnected === false) return false;
            return this.animateTrip(details, true);
        });
    }

    prepareTrip(details) {
        if (!details) return;
        this.tripState(details);
        const content = this.tripContent(details);
        if (content) content.inert = !details.open;
    }

    tripState(details) {
        this.tripStates ||= new WeakMap();
        let state = this.tripStates.get(details);
        if (!state) {
            state = { requestedOpen: details.open, revision: 0, animation: null };
            this.tripStates.set(details, state);
        }
        return state;
    }

    tripContent(details) {
        return details.querySelector?.('.waybill-trip-content') || null;
    }

    cancelTripAnimation(details) {
        const state = this.tripState(details);
        state.requestedOpen = false;
        state.revision++;
        if (state.animation) state.animation.cancel();
        state.animation = null;
        const content = this.tripContent(details);
        if (content) this.clearTripContent(content);
    }

    animateTrip(details, open) {
        const state = this.tripState(details);
        const content = this.tripContent(details);
        if (!content) {
            details.open = open;
            return Promise.resolve(true);
        }

        const startHeight = details.open ? content.getBoundingClientRect().height : 0;
        if (state.animation) state.animation.cancel();
        state.animation = null;
        content.style.height = `${startHeight}px`;
        content.style.overflow = 'hidden';

        if (!open) {
            const activeElement = details.ownerDocument?.activeElement;
            if (activeElement && content.contains?.(activeElement)) details.querySelector('summary')?.focus();
            content.inert = true;
        } else {
            details.open = true;
            content.inert = false;
        }

        const endHeight = open ? content.scrollHeight : 0;
        const reducedMotion = details.ownerDocument?.defaultView?.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
        if (reducedMotion || typeof content.animate !== 'function' || startHeight === endHeight) {
            this.clearTripContent(content);
            details.open = open;
            content.inert = !open;
            return Promise.resolve(true);
        }

        const animation = content.animate([
            { height: `${startHeight}px`, overflow: 'hidden' },
            { height: `${endHeight}px`, overflow: 'hidden' },
        ], { duration: tripAnimationDuration, easing: 'ease', fill: 'forwards' });
        state.animation = animation;

        return new Promise((resolve) => {
            animation.oncancel = () => resolve(false);
            animation.onfinish = () => {
                if (state.animation !== animation) {
                    resolve(false);
                    return;
                }
                state.animation = null;
                animation.oncancel = null;
                animation.cancel();
                this.clearTripContent(content);
                details.open = open;
                content.inert = !open;
                resolve(true);
            };
        });
    }

    clearTripContent(content) {
        content.style.height = '';
        content.style.overflow = '';
    }

    refreshTrips(recalculate = true) {
        let departure = { ...this.initialLocationValue, locationId: this.initialLocationValue.id || '', enterprise: this.initialLocationValue.enterprise || '' };
        this.departures = new Map();
        this.refreshTripDayGroups();
        const rows = this.tripRows();
        for (const [index, row] of rows.entries()) {
            this.departures.set(row, departure);
            row.querySelectorAll('[data-role="departure"]').forEach((label) => {
                label.textContent = this.locationText(departure);
            });
            updateLocationCard(row.querySelector('[data-location-card="departure"]'), departure, row.closest?.('.wb-sheet-screen'));
            const insertion = row.querySelector('[data-role="trip-insertion"]');
            if (insertion) insertion.hidden = index === rows.length - 1;
            const replaceDeparture = row.querySelector('[data-location-card="departure"] [data-role="location-replace"]');
            if (replaceDeparture) {
                replaceDeparture.disabled = index === 0;
                replaceDeparture.hidden = index === 0;
                refreshLocationCardActions(row.querySelector('[data-location-card="departure"]'));
            }
            departure = this.destination(row);
            updateLocationCard(row.querySelector('[data-location-card="destination"]'), departure, row.closest?.('.wb-sheet-screen'));
            this.updateTripSummary(row, departure);
        }
        this.refreshTripCollectionState();
        this.refreshTripDateBounds();
        if (recalculate) this.recalculate();
        this.renderTimeline();
        this.element?.dispatchEvent?.(new Event('waybill:trips-changed', { bubbles: true }));
    }

    refreshDateBounds(event) {
        const target = event?.target;
        if (!target?.matches) return;
        const periodChanged = ['from', 'to'].includes(target.name);
        const tripDateChanged = target.matches('[name$="[date]"]') && target.closest('[data-waybill-form-target~="tripRow"]');
        const absenceChanged = target.matches('[name$="[from]"], [name$="[to]"]') && target.closest('[data-waybill-form-target~="absenceRow"]');
        if (!periodChanged && !tripDateChanged && !absenceChanged) return;
        if (tripDateChanged) this.refreshTripDayGroups();
        if (periodChanged || tripDateChanged) this.refreshTripDateBounds();
        // Отсутствия влияют только на фон шкалы; границы дат поездок и значения формы не меняются.
        this.renderTimeline();
    }

    refreshTripDateBounds() {
        const rows = this.tripRows();
        const periodFrom = this.validCalendarDate(this.element?.querySelector('[name="from"]')?.value) || earliestCalendarDate;
        const periodTo = this.validCalendarDate(this.element?.querySelector('[name="to"]')?.value) || latestCalendarDate;
        const predecessor = this.validCalendarDate(this.predecessorDateValue);

        rows.forEach((row, index) => {
            const previous = index === 0 ? predecessor : this.validCalendarDate(this.input(rows[index - 1], 'date').value);
            const nextRow = rows[index + 1];
            const next = nextRow ? this.validCalendarDate(this.input(nextRow, 'date').value) : null;
            let min = periodFrom;
            let max = periodTo;
            if (previous && previous > min) min = previous;
            if (next && next < max) max = next;

            const input = this.input(row, 'date');
            input.min = min;
            input.max = max;
            const picker = input.closest?.('[data-controller~="date-picker"]');
            picker?.setAttribute('data-date-picker-min-date-value', min);
            picker?.setAttribute('data-date-picker-max-date-value', max);
            const value = this.validCalendarDate(input.value);
            const invalid = min > max || (value && (value < min || value > max));
            this.markTripDateValidity(input, invalid, min, max);
            this.markTripDateValidity(picker?.querySelector?.('[data-date-picker-target="display"]'), invalid, min, max);
            this.markTripDateMessage(row, invalid, min, max);
        });
    }

    markTripDateValidity(control, invalid, min, max) {
        if (!control) return;
        control.classList?.toggle('is-invalid', invalid);
        if (invalid) {
            control.setAttribute?.('aria-invalid', 'true');
            control.setAttribute?.('title', `Проверьте дату: доступны даты с ${min} по ${max}.`);
        } else {
            control.removeAttribute?.('aria-invalid');
            control.removeAttribute?.('title');
        }
    }

    markTripDateMessage(row, invalid, min, max) {
        row?.classList?.toggle('wb-trip--invalid', invalid);
        const warning = row?.querySelector?.('[data-role="trip-date-warning"]');
        const warningText = row?.querySelector?.('[data-role="trip-date-warning-text"]');
        const error = row?.querySelector?.('[data-role="trip-date-error"]');
        if (warningText) warningText.textContent = invalid ? 'Проверьте дату' : '';
        if (error) error.textContent = invalid ? this.tripDateMessage(min, max) : '';
        if (warning) warning.hidden = !invalid;
        if (error) error.hidden = !invalid;
        this.linkTripDateMessage(row, invalid, error?.id);
    }

    linkTripDateMessage(row, invalid, errorId) {
        const dateInput = row?.querySelector?.('[name$="[date]"]');
        const displayInput = dateInput?.closest?.('[data-controller~="date-picker"]')?.querySelector?.('[data-date-picker-target="display"]');
        for (const control of [dateInput, displayInput]) {
            if (!control?.setAttribute) continue;
            if (invalid && errorId) control.setAttribute('aria-describedby', errorId);
            else control.removeAttribute?.('aria-describedby');
        }
    }

    tripDateMessage(min, max) {
        const format = (value) => {
            const [year, month, day] = value.split('-');
            return `${day}.${month}.${year}`;
        };
        if (min > max) {
            return `Границы дат противоречат друг другу: дата должна быть не раньше ${format(min)} и не позже ${format(max)}.`;
        }

        return `Доступны даты с ${format(min)} по ${format(max)}.`;
    }

    validCalendarDate(value) {
        return calendarDate(value);
    }

    refreshTripLocations() {
        this.refreshTrips(false);
    }

    chooseTripLocation(event) {
        const button = event.currentTarget;
        const row = button.closest('[data-waybill-form-target~="tripRow"]');
        const rows = this.tripRows();
        const index = rows.indexOf(row);
        const departure = button.dataset.locationSide === 'departure';
        const targetRow = departure ? rows[index - 1] : row;
        if (index < 0 || !targetRow) return;
        const fields = targetRow.querySelector('[data-controller~="location-fields"]');
        const search = fields?.querySelector('[data-controller~="typeahead"]');
        const typeahead = search && this.application.getControllerForElementAndIdentifier(search, 'typeahead');
        const modalElement = document.querySelector('[data-controller~="location-create-modal"]');
        const modal = modalElement && this.application.getControllerForElementAndIdentifier(modalElement, 'location-create-modal');
        if (!typeahead || !modal) {
            showToast('Выбор точки сейчас недоступен.', 'warning');
            return;
        }
        document.getElementById('locationCreateModal')?.addEventListener('hidden.bs.modal', () => {
            if (button.isConnected) button.focus();
        }, { once: true });
        modal.openPicker({
            createUrlValue: typeahead.createUrlValue,
            addCreated: (location) => {
                const currentRows = this.tripRows();
                const currentIndex = currentRows.indexOf(row);
                if (currentIndex < 0 || !currentRows.includes(targetRow) || (departure && currentRows[currentIndex - 1] !== targetRow)) {
                    showToast('Порядок поездок изменился. Выберите точку заново.', 'warning');
                    return;
                }
                typeahead.addCreated(location);
            },
        });
    }

    refreshRefuelings() {
        if (!this.element) return;
        for (const row of this.refuelingRows()) this.updateRefuelingSummary(row);
        this.refreshCollectionState('refueling');
        this.refreshRefueledTotal();
        this.refreshFuelNorm();
    }

    refreshCollectionState(kind) {
        if (!this.element) return;
        const rows = this.rows(kind);
        const empty = this.element.querySelector(`[data-waybill-form-target="${kind}Empty"]`);
        if (rows && empty) empty.hidden = Boolean(rows.querySelector(`[data-waybill-form-target~="${kind}Row"]`));
        const count = this.element.querySelector(`[data-waybill-form-target="${kind}Count"]`);
        if (count) count.textContent = String(rows?.querySelectorAll?.(`[data-waybill-form-target~="${kind}Row"]`).length ?? 0);
    }

    refreshTripCollectionState() {
        this.refreshCollectionState('trip');
        if (!this.element) return;
        const count = this.tripRows().length;
        const tabCount = this.element.querySelector('[data-waybill-form-target="tripCount"]');
        if (tabCount) tabCount.textContent = String(count);
        if (this.hasTimelineTripCountTarget) this.timelineTripCountTarget.textContent = String(count);
    }

    refreshRefuelingSummary(event) {
        const row = event.currentTarget.closest('[data-waybill-form-target~="refuelingRow"]');
        if (!row) return;
        this.updateRefuelingSummary(row);
        this.refreshRefueledTotal();
        this.refreshFuelNorm();
    }

    updateRefuelingSummary(row) {
        const date = row.querySelector('[data-role="refueling-date"]');
        const fuelType = row.querySelector('[data-role="refueling-fuel-type"]');
        const quantity = row.querySelector('[data-role="refueling-quantity"]');
        if (!date || !fuelType || !quantity) return;

        const dateValue = this.input(row, 'date').value;
        const fuelTypeValue = this.input(row, 'fuelType').value;
        const quantityValue = this.input(row, 'quantity').value;
        const [day] = dateValue.split('T');
        date.textContent = dateValue ? day.split('-').reverse().join('.') : 'Новая заправка';
        fuelType.textContent = fuelTypeValue || 'Вид топлива не выбран';
        quantity.textContent = quantityValue ? `${quantityValue} л` : '0 л';
    }

    refuelingRows() {
        const rows = this.rows('refueling');

        return rows ? Array.from(rows.querySelectorAll('[data-waybill-form-target~="refuelingRow"]')) : [];
    }

    refreshRefueledTotal() {
        if (!this.element) return;
        const target = this.element.querySelector('[data-waybill-form-target="refueledTotal"]');
        if (!target) return;
        const total = this.refueledTotal();
        target.textContent = total === null ? '—' : `+${total} л`;
    }

    refueledTotal() {
        const quantities = this.refuelingRows()
            .map((row) => this.input(row, 'quantity').value.trim())
            .filter((value) => value !== '');

        return this.decimalTotal(quantities);
    }

    decimalTotal(values) {
        const parts = [];
        let scale = 0;
        for (const raw of values) {
            const value = WaybillFormController.parseDecimal(raw);
            if (null === value) return null;
            parts.push(value);
            scale = Math.max(scale, value.scale);
        }

        let total = 0n;
        for (const part of parts) {
            total += part.units * WaybillFormController.powerOfTen(scale - part.scale);
        }

        return WaybillFormController.formatDecimal({ units: total, scale });
    }

    refreshFuelNorm() {
        const state = this.fuelNormState();
        const fuelValue = this.controllerTarget('fuelNormValue');
        if (fuelValue) {
            fuelValue.textContent = state.valueText;
            this.applyFuelNormState(fuelValue, state.tone, `Расчётный одометр по норме: ${state.valueText}. ${state.detail}`);
        }
        const odometerValue = this.controllerTarget('odometerNormValue');
        if (odometerValue) odometerValue.textContent = state.valueText;
        const indicator = this.controllerTarget('odometerNormIndicator');
        if (indicator) this.applyFuelNormState(indicator, state.tone, `По норме топлива: ${state.valueText}. ${state.detail}`);
    }

    fuelNormState() {
        const rateRaw = String(this.consumptionRateValue ?? '').trim();
        if ('' === rateRaw) return this.unavailableFuelNorm('Не указана норма расхода автомобиля.');
        const rate = WaybillFormController.parseDecimal(rateRaw);
        if (null === rate) return this.unavailableFuelNorm('Некорректная норма расхода автомобиля.');
        if (rate.units <= 0n) return this.unavailableFuelNorm('Норма расхода автомобиля должна быть положительной.');

        const startRaw = String(this.hasNormStartValue ? this.normStartValue : this.startValue ?? '').trim();
        if (!/^\d+$/.test(startRaw)) return this.unavailableFuelNorm('Некорректный начальный одометр.');
        const start = BigInt(startRaw);

        const initialRaw = String(this.initialFuelValue ?? '').trim();
        if ('' === initialRaw) return this.unavailableFuelNorm('Укажите начальный остаток топлива.');
        const initial = WaybillFormController.parseDecimal(initialRaw);
        if (null === initial) return this.unavailableFuelNorm('Некорректный начальный остаток топлива.');

        const refueledInput = this.fuelNormRefueled();
        if (null !== refueledInput.reason) return this.unavailableFuelNorm(refueledInput.reason);
        const refueled = WaybillFormController.parseDecimal(refueledInput.value);
        if (null === refueled) return this.unavailableFuelNorm('Некорректное количество заправки.');

        const remainingRaw = String(this.controllerTarget('fuelRemaining')?.value ?? '').trim();
        if ('' === remainingRaw) return this.unavailableFuelNorm('Укажите конечный остаток топлива.');
        const remaining = WaybillFormController.parseDecimal(remainingRaw);
        if (null === remaining) return this.unavailableFuelNorm('Некорректный конечный остаток топлива.');

        const scale = Math.max(initial.scale, refueled.scale, remaining.scale);
        const consumedUnits = initial.units * WaybillFormController.powerOfTen(scale - initial.scale)
            + refueled.units * WaybillFormController.powerOfTen(scale - refueled.scale)
            - remaining.units * WaybillFormController.powerOfTen(scale - remaining.scale);
        if (consumedUnits < 0n) return this.unavailableFuelNorm('Расход топлива получился отрицательным.');

        const distance = WaybillFormController.roundHalfUp(
            consumedUnits * WaybillFormController.powerOfTen(rate.scale) * 100n,
            rate.units * WaybillFormController.powerOfTen(scale),
        );
        if (null === distance) return this.unavailableFuelNorm('Некорректный расчёт пробега по норме.');
        const odometer = start + distance;
        if (odometer > maxSafeOdometer) return this.unavailableFuelNorm('Расчёт вышел за допустимый диапазон.');

        const valueText = `≈ ${this.formatKilometers(odometer)}`;
        const comparison = this.fuelNormComparison(odometer);
        const consumption = WaybillFormController.formatDecimal({ units: consumedUnits, scale });
        const detail = `Расход ${consumption} л: ${WaybillFormController.formatDecimal(initial)} + ${WaybillFormController.formatDecimal(refueled)} − ${WaybillFormController.formatDecimal(remaining)}; норма ${WaybillFormController.formatDecimal(rate)} л/100 км. ${comparison.text}`;

        return { valueText, tone: comparison.tone, detail };
    }

    unavailableFuelNorm(reason) {
        return { valueText: '—', tone: 'neutral', detail: reason };
    }

    fuelNormRefueled() {
        const rows = this.refuelingRows();
        if (rows.length === 0) {
            const legacy = String(this.legacyRefuelingTotalValue ?? '').trim();
            return { value: '' === legacy ? '0' : legacy, reason: null };
        }
        const quantities = rows.map((row) => String(this.input(row, 'quantity')?.value ?? '').trim());
        if (quantities.some((quantity) => '' === quantity)) {
            return { value: null, reason: 'Заполните количество во всех заправках.' };
        }
        if (quantities.some((quantity) => {
            const parsed = WaybillFormController.parseDecimal(quantity);
            return null === parsed || parsed.units <= 0n;
        })) {
            return { value: null, reason: 'Количество заправки должно быть положительным числом.' };
        }

        return { value: this.decimalTotal(quantities), reason: null };
    }

    fuelNormComparison(odometer) {
        const endRaw = String(this.controllerTarget('end')?.value ?? '').trim();
        if ('' === endRaw) return { tone: 'neutral', text: 'Конечный одометр не задан.' };
        if (!/^\d+$/.test(endRaw)) return { tone: 'neutral', text: 'Конечный одометр указан некорректно.' };
        const difference = BigInt(endRaw) - odometer;
        if (difference > 0n) return { tone: 'over', text: `Введённый конечный одометр выше расчётного на ${this.formatKilometers(difference)}.` };
        if (difference === 0n) return { tone: 'ok', text: 'Введённый конечный одометр совпадает с расчётным.' };

        return { tone: 'ok', text: `Введённый конечный одометр ниже расчётного на ${this.formatKilometers(-difference)}.` };
    }

    applyFuelNormState(element, tone, text) {
        element.classList?.remove('wb-norm--ok', 'wb-norm--over');
        if ('ok' === tone) element.classList?.add('wb-norm--ok');
        if ('over' === tone) element.classList?.add('wb-norm--over');
        element.setAttribute?.('aria-label', text);
        element.setAttribute?.('data-bs-title', text);
        element.setAttribute?.('data-bs-original-title', text);
        const tooltip = globalThis.window?.bootstrap?.Tooltip?.getInstance?.(element);
        if (tooltip && typeof tooltip.setContent === 'function') {
            tooltip.setContent({ '.tooltip-inner': text });
        } else {
            element.setAttribute?.('title', text);
        }
    }

    static parseDecimal(value) {
        const normalized = String(value ?? '').trim().replace(',', '.');
        if (normalized.length > 100) return null;
        const match = /^(\d+(?:\.\d*)?|\.\d+)(?:[eE]([+-]?\d+))?$/.exec(normalized);
        if (!match) return null;
        const exponent = Number(match[2] ?? '0');
        if (!Number.isSafeInteger(exponent) || Math.abs(exponent) > 100) return null;
        const [whole, fraction = ''] = match[1].split('.');
        let digits = `${whole || '0'}${fraction}`;
        let scale = fraction.length - exponent;
        if (scale < 0) {
            digits += '0'.repeat(-scale);
            scale = 0;
        }

        return { units: BigInt(digits), scale };
    }

    static roundHalfUp(numerator, denominator) {
        if (numerator < 0n || denominator <= 0n) return null;
        const quotient = numerator / denominator;

        return numerator % denominator * 2n >= denominator ? quotient + 1n : quotient;
    }

    static powerOfTen(scale) {
        return BigInt(`1${'0'.repeat(scale)}`);
    }

    static formatDecimal({ units, scale }) {
        const negative = units < 0n;
        const digits = (negative ? -units : units).toString().padStart(scale + 1, '0');
        const whole = scale ? digits.slice(0, -scale) : digits;
        const fraction = scale ? digits.slice(-scale).replace(/0+$/, '') : '';

        return `${negative ? '−' : ''}${whole}${fraction ? `,${fraction}` : ''}`;
    }

    refreshTripSummary(event) {
        const row = event.currentTarget.closest('[data-waybill-form-target~="tripRow"]');
        if (row) this.updateTripSummary(row, this.destination(row));
    }

    updateTripSummary(row, destination) {
        const date = row.querySelector('[data-role="trip-date"]');
        const distance = row.querySelector('[data-role="trip-distance"]');
        const location = row.querySelector('[data-role="destination"]');
        if (!date || !distance || !location) return;

        const dateValue = this.input(row, 'date').value;
        const distanceValue = this.input(row, 'distance').value;
        const destinationText = this.locationText(destination);
        const hasContent = Boolean(dateValue || distanceValue || destinationText);
        row.classList.toggle('wb-trip--has-content', hasContent);
        date.textContent = dateValue ? dateValue.split('-').reverse().join('.') : '';
        distance.textContent = distanceValue ? `${distanceValue} км` : '';
        location.textContent = hasContent ? destinationText : 'Новая поездка';
        const cardLocation = row.querySelector('[data-location-card="destination"] [data-role="destination"]');
        if (cardLocation) cardLocation.textContent = location.textContent;
    }

    copyReturnTrip(source, added) {
        const destination = this.departures.get(source);
        if (!destination) return;

        for (const field of locationFields) {
            const input = this.input(added, field);
            if (input) input.value = destination[field] ?? '';
        }
        const linked = this.input(added, 'linked');
        if (linked) linked.value = destination.locationId ? '1' : '0';
        const proof = this.input(added, 'locationProof');
        if (proof) proof.value = destination.locationProof || '';
        const seen = this.input(added, 'seenAddress');
        if (seen) seen.value = destination.locationId
            ? ['country', 'city', 'cityType', 'streetType', 'street', 'house', 'enterprise'].map((field) => destination[field] ?? '').join('|')
            : '';
        added.dataset.tripLocationId = destination.locationId || '';
        updateLocationCard(added.querySelector('[data-location-card="destination"]'), destination, added.closest?.('.wb-sheet-screen'));
        this.input(added, 'distance').value = this.input(source, 'distance').value;
        this.input(added, 'date').value = this.input(source, 'date').value;

        const search = added.querySelector('[data-location-fields-target="searchInput"]');
        if (!search) return;
        if (destination.locationId) {
            const title = this.locationText(destination);
            search.value = title;
            search.setAttribute('data-typeahead-existing-value', JSON.stringify({ id: destination.locationId, title }));

            return;
        }

        search.value = this.manualLocationText(destination);
    }

    manualLocationText(location) {
        return [location.country, location.city, formatStreet(location.street, location.streetType), location.house, location.enterprise]
            .map((part) => (part || '').trim())
            .filter(Boolean)
            .join(', ');
    }

    destination(row) {
        const destination = {};
        for (const field of locationFields) {
            destination[field] = this.input(row, field)?.value ?? '';
        }
        const linked = this.input(row, 'linked');
        if (linked && linked.value !== '1') destination.locationId = '';
        destination.locationProof = this.input(row, 'locationProof')?.value ?? '';
        const edit = row.querySelector('[data-location-card="destination"] [data-role="location-edit"]');
        if (edit?.dataset.locationId === destination.locationId && !this.input(row, 'latitude')) {
            destination.latitude = edit.dataset.locationLatitude;
            destination.longitude = edit.dataset.locationLongitude;
        }

        return destination;
    }

    locationText(location) {
        const abbreviation = settlementAbbreviations[location.cityType] || '';
        const city = `${abbreviation} ${location.city || ''}`.trim();
        const text = [location.country, city, formatStreet(location.street, location.streetType), location.house, location.enterprise]
            .map((part) => (part || '').trim())
            .filter(Boolean)
            .join(', ');

        return text;
    }

    recalculate() {
        this.refreshFuelNorm();
        const start = BigInt(this.startValue);
        this.startOdometerTarget.textContent = this.formatKilometers(start);
        this.syncTargetRange();
        const distance = this.tripDistance();
        this.refreshTripDayTotals();
        // В строке «Одометр start → ...» показываем введённую конечную цель,
        // а при пустой или некорректной цели — расчётный одометр по поездкам.
        const target = this.endTarget.value.trim();
        let calculated = null;
        if (/^[0-9]+$/.test(target)) {
            calculated = BigInt(target);
        } else if (distance !== null) {
            calculated = start + distance;
        }
        this.calculatedTarget.textContent = null === calculated ? '—' : this.formatKilometers(calculated);
        if (distance === null) {
            this.distanceTarget.textContent = '—';
            this.updateAutopick(null, null);
            this.updateDifferenceBadge('Расхождение: —');
            return;
        }

        this.distanceTarget.textContent = this.formatKilometers(distance);
        this.updateDifference(start + distance, distance);
    }

    tripDistance() {
        let distance = 0n;
        for (const row of this.tripRows()) {
            const value = this.input(row, 'distance').value;
            if (!/^[0-9]+$/.test(value)) return null;
            const tripDistance = BigInt(value);
            if (tripDistance === 0n) return null;
            distance += tripDistance;
        }

        return distance;
    }

    syncTargetRange() {
        if (!this.hasTargetRangeTarget) return;
        const target = this.endTarget.value.trim();
        if (!/^[0-9]+$/.test(target)) {
            this.targetRangeTarget.textContent = '—';
            return;
        }
        const range = BigInt(target) - BigInt(this.startValue);
        this.targetRangeTarget.textContent = range > 0n ? this.formatKilometers(range) : '—';
    }

    updateDifference(calculated, distance) {
        const target = this.endTarget.value.trim();
        if (!/^[0-9]+$/.test(target)) {
            this.updateAutopick(distance, null);
            this.updateDifferenceBadge('Расхождение: —');
            return;
        }

        const range = BigInt(target) - BigInt(this.startValue);
        const difference = range - distance;
        this.updateAutopick(distance, range);
        const sign = difference > 0n ? '+' : '';
        const tone = difference === 0n ? 'ok' : 'bad';
        this.updateDifferenceBadge(`Расхождение: ${sign}${this.formatKilometers(difference)}`, tone);
    }

    /** @param {bigint|null} distance @param {bigint|null} range */
    updateAutopick(distance, range) {
        const progress = WaybillFormController.autopickProgress(distance, range);
        const valid = null !== progress;
        const remainder = valid ? (progress.difference >= 0n ? this.formatKilometers(progress.difference) : `+${this.formatKilometers(-progress.difference)}`) : '—';
        let state = 'Осталось распределить';
        if (null === distance) state = 'Проверьте расстояния поездок';
        else if (null === range) state = 'Укажите конечную цель';
        else if (range <= 0n) state = 'Проверьте диапазон пробега';
        else if (valid && progress.difference < 0n) state = 'Превышение пробега';
        if (this.hasRemainingTarget) this.remainingTarget.textContent = remainder;
        if (this.hasAutopickRemainingTarget) this.autopickRemainingTarget.textContent = remainder;
        if (this.hasRemainingLabelTarget) this.remainingLabelTarget.textContent = valid && progress.difference < 0n ? 'Превышение' : 'Осталось';
        if (this.hasAutopickStateTarget) this.autopickStateTarget.textContent = state;
        if (this.hasAutopickBarFillTarget) this.autopickBarFillTarget.style.width = valid ? `${progress.percent}%` : '0%';
        if (this.hasAutopickBarTarget) {
            this.autopickBarTarget.setAttribute('aria-label', valid
                ? `Поездки: ${this.formatKilometers(distance)} из ${this.formatKilometers(range)}. ${progress.difference < 0n ? 'Превышение' : 'Осталось'} ${this.formatKilometers(progress.difference < 0n ? -progress.difference : progress.difference)}`
                : state);
        }
    }

    /** @param {bigint|null} distance @param {bigint|null} range */
    static autopickProgress(distance, range) {
        if (null === distance || null === range || range <= 0n) {
            return null;
        }
        const percent = distance * 100n / range;

        return { percent: percent > 100n ? 100n : percent, difference: range - distance };
    }

    updateDifferenceBadge(text, tone = 'neutral') {
        // difference/differenceText — опциональные цели: в актуальной разметке их нет,
        // поэтому доступ только через has…Target, иначе connect() упадёт на getter Stimulus.
        if (!this.hasDifferenceTarget && !this.hasDifferenceTextTarget) {
            return;
        }
        const icons = {
            neutral: 'bi bi-dash-circle',
            ok: 'bi bi-check-circle-fill',
            bad: 'bi bi-exclamation-circle-fill',
        };
        if (this.hasDifferenceTextTarget) {
            this.differenceTextTarget.textContent = text;
        } else if (this.hasDifferenceTarget) {
            this.differenceTarget.textContent = text;
        }
        if (this.hasDifferenceTarget) {
            this.differenceTarget.classList?.remove('wb-diff--neutral', 'wb-diff--ok', 'wb-diff--bad');
            this.differenceTarget.classList?.add(`wb-diff--${tone}`);
            const icon = this.differenceTarget.querySelector?.('[data-role="difference-icon"]');
            if (icon) icon.className = icons[tone];
        }
    }

    refreshTripDayGroups() {
        if (!this.element) return;
        const container = this.rows('trip');
        const template = this.template('tripDay');
        if (!container || !template) return;
        const expected = [];
        let previousKey;
        for (const row of this.tripRows()) {
            const key = this.input(row, 'date').value;
            if (0 === expected.length || key !== previousKey) expected.push({ key });
            expected.push({ row });
            previousKey = key;
        }
        const actual = Array.from(container.children);
        const unchanged = actual.length === expected.length && expected.every((item, index) => item.row
            ? actual[index] === item.row
            : actual[index].classList.contains('wb-day-head') && actual[index].dataset.day === item.key);
        if (!unchanged) {
            container.querySelectorAll(':scope > .wb-day-head').forEach((header) => header.remove());
            previousKey = null;
            let first = true;
            for (const row of this.tripRows()) {
                const key = this.input(row, 'date').value;
                if (first || key !== previousKey) {
                    const header = template.content.firstElementChild.cloneNode(true);
                    header.dataset.day = key;
                    header.querySelector('.wb-day-date').textContent = this.journalDayLabel(key);
                    container.insertBefore(header, row);
                }
                first = false;
                previousKey = key;
            }
        }
        this.refreshTripDayTotals();
    }

    refreshTripDayTotals() {
        if (!this.element) return;
        const container = this.rows('trip');
        if (!container) return;
        for (const header of container.querySelectorAll(':scope > .wb-day-head')) {
            let total = 0n;
            let count = 0;
            let valid = true;
            let row = header.nextElementSibling;
            while (row?.matches('[data-waybill-form-target~="tripRow"]')) {
                const value = this.input(row, 'distance').value;
                if (!/^[0-9]+$/.test(value) || BigInt(value) === 0n) valid = false;
                else total += BigInt(value);
                count += 1;
                row = row.nextElementSibling;
            }
            header.dataset.tripCount = String(count);
            header.querySelector('.wb-day-sum').textContent = valid ? this.formatKilometers(total) : '—';
        }
    }

    journalDayLabel(value) {
        if ('' === value) return 'Без даты';
        if (!calendarDate(value)) return `Некорректная дата: ${value || '—'}`;
        const [, month, day] = value.split('-').map(Number);

        return `${day} ${journalMonths[month - 1]}`;
    }

    /** Позиция даты на шкале всего периода: дробь 0..1 или null, если дата вне периода/невалидна. */
    static timelineFraction(date, from, to) {
        if (!calendarDate(date) || !calendarDate(from) || !calendarDate(to)) return null;
        const fromTime = Date.parse(from);
        const toTime = Date.parse(to);
        const dateTime = Date.parse(date);
        if (Number.isNaN(fromTime) || Number.isNaN(toTime) || Number.isNaN(dateTime)) return null;
        if (dateTime < fromTime || dateTime > toTime) return null;
        if (toTime === fromTime) return dateTime === fromTime ? 0 : null;

        return (dateTime - fromTime) / (toTime - fromTime);
    }

    formatTimelineDate(value) {
        if (!calendarDate(value)) return value || '—';
        const [, month, day] = value.split('-').map(Number);

        return `${day} ${timelineMonths[month - 1] ?? ''}`.trim();
    }

    renderTimeline() {
        if (!this.hasTimelineTrackTarget || !this.hasTimelineTemplateTarget) return;
        const from = this.element?.querySelector('[name="from"]')?.value ?? '';
        const to = this.element?.querySelector('[name="to"]')?.value ?? '';
        if (this.hasTimelineFromTarget) this.timelineFromTarget.textContent = this.formatTimelineDate(from);
        if (this.hasTimelineToTarget) this.timelineToTarget.textContent = this.formatTimelineDate(to);

        const days = new Map();
        let outOfScale = 0;
        for (const row of this.tripRows()) {
            const date = this.validCalendarDate(this.input(row, 'date').value);
            if (!date) { outOfScale += 1; continue; }
            const fraction = WaybillFormController.timelineFraction(date, from, to);
            if (null === fraction) { outOfScale += 1; continue; }
            const automatic = this.input(row, 'origin').value === 'automatic';
            const entry = days.get(date) ?? { fraction, auto: 0, manual: 0 };
            if (automatic) entry.auto += 1; else entry.manual += 1;
            days.set(date, entry);
        }

        const sorted = [...days.entries()].sort((left, right) => (left[0] < right[0] ? -1 : 1));
        const absences = this.timelineAbsenceState(from, to, days);
        const bands = this.timelineAbsenceBands(absences, days);
        const conflictDays = new Set(bands.flatMap((entry) => entry.conflictDays));
        const rendered = bands.map((entry) => this.buildTimelineAbsence(entry)).filter(Boolean);
        const stacks = sorted.map(([date, entry]) => this.buildTimelineStack(date, entry, conflictDays.has(date)));
        const focused = this.timelineFocusKey();
        this.timelineTrackTarget.replaceChildren(...rendered, ...stacks);
        this.updateTimelineDayInfo(sorted, outOfScale);
        this.updateTimelineAbsences(absences);
        this.restoreTimelineFocus(focused);
    }

    /** Включительные даты отсутствий из полей формы (в том числе несохранённый ввод). */
    absenceRows() {
        const rows = this.element?.querySelector('[data-waybill-form-target="absenceRows"]');

        return rows ? Array.from(rows.querySelectorAll('[data-waybill-form-target~="absenceRow"]')) : [];
    }

    /**
     * Периоды без поездок, спроецированные на шкалу листа.
     * visible — то, что можно показать полосой; invalid/outside — данные, которые не представлены.
     */
    timelineAbsenceState(from, to, days) {
        const state = {
            period: Boolean(calendarDate(from) && calendarDate(to) && from <= to),
            total: 0,
            invalid: 0,
            outside: 0,
            visible: [],
        };
        for (const row of this.absenceRows()) {
            state.total += 1;
            const start = calendarDate(this.input(row, 'from')?.value);
            const end = calendarDate(this.input(row, 'to')?.value);
            if (!start || !end || start > end) {
                state.invalid += 1;
                continue;
            }
            if (!state.period) continue;
            const span = WaybillFormController.timelineSpan(start, end, from, to);
            if (!span) {
                state.outside += 1;
                continue;
            }
            state.visible.push({
                ...span,
                conflictDays: [...days.keys()].filter((date) => date >= span.first && date <= span.last).sort(),
            });
        }

        return state;
    }

    /**
     * Полосы фона: соседние и пересекающиеся интервалы объединяются, чтобы штриховка
     * не становилась плотнее там, где пользователь задал два периода на одни дни.
     */
    timelineAbsenceBands(state, days) {
        const sorted = [...state.visible].sort((left, right) => (left.first < right.first ? -1 : 1));
        const bands = [];
        for (const entry of sorted) {
            const band = bands[bands.length - 1];
            if (band && entry.first <= addCalendarDays(band.last, 1)) {
                if (entry.last > band.last) band.last = entry.last;
                band.left = Math.min(band.left, entry.left);
                band.right = Math.max(band.right, entry.right);
                band.clippedStart = band.clippedStart || entry.clippedStart;
                band.clippedEnd = band.clippedEnd || entry.clippedEnd;
                band.members.push(entry);
                continue;
            }
            bands.push({
                first: entry.first,
                last: entry.last,
                left: entry.left,
                right: entry.right,
                clippedStart: entry.clippedStart,
                clippedEnd: entry.clippedEnd,
                members: [entry],
            });
        }

        return bands.map((band) => ({
            ...band,
            conflictDays: [...days.keys()].filter((date) => date >= band.first && date <= band.last).sort(),
        }));
    }

    /** Точная календарная дата для подписи и скринридера. */
    static formatCalendarDate(value) {
        if (!calendarDate(value)) return value || '—';

        return value.split('-').reverse().join('.');
    }

    static formatCalendarRange(from, to) {
        return from === to
            ? WaybillFormController.formatCalendarDate(from)
            : `${WaybillFormController.formatCalendarDate(from)}–${WaybillFormController.formatCalendarDate(to)}`;
    }

    static timelineDays(from, to) {
        if (!calendarDate(from) || !calendarDate(to) || from > to) return 0;

        return Math.round((Date.parse(to) - Date.parse(from)) / 86400000) + 1;
    }

    /**
     * Границы включительного интервала на шкале: от середины предыдущего дня
     * до середины следующего, с обрезкой по краям листа. Дроби 0..1 или null.
     */
    static timelineSpan(start, end, from, to) {
        if (!calendarDate(start) || !calendarDate(end) || !calendarDate(from) || !calendarDate(to)) return null;
        if (start > end || from > to) return null;
        const clippedStart = start < from;
        const clippedEnd = end > to;
        const first = clippedStart ? from : start;
        const last = clippedEnd ? to : end;
        if (first > to || last < from || first > last) return null;
        const firstFraction = WaybillFormController.timelineFraction(first, from, to);
        const lastFraction = WaybillFormController.timelineFraction(last, from, to);
        if (null === firstFraction || null === lastFraction) return null;
        if (from === to) {
            return { start, end, first, last, left: 0, right: 1, clippedStart, clippedEnd };
        }
        const days = WaybillFormController.timelineDays(from, to);
        const half = 0.5 / (days - 1);

        return {
            start,
            end,
            first,
            last,
            left: Math.max(0, firstFraction - half),
            right: Math.min(1, lastFraction + half),
            clippedStart,
            clippedEnd,
        };
    }

    /** Очень короткий интервал остаётся заметным, но не выходит за шкалу и не «съедает» соседние дни. */
    timelineBandGeometry(entry) {
        const left = entry.left * 100;
        const right = entry.right * 100;
        const width = right - left;
        const trackWidth = this.timelineTrackTarget?.getBoundingClientRect?.()?.width ?? 0;
        const minimum = trackWidth > 0 ? Math.min(100, (timelineMinAbsenceWidth / trackWidth) * 100) : 0;
        if (minimum <= 0 || width >= minimum) return { left, width };

        return { left: Math.min(Math.max(0, (left + right) / 2 - minimum / 2), 100 - minimum), width: minimum };
    }

    timelineAbsenceLabel(entry) {
        const members = entry.members ?? [entry];
        const ranges = members.map((member) => WaybillFormController.formatCalendarRange(member.start, member.end));
        const parts = [`${1 === members.length ? 'Период без поездок' : 'Периоды без поездок'}: ${ranges.join(', ')}`];
        if (entry.clippedStart || entry.clippedEnd) {
            parts.push(`в границах листа: ${WaybillFormController.formatCalendarRange(entry.first, entry.last)}`);
        }
        if (entry.conflictDays.length) {
            parts.push(`пересечение с поездкой: ${entry.conflictDays.map((date) => WaybillFormController.formatCalendarDate(date)).join(', ')}`);
        }

        return parts.join(' · ');
    }

    buildTimelineAbsence(entry) {
        const template = this.hasTimelineAbsenceTemplateTarget ? this.timelineAbsenceTemplateTarget : null;
        const element = template?.content?.firstElementChild?.cloneNode(true) ?? this.element?.ownerDocument?.createElement?.('span');
        if (!element) return null;
        element.classList.add('wb-timeline-absence');
        const geometry = this.timelineBandGeometry(entry);
        element.style.left = `${geometry.left}%`;
        element.style.width = `${geometry.width}%`;
        element.dataset.from = entry.first;
        element.dataset.to = entry.last;
        element.tabIndex = 0;
        element.setAttribute('role', 'img');
        const label = this.timelineAbsenceLabel(entry);
        element.setAttribute('aria-label', label);
        element.title = label;
        element.classList.toggle('wb-timeline-absence--clipped', entry.clippedStart || entry.clippedEnd);
        element.classList.toggle('wb-timeline-absence--conflict', entry.conflictDays.length > 0);
        element.addEventListener('click', (event) => this.selectTimelineDay(event));
        element.addEventListener('focus', (event) => this.selectTimelineDay(event));

        return element;
    }

    timelineFocusKey() {
        const active = this.element?.ownerDocument?.activeElement;
        if (!active || !this.timelineTrackTarget?.contains?.(active)) return null;
        if (active.classList?.contains('wb-timeline-stack')) return `day:${active.dataset.day}`;
        if (active.classList?.contains('wb-timeline-absence')) return `absence:${active.dataset.from}..${active.dataset.to}`;

        return null;
    }

    restoreTimelineFocus(key) {
        if (!key) return;
        const separator = key.indexOf(':');
        const kind = key.slice(0, separator);
        const value = key.slice(separator + 1);
        let element = null;
        if ('day' === kind) {
            element = this.timelineTrackTarget.querySelector(`.wb-timeline-stack[data-day="${value}"]`);
        } else if ('absence' === kind) {
            const [from, to] = value.split('..');
            element = this.timelineTrackTarget.querySelector(`.wb-timeline-absence[data-from="${from}"][data-to="${to}"]`);
        }
        if (!element) return;
        element.focus({ preventScroll: true });
        this.selectTimelineDay({ currentTarget: element });
    }

    updateTimelineAbsences(state) {
        if (!this.hasTimelineAbsencesTarget) return;
        const parts = [];
        const items = state.visible.map((entry) => {
            const range = WaybillFormController.formatCalendarRange(entry.start, entry.end);
            const clipped = entry.clippedStart || entry.clippedEnd
                ? ` (в границах листа ${WaybillFormController.formatCalendarRange(entry.first, entry.last)})`
                : '';
            const conflict = entry.conflictDays.length ? ' — пересечение с поездкой' : '';

            return `${range}${clipped}${conflict}`;
        });
        if (items.length) parts.push(`Без поездок: ${items.join(', ')}.`);
        const notes = [];
        if (state.invalid) {
            notes.push(`${state.invalid} ${this.plural(state.invalid, 'период', 'периода', 'периодов')} с неполными или обратными датами`);
        }
        if (state.outside) {
            notes.push(`${state.outside} ${this.plural(state.outside, 'период', 'периода', 'периодов')} вне границ листа`);
        }
        if (!state.period && state.total) {
            this.timelineAbsencesTarget.textContent = 'Периоды без поездок не показаны: проверьте период путевого листа.';
            return;
        }
        if (notes.length) parts.push(`Не показаны: ${notes.join(', ')}.`);
        this.timelineAbsencesTarget.textContent = parts.join(' ');
    }

    buildTimelineStack(date, entry, conflict = false) {
        const stack = document.createElement('div');
        stack.className = 'wb-timeline-stack';
        stack.style.left = `${entry.fraction * 100}%`;
        if (0 === entry.fraction) stack.classList.add('wb-timeline-stack--first');
        if (1 === entry.fraction) stack.classList.add('wb-timeline-stack--last');
        if (conflict) stack.classList.add('wb-timeline-stack--conflict');
        stack.dataset.day = date;
        stack.tabIndex = 0;
        stack.setAttribute('role', 'button');
        const label = this.timelineDayLabel(date, entry, conflict);
        stack.setAttribute('aria-label', label);
        stack.title = label;
        stack.addEventListener('click', (event) => this.selectTimelineDay(event));
        stack.addEventListener('focus', (event) => this.selectTimelineDay(event));
        stack.addEventListener('keydown', (event) => {
            if ('Enter' === event.key || ' ' === event.key) {
                event.preventDefault();
                this.selectTimelineDay(event);
            }
        });

        const kinds = [...Array(entry.auto).fill('auto'), ...Array(entry.manual).fill('manual')];
        for (const kind of kinds.slice(0, timelineMaxDots)) {
            const dot = this.timelineTemplateTarget.content.firstElementChild.cloneNode(true);
            dot.classList.add(`wb-timeline-dot--${kind}`);
            stack.appendChild(dot);
        }
        if (kinds.length > timelineMaxDots) {
            const more = document.createElement('span');
            more.className = 'wb-timeline-more';
            more.textContent = `+${kinds.length - timelineMaxDots}`;
            stack.appendChild(more);
        }

        return stack;
    }

    timelineDayLabel(date, entry, conflict = false) {
        const counts = [];
        if (entry.auto) counts.push(`автоматических: ${entry.auto}`);
        if (entry.manual) counts.push(`ручных: ${entry.manual}`);
        const conflictNote = conflict ? ' · день отмечен как без поездок' : '';

        return `${this.formatTimelineDate(date)} · ${counts.join(', ')}${conflictNote}`;
    }

    selectTimelineDay(event) {
        const target = event?.currentTarget ?? null;
        const element = target?.closest?.('.wb-timeline-stack, .wb-timeline-absence') ?? target;
        const label = element?.getAttribute?.('aria-label');
        if (label && this.hasTimelineDayInfoTarget) {
            this.timelineDayInfoTarget.textContent = label;
        }
    }

    updateTimelineDayInfo(sorted, outOfScale) {
        if (!this.hasTimelineDayInfoTarget) return;
        const trips = sorted.reduce((sum, [, entry]) => sum + entry.auto + entry.manual, 0);
        const parts = [`${trips} поездок · ${sorted.length} ${this.plural(sorted.length, 'день', 'дня', 'дней')}`];
        if (outOfScale > 0) parts.push(`${outOfScale} вне шкалы`);
        this.timelineDayInfoTarget.textContent = parts.join(' · ');
    }

    plural(count, one, few, many) {
        const mod10 = count % 10;
        const mod100 = count % 100;
        if (mod10 === 1 && mod100 !== 11) return one;
        if (mod10 >= 2 && mod10 <= 4 && (mod100 < 10 || mod100 >= 20)) return few;

        return many;
    }

    formatKilometers(value) {
        return `${value.toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' ')} км`;
    }

    controllerTarget(name) {
        const capitalized = name.charAt(0).toUpperCase() + name.slice(1);
        if (this[`has${capitalized}Target`] === false) return null;

        return this[`${name}Target`] ?? this.element?.querySelector?.(`[data-waybill-form-target~="${name}"]`) ?? null;
    }

    rows(kind) {
        return this.element.querySelector(`[data-waybill-form-target="${kind}Rows"]`);
    }

    tripRows() {
        const rows = this.rows('trip');

        return rows ? Array.from(rows.querySelectorAll('[data-waybill-form-target~="tripRow"]')) : [];
    }

    tripDetails() {
        return this.tripRows().map((row) => row.querySelector('details')).filter(Boolean);
    }

    lastTripRow() {
        const rows = this.tripRows();

        return rows[rows.length - 1] || null;
    }

    template(kind) {
        return this.element.querySelector(`template[data-waybill-form-target="${kind}Template"]`);
    }

    input(row, field) {
        return row.querySelector(`[name$="[${field}]"]`);
    }

    renumber(kind) {
        const rows = this.rows(kind);
        if (!rows) return;
        rows.querySelectorAll(`[data-waybill-form-target~="${kind}Row"]`).forEach((row, index) => {
            row.querySelectorAll('[name]').forEach((input) => {
                input.name = input.name.replace(/\[(?:\d+|__i__)\]/, `[${index}]`);
            });
            row.querySelectorAll('[data-typeahead-hidden-name-value]').forEach((typeahead) => {
                const hiddenName = typeahead.getAttribute('data-typeahead-hidden-name-value');
                typeahead.setAttribute('data-typeahead-hidden-name-value', hiddenName.replace(/\[(?:\d+|__i__)\]/, `[${index}]`));
            });
            row.querySelectorAll('[id], [for], [aria-controls], [aria-labelledby], [aria-describedby]').forEach((element) => {
                if (element.id) element.id = element.id.replace(/(?:\d+|__i__)$/, String(index));
                for (const attribute of ['for', 'aria-controls', 'aria-labelledby', 'aria-describedby']) {
                    const value = element.getAttribute(attribute);
                    if (!value) continue;
                    const references = value.split(/\s+/).map((reference) => reference.replace(/(?:\d+|__i__)$/, String(index)));
                    element.setAttribute(attribute, references.join(' '));
                }
            });
            const title = row.querySelector('[data-role="row-title"]');
            if (title) title.textContent = `${row.dataset.rowLabel} ${index + 1}`;
        });
    }
}
