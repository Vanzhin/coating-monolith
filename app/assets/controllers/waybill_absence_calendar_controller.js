import { Controller } from '@hotwired/stimulus';

const monthNames = ['январь', 'февраль', 'март', 'апрель', 'май', 'июнь', 'июль', 'август', 'сентябрь', 'октябрь', 'ноябрь', 'декабрь'];
const dayMonthNames = ['января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];

/** Возвращает YYYY-MM-DD, только если строка — реальная календарная дата, иначе null. */
function calendarDate(value) {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value || '')) return null;
    const [year, month, day] = value.split('-').map(Number);
    const leap = year % 4 === 0 && (year % 100 !== 0 || year % 400 === 0);
    const days = [31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];

    return year >= 1 && month >= 1 && month <= 12 && day >= 1 && day <= days[month - 1] ? value : null;
}

function parts(date) {
    return date.split('-').map(Number);
}

function daysInMonth(year, month) {
    const leap = year % 4 === 0 && (year % 100 !== 0 || year % 400 === 0);

    return [31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31][month - 1];
}

/** 0 — понедельник, 6 — воскресенье. Считаем по UTC-полудню, без сдвига дня. */
function weekdayMonday(date) {
    const [year, month, day] = parts(date);

    return (new Date(Date.UTC(year, month - 1, day)).getUTCDay() + 6) % 7;
}

function addDays(date, delta) {
    const [year, month, day] = parts(date);
    const shifted = new Date(Date.UTC(year, month - 1, day + delta));

    return `${shifted.getUTCFullYear()}-${String(shifted.getUTCMonth() + 1).padStart(2, '0')}-${String(shifted.getUTCDate()).padStart(2, '0')}`;
}

function monthKey(date) {
    return date.slice(0, 7);
}

function nextMonthKey(month) {
    return monthKey(addDays(`${month}-01`, 32)).slice(0, 7);
}

function daysBetween(from, to) {
    const [fy, fm, fd] = parts(from);
    const [ty, tm, td] = parts(to);

    return Math.round((Date.UTC(ty, tm - 1, td) - Date.UTC(fy, fm - 1, fd)) / 86400000) + 1;
}

export default class extends Controller {
    static targets = ['calendar', 'month', 'prev', 'next', 'days', 'markedCount', 'freeCount', 'hint', 'dayTemplate', 'fallback'];
    static values = { locked: { type: Boolean, default: false } };

    connect() {
        this.form = this.element.closest('form');
        this.rowsContainer = this.form?.querySelector('[data-waybill-form-target="absenceRows"]');
        this.absenceTemplate = this.form?.querySelector('template[data-waybill-form-target="absenceTemplate"]');
        this.visibleMonth = null;
        this.syncing = false;
        this.onFormInput = this.onFormInput.bind(this);
        this.onFormChange = this.onFormChange.bind(this);
        this.onTripsChanged = this.onTripsChanged.bind(this);
        this.onAbsencesChanged = this.onAbsencesChanged.bind(this);
        this.onTabShown = this.onTabShown.bind(this);
        this.form?.addEventListener('input', this.onFormInput);
        this.form?.addEventListener('change', this.onFormChange);
        this.form?.addEventListener('waybill:trips-changed', this.onTripsChanged);
        this.form?.addEventListener('waybill:absences-changed', this.onAbsencesChanged);
        this.form?.addEventListener('shown.bs.tab', this.onTabShown);

        try {
            this.render();
        } catch (error) {
            this.restoreFallback();
        }
    }

    disconnect() {
        this.form?.removeEventListener('input', this.onFormInput);
        this.form?.removeEventListener('change', this.onFormChange);
        this.form?.removeEventListener('waybill:trips-changed', this.onTripsChanged);
        this.form?.removeEventListener('waybill:absences-changed', this.onAbsencesChanged);
        this.form?.removeEventListener('shown.bs.tab', this.onTabShown);
    }

