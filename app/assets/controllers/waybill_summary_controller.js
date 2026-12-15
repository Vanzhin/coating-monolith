import { Controller } from '@hotwired/stimulus';

const STICKY_GAP = 12;

export default class extends Controller {
    static targets = ['card'];

    connect() {
        this.onResize = this.updateSticky.bind(this);
        this.onScroll = this.updateSticky.bind(this);
        this.onFocus = this.revealFocusedElement.bind(this);
        this.pinAnchors = new Map();
        this.previousScroll = window.scrollY;
        this.stackTop = null;
        this.previousEdge = null;
        this.previousFirstTop = null;
        this.focusClearance = null;
        window.addEventListener('resize', this.onResize);
        window.addEventListener('scroll', this.onScroll, { passive: true });
        window.visualViewport?.addEventListener('resize', this.onResize);
        window.visualViewport?.addEventListener('scroll', this.onResize);
        document.addEventListener('focusin', this.onFocus);
        this.element.classList.add('wb-right--enhanced');
        this.cardTargets.forEach((card) => {
            const toggle = card.querySelector('[data-summary-toggle]');
            if (toggle) toggle.hidden = false;
            card.querySelector('[data-summary-pin]').hidden = false;
            this.setExpanded(card, true, false);
            this.setPinned(card, false);
        });
        if (typeof ResizeObserver !== 'undefined') {
            this.resizeObserver = new ResizeObserver(this.onResize);
            [...this.cardTargets, this.element.lastElementChild, document.querySelector('.wb-top'), document.querySelector('.form-savebar')]
                .filter(Boolean).forEach((item) => this.resizeObserver.observe(item));
        }
        this.updateSticky();
    }

    disconnect() {
        this.focusClearance = null;
        window.removeEventListener('resize', this.onResize);
        window.removeEventListener('scroll', this.onScroll);
        window.visualViewport?.removeEventListener('resize', this.onResize);
        window.visualViewport?.removeEventListener('scroll', this.onResize);
        document.removeEventListener('focusin', this.onFocus);
        this.resizeObserver?.disconnect();
        this.cardTargets.forEach((card) => {
            this.setExpanded(card, true, false);
            const toggle = card.querySelector('[data-summary-toggle]');
            if (toggle) toggle.hidden = true;
            card.querySelector('[data-summary-pin]').hidden = true;
            card.classList.remove('wb-summary-card--sticky');
            card.style.removeProperty('--wb-summary-sticky-top');
        });
        this.element.classList.remove('wb-right--enhanced');
        this.element.closest('.wb-layout')?.style.removeProperty('--wb-right-flow-height');
    }

    toggle(event) {
        const card = event.currentTarget.closest('[data-waybill-summary-target="card"]');
        this.setExpanded(card, event.currentTarget.getAttribute('aria-expanded') !== 'true');
        this.updateSticky();
    }

    togglePin(event) {
        this.focusClearance = null;
        const card = event.currentTarget.closest('[data-waybill-summary-target="card"]');
        const pinned = event.currentTarget.getAttribute('aria-pressed') !== 'true';
        if (pinned) {
            this.pinAnchors.set(card, { top: card.getBoundingClientRect().top, scrollY: window.scrollY });
        } else {
            this.pinAnchors.delete(card);
        }
        this.setPinned(card, pinned);
        this.updateSticky();
    }

    setPinned(card, pinned) {
        const button = card.querySelector('[data-summary-pin]');
        button.setAttribute('aria-pressed', String(pinned));
        const name = card.id === 'odometer-control' ? 'сводку' : 'автоподбор';
        button.setAttribute('aria-label', `${pinned ? 'Открепить' : 'Закрепить'} ${name}`);
        if (!pinned) card.classList.remove('wb-summary-card--sticky');
    }

    setExpanded(card, expanded, animate = true) {
        const button = card.querySelector('[data-summary-toggle]');
        const details = card.querySelector('[data-summary-details]');
        details._summaryTransition = null;
        if (!animate) details.classList.add('wb-summary-details--instant');
        button?.setAttribute('aria-expanded', String(expanded));
        const name = card.id === 'odometer-control' ? 'сводку' : 'автоподбор';
        button?.setAttribute('aria-label', `${expanded ? 'Свернуть' : 'Развернуть'} ${name}`);
        const opening = expanded && animate && details.classList.contains('is-collapsed');
        details.inert = !expanded || opening;
        details.setAttribute('aria-hidden', String(!expanded || opening));
        details.classList.toggle('is-collapsed', !expanded);
        if (opening) {
            const transition = details.getAnimations?.().find((animation) => animation.transitionProperty === 'grid-template-rows');
            if (transition) {
                details._summaryTransition = transition;
                const finishOpening = () => {
                    if (details._summaryTransition !== transition) return;
                    details._summaryTransition = null;
                    details.inert = false;
                    details.setAttribute('aria-hidden', 'false');
                };
                transition.finished.then(finishOpening, finishOpening);
            } else {
                details.inert = false;
                details.setAttribute('aria-hidden', 'false');
            }
        }
        if (!animate) {
            void details.offsetHeight;
            details.classList.remove('wb-summary-details--instant');
        }
    }