    restoreFallback() {
        this.calendarTarget.hidden = true;
        this.hintTarget.hidden = true;
        this.fallbackTarget.hidden = false;
    }

    onFormInput(event) {
        if (this.syncing) return;
        if (this.isRelevantChange(event.target)) this.render();
    }

    onFormChange(event) {
        if (this.syncing) return;
        if (this.isRelevantChange(event.target)) this.render();
    }

    onTripsChanged() {
        if (!this.syncing) this.render();
    }

    onAbsencesChanged() {
        if (!this.syncing) this.render();
    }

    onTabShown(event) {
        if (event.target?.getAttribute?.('data-bs-target') === '#sec-absences') this.render();
    }

    /** Период, даты поездок и диапазоны без поездок — всё, что меняет календарь без нажатия на день. */
    isRelevantChange(target) {
        if (!target?.matches) return false;
        if (target.matches('[name="from"], [name="to"]')) return true;
        if (target.matches('[name$="[date]"]') && target.closest('[data-waybill-form-target~="tripRow"]')) return true;
        if (target.matches('[name$="[from]"], [name$="[to]"]') && target.closest('[data-waybill-form-target~="absenceRow"]')) return true;

        return false;
    }

    prevMonth() {
        if (!this.period()) return;
        const months = this.periodMonths(this.period());
        const index = months.indexOf(this.visibleMonth);
        if (index <= 0) return;
        this.visibleMonth = months[index - 1];
        this.renderMonth(this.period());
        this.prevTarget.focus({ preventScroll: true });
    }

    nextMonth() {
        if (!this.period()) return;
        const months = this.periodMonths(this.period());
        const index = months.indexOf(this.visibleMonth);
        if (index < 0 || index >= months.length - 1) return;
        this.visibleMonth = months[index + 1];
        this.renderMonth(this.period());
        this.nextTarget.focus({ preventScroll: true });
    }

    toggleDay(event) {
        const button = event.currentTarget;
        if (button.disabled || this.lockedValue) return;
        const period = this.period();
        if (!period) return;
        const date = button.dataset.day;
        const marked = this.markedDays();
        if (marked.has(date)) marked.delete(date);
        else marked.add(date);
        this.writeRanges([...marked].sort());
        this.render();
        this.daysTarget.querySelector(`[data-day="${date}"]`)?.focus({ preventScroll: true });
    }

    render() {
        if (!this.form) return;
        const period = this.period();
        this.updateTabCount();

        if (!period) {
            this.calendarTarget.hidden = true;
            this.fallbackTarget.hidden = true;
            this.showHint('Выберите период путевого листа, чтобы отметить дни без поездок.');

            return;
        }

        const dirty = this.dirtyReason(period);
        if (dirty) {
            this.calendarTarget.hidden = true;
            this.fallbackTarget.hidden = false;
            this.showHint(dirty);

            return;
        }

        this.fallbackTarget.hidden = true;
        this.calendarTarget.hidden = false;
        this.showHint('Нажмите на день, чтобы отметить его как день без поездок.');
        this.renderMonth(period);
    }

    showHint(text) {
        this.hintTarget.textContent = text;
        this.hintTarget.hidden = false;
    }

    renderMonth(period) {
        const months = this.periodMonths(period);
        const today = this.today();
        if (!months.includes(this.visibleMonth)) {
            this.visibleMonth = today >= period.from && today <= period.to ? today.slice(0, 7) : months[0];
        }
        const month = this.visibleMonth;
        this.monthTarget.textContent = this.monthLabel(month);
        this.prevTarget.disabled = month <= months[0];
        this.nextTarget.disabled = month >= months[months.length - 1];

        const tripDates = this.tripDates();
        const marked = this.markedDays();
        const [year, monthNumber] = parts(`${month}-01`);
        const skip = weekdayMonday(`${month}-01`);
        const last = daysInMonth(year, monthNumber);
        const cells = [];
        for (let index = 0; index < skip; index += 1) cells.push(this.blankCell());
        for (let day = 1; day <= last; day += 1) {
            const date = `${month}-${String(day).padStart(2, '0')}`;
            cells.push(this.dayCell(date, period, tripDates, marked, today));
        }
        this.daysTarget.replaceChildren(...cells);

        const markedInPeriod = [...marked].filter((date) => date >= period.from && date <= period.to).length;
        this.updateCounts(markedInPeriod, daysBetween(period.from, period.to) - markedInPeriod);
    }

    blankCell() {
        const cell = document.createElement('span');
        cell.className = 'wb-calendar-blank';
        cell.setAttribute('aria-hidden', 'true');

        return cell;
    }

    dayCell(date, period, tripDates, marked, today) {
        const button = this.dayTemplateTarget.content.firstElementChild.cloneNode(true);
        const isWeekend = weekdayMonday(date) >= 5;
        const isToday = date === today;
        const isTrip = tripDates.has(date);
        const isMarked = marked.has(date);
        const outside = date < period.from || date > period.to;
        const disabled = outside || (isTrip && !isMarked) || this.lockedValue;

        button.dataset.day = date;
        button.textContent = String(Number(date.slice(8)));
        button.disabled = disabled;
        button.classList.toggle('is-weekend', isWeekend);
        button.classList.toggle('is-today', isToday);
        button.classList.toggle('is-trip', isTrip);
        button.classList.toggle('is-marked', isMarked);
        button.setAttribute('aria-pressed', String(isMarked));
        button.setAttribute('aria-label', this.dayLabel(date, isMarked, isTrip));
        button.addEventListener('click', (event) => this.toggleDay(event));

        return button;
    }

    dayLabel(date, isMarked, isTrip) {
        const [year, month, day] = parts(date);
        const states = [];
        if (isMarked) states.push('без поездок');
        if (isTrip) states.push('есть поездки');

        return states.length ? `${day} ${dayMonthNames[month - 1]} ${year}, ${states.join(', ')}` : `${day} ${dayMonthNames[month - 1]} ${year}`;
    }

    monthLabel(month) {
        const [year, monthNumber] = parts(`${month}-01`);
        const name = monthNames[monthNumber - 1];

        return `${name[0].toUpperCase()}${name.slice(1)} ${year}`;
    }

    updateCounts(marked, free) {
        this.markedCountTarget.textContent = String(marked);
        this.freeCountTarget.textContent = String(free);
    }

    updateTabCount() {
        const count = this.form?.querySelector('[data-waybill-form-target="absenceCount"]');
        if (count) count.textContent = String(this.markedDays().size);
    }

    period() {
        const from = calendarDate(this.form?.querySelector('[name="from"]')?.value);
        const to = calendarDate(this.form?.querySelector('[name="to"]')?.value);
        if (!from || !to || from > to) return null;

        return { from, to };
    }

    periodMonths(period) {
        const months = [];
        for (let month = period.from.slice(0, 7); month <= period.to.slice(0, 7); month = nextMonthKey(month)) months.push(month);

        return months;
    }

    tripDates() {
        const dates = new Set();
        const rows = this.form?.querySelectorAll('[data-waybill-form-target~="tripRow"]') ?? [];
        for (const row of rows) {
            const date = calendarDate(row.querySelector('[name$="[date]"]')?.value);
            if (date) dates.add(date);
        }

        return dates;
    }

    /** Все отмеченные дни из корректных диапазонов (объединение), без отсечения по периоду. */
    markedDays() {
        const days = new Set();
        for (const row of this.absenceRows()) {
            const from = calendarDate(this.input(row, 'from').value);
            const to = calendarDate(this.input(row, 'to').value);
            if (!from || !to || from > to) continue;
            for (let date = from; date <= to; date = addDays(date, 1)) days.add(date);
        }

        return days;
    }