    updateSticky(focusTop = null) {
        if (typeof focusTop !== 'number') focusTop = null;
        const header = document.querySelector('.wb-top');
        const savebar = document.querySelector('.form-savebar');
        const viewportTop = window.visualViewport?.offsetTop ?? 0;
        const headerRect = header?.getBoundingClientRect();
        const top = Math.max(viewportTop, headerRect?.bottom ?? 0) + STICKY_GAP;
        const savebarStyle = savebar ? getComputedStyle(savebar) : null;
        const bottom = savebarStyle && savebarStyle.display !== 'none'
            ? savebar.getBoundingClientRect().height + (parseFloat(savebarStyle.bottom) || 0) + STICKY_GAP : STICKY_GAP;
        const gap = parseFloat(getComputedStyle(this.element).rowGap) || 0;
        const pinned = this.cardTargets.filter((card) => card.querySelector('[data-summary-pin]').getAttribute('aria-pressed') === 'true');
        const height = pinned.reduce((sum, card) => sum + card.getBoundingClientRect().height, 0) + Math.max(0, pinned.length - 1) * gap;
        const viewportHeight = window.visualViewport?.height ?? window.innerHeight;
        // A tall pinned stack follows the page until its bottom becomes visible;
        // scrolling back reverses the movement without introducing a nested scroller.
        const minimumTop = top - Math.max(0, top + height + bottom - (viewportTop + viewportHeight));
        const delta = window.scrollY - this.previousScroll;
        this.previousScroll = window.scrollY;
        const currentTop = (this.stackTop ?? top) + (this.previousEdge === null ? 0 : top - this.previousEdge);
        this.previousEdge = top;
        const distanceToEdge = this.previousFirstTop === null ? 0 : Math.max(0, this.previousFirstTop - currentTop);
        const movement = delta > 0 ? Math.max(0, delta - distanceToEdge) : delta;
        this.stackTop = Math.max(minimumTop, Math.min(top, currentTop - movement));
        if (minimumTop === top || pinned.length === 0) this.stackTop = top;
        if (this.focusClearance) {
            const { element, stackTop, elementTop, height: focusHeight } = this.focusClearance;
            const rect = element.getBoundingClientRect();
            const visibleBottom = viewportTop + viewportHeight - bottom;
            if (document.activeElement !== element || !pinned.length || rect.bottom <= top || rect.top >= visibleBottom) {
                this.focusClearance = null;
            } else {
                this.stackTop = Math.min(this.stackTop, stackTop + rect.top - elementTop - (height - focusHeight));
            }
        }
        if (focusTop !== null && pinned.length) this.stackTop = Math.min(this.stackTop, focusTop);
        let offset = this.stackTop;
        let previousBottom = null;
        pinned.forEach((card) => {
            const anchor = this.pinAnchors.get(card);
            const anchoredTop = anchor ? anchor.top - (window.scrollY - anchor.scrollY) : offset;
            const stickyTop = Math.max(previousBottom ?? -Infinity, Math.min(offset, anchoredTop));
            card.style.setProperty('--wb-summary-sticky-top', `${stickyTop}px`);
            card.classList.add('wb-summary-card--sticky');
            if (anchor && anchoredTop >= offset) this.pinAnchors.delete(card);
            offset += card.getBoundingClientRect().height + gap;
            previousBottom = card.getBoundingClientRect().bottom + gap;
        });
        this.previousFirstTop = pinned.length ? pinned[0].getBoundingClientRect().top : null;
        const children = [...this.element.children];
        const flowHeight = children.reduce((sum, child) => sum + child.getBoundingClientRect().height, 0) + Math.max(0, children.length - 1) * gap;
        this.element.closest('.wb-layout')?.style.setProperty('--wb-right-flow-height', `${flowHeight}px`);
    }

    revealFocusedElement(event) {
        this.focusClearance = null;
        const card = event.target.closest('[data-waybill-summary-target="card"]');
        const layout = this.element.closest('.wb-layout');
        if (!layout?.contains(event.target)) return;
        const viewportTop = window.visualViewport?.offsetTop ?? 0;
        const headerBottom = document.querySelector('.wb-top')?.getBoundingClientRect().bottom ?? 0;
        const savebar = document.querySelector('.form-savebar');
        const savebarStyle = savebar ? getComputedStyle(savebar) : null;
        const bottom = viewportTop + (window.visualViewport?.height ?? window.innerHeight)
            - (savebarStyle && savebarStyle.display !== 'none' ? savebar.getBoundingClientRect().height + (parseFloat(savebarStyle.bottom) || 0) : 0)
            - STICKY_GAP;
        const top = Math.max(viewportTop, headerBottom) + STICKY_GAP;
        const rect = event.target.getBoundingClientRect();
        if (!card) {
            const pinned = this.cardTargets.filter((item) => item.querySelector('[data-summary-pin]').getAttribute('aria-pressed') === 'true');
            const overlapping = pinned.filter((item) => {
                const bounds = item.getBoundingClientRect();
                return rect.left < bounds.right && rect.right > bounds.left && rect.top < bounds.bottom && rect.bottom > bounds.top;
            });
            if (overlapping.length) {
                const lastBottom = pinned[pinned.length - 1].getBoundingClientRect().bottom;
                this.updateSticky(this.stackTop - (lastBottom - Math.max(top, rect.top) + STICKY_GAP));
                const gap = parseFloat(getComputedStyle(this.element).rowGap) || 0;
                const height = pinned.reduce((sum, item) => sum + item.getBoundingClientRect().height, 0) + (pinned.length - 1) * gap;
                this.focusClearance = { element: event.target, stackTop: this.stackTop, elementTop: rect.top, height };
            }
            const adjustment = rect.top < top ? rect.top - top : rect.bottom > bottom ? rect.bottom - bottom : 0;
            if (adjustment) window.scrollBy(0, adjustment);
            return;
        }
        if (card.querySelector('[data-summary-pin]').getAttribute('aria-pressed') !== 'true') return;
        const adjustment = rect.top < top ? top - rect.top : rect.bottom > bottom ? bottom - rect.bottom : 0;
        if (adjustment) {
            this.stackTop += adjustment;
            this.updateSticky();
        }
    }
}