    /** Причина, по которой диапазоны нельзя показать календарём; null — можно. */
    dirtyReason(period) {
        const ranges = [];
        for (const row of this.absenceRows()) {
            const from = calendarDate(this.input(row, 'from').value);
            const to = calendarDate(this.input(row, 'to').value);
            if (!from || !to) return 'Укажите начало и окончание каждого периода без поездок, чтобы увидеть календарь.';
            if (from > to) return 'Начало периода без поездок не может быть позже окончания.';
            if (from < period.from || to > period.to) return 'Период без поездок должен находиться внутри периода путевого листа.';
            ranges.push({ from, to });
        }
        ranges.sort((left, right) => (left.from < right.from ? -1 : 1));
        for (let index = 1; index < ranges.length; index += 1) {
            if (ranges[index - 1].to >= ranges[index].from) return 'Периоды без поездок не должны пересекаться.';
        }

        return null;
    }

    absenceRows() {
        return this.rowsContainer ? Array.from(this.rowsContainer.querySelectorAll('[data-waybill-form-target~="absenceRow"]')) : [];
    }

    input(row, field) {
        return row.querySelector(`[name$="[${field}]"]`);
    }

    writeRanges(days) {
        const ranges = [];
        let start = null;
        let end = null;
        for (const date of days) {
            if (null === start) {
                start = date;
                end = date;
                continue;
            }
            if (addDays(end, 1) === date) {
                end = date;
                continue;
            }
            ranges.push([start, end]);
            start = date;
            end = date;
        }
        if (null !== start) ranges.push([start, end]);

        this.syncing = true;
        try {
            this.syncRows(ranges.length);
            this.absenceRows().forEach((row, index) => {
                const [from, to] = ranges[index] ?? ['', ''];
                const fromInput = this.input(row, 'from');
                const toInput = this.input(row, 'to');
                fromInput.value = from;
                toInput.value = to;
                // Синхронизируем скрытый date-range fallback-редактора с новыми значениями.
                fromInput.dispatchEvent(new Event('change', { bubbles: true }));
                toInput.dispatchEvent(new Event('change', { bubbles: true }));
            });
            this.renumberRows();
        } finally {
            this.syncing = false;
        }
        // Согласованное событие для остальных частей формы (например, шкалы в «Сверке пробега»):
        // при снятии последнего дня строки удаляются, и change-события уже неоткуда взять.
        this.form?.dispatchEvent?.(new Event('waybill:absences-changed', { bubbles: true }));
    }

    syncRows(count) {
        let rows = this.absenceRows();
        while (rows.length < count) {
            this.rowsContainer.appendChild(this.absenceTemplate.content.firstElementChild.cloneNode(true));
            rows = this.absenceRows();
        }
        while (rows.length > count) {
            rows[rows.length - 1].remove();
            rows = this.absenceRows();
        }
    }

    renumberRows() {
        this.absenceRows().forEach((row, index) => {
            row.querySelectorAll('[name]').forEach((input) => {
                input.name = input.name.replace(/\[(?:\d+|__i__)\]/, `[${index}]`);
            });
            row.querySelectorAll('[id], [for], [aria-controls], [aria-labelledby], [aria-describedby]').forEach((element) => {
                if (element.id) element.id = element.id.replace(/(?:\d+|__i__)$/, String(index));
                for (const attribute of ['for', 'aria-controls', 'aria-labelledby', 'aria-describedby']) {
                    const value = element.getAttribute(attribute);
                    if (!value) continue;
                    element.setAttribute(attribute, value.split(/\s+/).map((reference) => reference.replace(/(?:\d+|__i__)$/, String(index))).join(' '));
                }
            });
            const title = row.querySelector('[data-role="row-title"]');
            if (title) title.textContent = `Период ${index + 1}`;
        });
    }

    today() {
        const now = new Date();
        const local = new Date(now.getTime() - now.getTimezoneOffset() * 60000);

        return local.toISOString().slice(0, 10);
    }
}
