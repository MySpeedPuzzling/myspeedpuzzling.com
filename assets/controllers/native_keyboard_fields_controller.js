import { Controller } from '@hotwired/stimulus';
import { boxWithRoom, boxWithWords, isTextField, keepDelta, keptFieldOf, keyboardOverlap, listEnd, OWN_SCROLLER, roomInUse, sheetDelta, sheetOfField, visibleClientTop } from '../native_keyboard_keep.js';
import { fitList, LIST_AT_MOST, listsFillTheScreen, roomBesideHelp, WINDOW_FIELDS } from '../list_end.js';
import { closeList, giveCloseButton, nameInField, takeCloseButton, wordsAbove } from '../list_words.js';
import { scrollBehavior } from '../reduced_motion.js';

// The page's glide back once its room is no longer needed, at most
const ROOM_GLIDE_MS = 600;

// A bar or a layer of its own: the page's scroll would only move what is behind it
function standsFixed(element) {
    for (let at = element; at !== null; at = at.parentElement) {
        if (getComputedStyle(at).position === 'fixed') return true;
    }

    return false;
}

/**
 * The apps only (base.html.twig renders it for an app's user agent): a Tom Select picker - the add form's brand and
 * puzzle, the filters - opens its suggestions BELOW the field. With the on-screen keyboard up the field often sat right
 * above the keyboard and the list under it; on Android only the top of "Add as a new puzzle" peeked out, so the easy tap
 * was the one that creates a duplicate (R4-3, docs/features/mobile-apps/keyboard.md "Night 2026-12-04"). The Android
 * shell moves a focused field only when the field itself is hidden (KeyboardFocus) - it knows nothing of the list.
 *
 * While a picker has the focus and its list does not fit above the keyboard, the picker is scrolled to the top of what
 * is left, and the list is given the room down to the keyboard. It only scrolls and sizes; it never opens, closes,
 * selects or types - the pickers' own controllers keep all of that. One tap it keeps from them: into the field of a list
 * that is open already, which would close it.
 *
 * It also publishes what is left above the keyboard as `--native-viewport-height` / `--native-viewport-top` on <html>:
 * the global search sizes its results by it and stays at the top of what is visible (_native-flows.scss, R4-8).
 *
 * The iOS app only (`keep`, base.html.twig): a focused composer field - comments and their edit, the answer composer, the
 * ask / tip form (native_keyboard_keep.js) - is kept above the keyboard together with its button. WebKit brings up only
 * the caret's line; on a short pushed page Post sat under the floating accessory bar and the page could not be
 * scrolled there (keyboard.md "Composers under the accessory bar"). When the page is too short for that scroll, a
 * spacer of the keyboard's height goes after the page while the keyboard is up. Android's shell already moves a
 * hidden field (KeyboardFocus), and the device walk found its composers fine. The last field of any other page gets the same
 * spacer where the page ends too early for it (keyboard.md "The last field of a page"). A picker near the end of a short page (the add
 * form's Collection) gets the same spacer, or its list stays under the keyboard (keyboard.md "A picker at the end of a short
 * page").
 *
 * Also the iOS app only: while the keyboard is up, <html> carries `native-keyboard-up` and the open web modal is as high
 * as what is left above the keyboard (_native-app.scss). iOS never shrinks the layout viewport, so a bottom sheet stayed
 * under the keyboard - field, list and button - with nothing to scroll (keyboard.md "Sheets above the keyboard"). Sized
 * so, the sheet scrolls its focused field into view itself. iOS still moves the page behind the sheet up for the keyboard
 * and leaves it there: once the keyboard is gone, the page goes back to where it stood (keyboard.md "The page behind").
 */
export default class extends Controller {
    static values = { keep: Boolean };

    connect() {
        this.viewport = window.visualViewport ?? null;
        this.timers = [];
        this.keepTimers = [];
        this.revealTimers = [];
        this.room = null;
        // Nobody needs the room any more: it goes as soon as the page can do without it
        this.roomLeaves = false;
        this.roomTimer = null;
        // The next page is on its way: nothing glides any more
        this.pageLeaves = false;
        this.roomObserver = new MutationObserver(() => this.onPickerChange());
        // The page behind a sheet whose field has the focus: {y: where it stood, seen: where iOS put it}
        this.behind = null;
        // A list that is filled later than the last look (`schedule`): a slow answer left it under the keyboard until the
        // first letter, which then moved the field
        this.listObserver = new MutationObserver(() => this.fit());
        this.tallest = Math.max(window.innerHeight || 0, this.viewport ? this.viewport.height : 0);
        // The picker that was tapped and has neither a list nor a letter yet
        this.tapped = null;

        this.onFocusIn = (event) => {
            this.pageLeaves = false;
            if (this.keepValue) this.rememberPageBehind(event.target);
            if (this.pickerOf(event.target)) this.schedule();
            if (this.keeps(event.target)) this.scheduleKeep();
            // From one field to the next with the keyboard up: no resize tells about it
            if (this.keepValue && this.keyboardUp()) this.scheduleReveal();
        };
        this.onInput = (event) => {
            this.tapped = null;
            if (this.pickerOf(event.target)) this.schedule();
            if (this.keeps(event.target)) this.scheduleKeep();
        };
        this.onResize = () => {
            this.publishViewport();
            // First: a sheet gets its new size here, the picker in it is measured after
            if (this.keepValue) this.onKeyboardChange();
            if (this.pickerOf(document.activeElement)) this.schedule();
        };
        // Also moves the sheet along when iOS pans the page behind it. Never scroll the page back here: it fights iOS's own
        // animated scroll, and the sheet swung by 140 px instead of 17 (measured, iOS 27.2)
        this.onScroll = () => {
            this.publishViewport();
            this.followPageBehind();
        };
        // Never in a copy kept for Back: the spacer belongs to a keyboard that is gone by then
        this.onBeforeCache = () => {
            this.behind = null;
            this.releaseRoom();
            this.markKeyboard(false);
        };
        // A posted comment: the field keeps the focus (result_comments_controller.js) and the stream puts the comment
        // above it - no focus, input or resize tells about the composer moving down, so look again
        this.onSubmitEnd = () => {
            this.afterPost();
        };
        // The stream's comment lands after submit-end (Turbo renders it on a later frame, a slow answer later still):
        // look again once each stream action is in (device re-walk 2026-12-12 - the composer stayed 25 pt under the bar)
        this.onBeforeStreamRender = (event) => {
            if (!this.keepValue || !event.detail || typeof event.detail.render !== 'function') return;

            const render = event.detail.render;
            event.detail.render = async (streamElement) => {
                await render(streamElement);
                this.afterPost();
            };
        };

        // A tap into a field whose list is open already: Tom Select closes the list, and the keyboard goes with it. The puzzle
        // field opens by itself once a brand is chosen - who tapped it as well had to tap twice (keyboard.md). In the capture
        // phase, before Tom Select hears of it, and only for the text field: ×, the arrow and the entries are not it
        this.onClick = (event) => {
            if (this.isOpenPickersField(event.target)) event.stopPropagation();

            this.tapped = event.target instanceof Element && event.target.closest('.ts-control') !== null ? this.pickerOf(event.target) : null;
            if (this.tapped !== null) this.schedule();
        };

        this.onPageScroll = () => this.trimRoom();
        // Leaving closes the keyboard. The page's glide back would still run when the next page is put in place, and
        // that one slid up to its top (measured, iOS 27.2)
        this.onVisit = () => {
            this.pageLeaves = true;
            if (this.roomTimer !== null) window.scrollTo({ top: window.scrollY, left: 0, behavior: 'instant' });
        };

        document.addEventListener('click', this.onClick, true);
        window.addEventListener('scroll', this.onPageScroll, { passive: true });
        document.addEventListener('focusin', this.onFocusIn);
        document.addEventListener('input', this.onInput);
        document.addEventListener('turbo:before-cache', this.onBeforeCache);
        document.addEventListener('turbo:visit', this.onVisit);
        document.addEventListener('turbo:submit-end', this.onSubmitEnd);
        document.addEventListener('turbo:before-stream-render', this.onBeforeStreamRender);
        this.viewport?.addEventListener('resize', this.onResize);
        this.viewport?.addEventListener('scroll', this.onScroll);
        this.publishViewport();
    }

    disconnect() {
        document.removeEventListener('click', this.onClick, true);
        window.removeEventListener('scroll', this.onPageScroll);
        document.removeEventListener('focusin', this.onFocusIn);
        document.removeEventListener('input', this.onInput);
        document.removeEventListener('turbo:before-cache', this.onBeforeCache);
        document.removeEventListener('turbo:visit', this.onVisit);
        document.removeEventListener('turbo:submit-end', this.onSubmitEnd);
        document.removeEventListener('turbo:before-stream-render', this.onBeforeStreamRender);
        this.viewport?.removeEventListener('resize', this.onResize);
        this.viewport?.removeEventListener('scroll', this.onScroll);
        document.documentElement.style.removeProperty('--native-viewport-height');
        document.documentElement.style.removeProperty('--native-viewport-top');
        document.documentElement.style.removeProperty('--native-viewport-page-bottom');
        this.listObserver.disconnect();
        this.timers.forEach((timer) => clearTimeout(timer));
        this.timers = [];
        this.keepTimers.forEach((timer) => clearTimeout(timer));
        this.keepTimers = [];
        this.revealTimers.forEach((timer) => clearTimeout(timer));
        this.revealTimers = [];
        this.behind = null;
        this.releaseRoom();
        this.markKeyboard(false);
    }

    // The page's composer is scrolled by `keep`; one in a web modal (the result detail is a modal in the iOS app) by its
    // sheet - `reveal` - or the new comment pushes it under the keyboard while the field keeps the focus (PR #1076 review)
    afterPost() {
        if (this.keeps(document.activeElement)) this.scheduleKeep();
        if (this.keepValue && sheetOfField(document.activeElement) !== null) this.scheduleReveal();
    }

    keeps(element) {
        return this.keepValue && keptFieldOf(element) !== null;
    }

    // The keyboard came, went or changed its height (the predictive bar): the spacer goes with the keyboard, a kept
    // field is looked at again
    onKeyboardChange() {
        // A pinch zoom shrinks the visual viewport too
        if (!this.viewport || Math.abs(this.viewport.scale - 1) > 0.01) return;

        if (this.viewport.height > this.tallest) this.tallest = this.viewport.height;

        const keyboardUp = this.overlap() > 0;
        this.markKeyboard(keyboardUp);

        if (!keyboardUp) {
            this.closeRoom();
            this.putPageBehindBack();

            return;
        }

        if (keptFieldOf(document.activeElement)) this.scheduleKeep();
        this.scheduleReveal();
    }

    // A picker too, which sheetOfField() leaves to fit()
    inSheet(element) {
        return element instanceof Element && element.closest(OWN_SCROLLER) !== null;
    }

    // The first field of a sheet: from one to the next with the keyboard up, the page has been moved already
    rememberPageBehind(field) {
        if (!this.inSheet(field)) {
            // A closing window gives the focus back to its opener, often with the keyboard still up: only a field forgets
            if (isTextField(field)) this.behind = null;
        } else if (this.behind === null || !this.keyboardUp()) {
            this.behind = { y: window.scrollY, seen: window.scrollY };
        }
    }

    followPageBehind() {
        if (this.behind !== null && this.keyboardUp() && this.inSheet(document.activeElement)) {
            this.behind.seen = window.scrollY;
        }
    }

    // Only a page that still is where iOS put it: the scanner brings the row of a new puzzle into view by itself
    putPageBehindBack() {
        const { behind } = this;
        this.behind = null;

        if (behind !== null && Math.abs(window.scrollY - behind.seen) < 1 && Math.abs(window.scrollY - behind.y) >= 1) {
            window.scrollTo({ top: behind.y, left: 0, behavior: 'instant' });
        }
    }

    keyboardUp() {
        return document.documentElement.classList.contains('native-keyboard-up');
    }

    // A plain field in a sheet (a description, a note): into the part of the sheet that is left. iOS would pan the whole
    // page for it, but the sheet follows the visible part, so that never brought the field up
    scheduleReveal() {
        this.revealTimers.forEach((timer) => clearTimeout(timer));
        this.revealTimers = [0, 150, 450].map((delay) => setTimeout(() => this.reveal(), delay));
    }

    reveal() {
        this.followPageBehind();

        try {
            const field = document.activeElement;
            const sheet = this.keyboardUp() ? sheetOfField(field) : null;
            if (!sheet) return;

            let scroller = field.parentElement;
            while (scroller !== sheet && !(scroller.scrollHeight > scroller.clientHeight
                && ['auto', 'scroll'].includes(getComputedStyle(scroller).overflowY))) {
                scroller = scroller.parentElement;
            }

            const box = scroller.getBoundingClientRect();
            const sheetBox = sheet.getBoundingClientRect();
            const delta = sheetDelta(
                boxWithRoom(field),
                { top: Math.max(box.top, sheetBox.top), bottom: Math.min(box.bottom, sheetBox.bottom) },
            );
            // Never scrollBy() here: iOS 26 moves an element by it twice (keyboard.md "Fields above the keyboard")
            if (delta !== 0) scroller.scrollTop += delta;
        } catch {
            // Only comfort: a field that cannot be measured stays where WebKit put it
        }
    }

    markKeyboard(up) {
        document.documentElement.classList.toggle('native-keyboard-up', up);
    }

    overlap() {
        if (!this.viewport) return 0;

        return keyboardOverlap(Math.max(window.innerHeight || 0, this.tallest), this.viewport.height);
    }

    // The keyboard animates in and WebKit scrolls the caret's line up after the focus: look now and twice more
    scheduleKeep() {
        this.keepTimers.forEach((timer) => clearTimeout(timer));
        this.keepTimers = [0, 150, 450].map((delay) => setTimeout(() => this.keep(), delay));
    }

    keep() {
        try {
            const kept = keptFieldOf(document.activeElement);
            if (!kept || !this.viewport || Math.abs(this.viewport.scale - 1) > 0.01) return;

            const overlap = this.overlap();
            if (overlap === 0) return;

            const visibleTop = visibleClientTop(this.viewport, window.scrollY);
            const delta = keepDelta(
                kept.onlyAtPageEnd ? boxWithWords(kept.field) : kept.field.getBoundingClientRect(),
                kept.submit ? kept.submit.getBoundingClientRect() : null,
                visibleTop,
                visibleTop + this.viewport.height,
            );
            if (delta === 0 || (kept.onlyAtPageEnd && window.scrollY + delta <= this.pageEnd()) || standsFixed(kept.field)) return;

            this.ensureRoom(overlap);
            window.scrollBy({ top: delta, left: 0, behavior: 'instant' });
        } catch {
            // Only comfort: a field that cannot be measured stays where WebKit put it
        }
    }

    // How far the page scrolls by itself, without the room
    pageEnd() {
        const room = this.room?.isConnected ? parseInt(this.room.style.height, 10) : 0;

        return Math.max(0, document.scrollingElement.scrollHeight - room - window.innerHeight);
    }

    // Room to scroll into: the page ends with a block of the keyboard's height while the keyboard is up (under the
    // keyboard - nobody sees it)
    ensureRoom(height) {
        this.roomLeaves = false;
        clearTimeout(this.roomTimer);
        this.roomTimer = null;

        if (this.room && this.room.isConnected) {
            if (parseInt(this.room.style.height, 10) < height) this.room.style.height = `${height}px`;

            return;
        }

        const room = document.createElement('div');
        room.setAttribute('aria-hidden', 'true');
        room.setAttribute('data-native-keyboard-room', '');
        room.style.height = `${height}px`;
        room.style.pointerEvents = 'none';
        document.body.append(room);
        this.room = room;
    }

    releaseRoom() {
        clearTimeout(this.roomTimer);
        this.roomTimer = null;
        this.roomObserver.disconnect();
        this.roomLeaves = false;
        this.room?.remove();
        this.room = null;
    }

    // The room goes, the page stays where it is: what holds it there goes with the next scroll up, or with the keyboard
    leaveRoom() {
        this.roomLeaves = true;
        this.trimRoom();
    }

    trimRoom() {
        if (!this.room || !this.roomLeaves) return;

        try {
            const height = parseInt(this.room.style.height, 10);
            const inUse = roomInUse(window.scrollY, window.innerHeight, document.scrollingElement.scrollHeight, height);

            if (inUse === 0) {
                this.releaseRoom();
            } else if (inUse < height) {
                this.room.style.height = `${inUse}px`;
            }
        } catch {
            this.releaseRoom();
        }
    }

    // The keyboard has gone and the room would be seen: the page glides to its own end, never a jump
    closeRoom() {
        if (this.roomTimer !== null) return;

        this.leaveRoom();
        if (!this.room || this.pageLeaves) return;

        this.roomTimer = setTimeout(() => this.releaseRoom(), ROOM_GLIDE_MS);
        window.scrollTo({ top: window.scrollY - parseInt(this.room.style.height, 10), left: 0, behavior: scrollBehavior() });
        this.trimRoom();
    }

    // The iOS app: a page that ends before the picker is where it has to be gets room at its end, for as long as the list
    // is open. Not in a sheet, that one scrolls itself
    roomForPicker(wrapper, delta) {
        try {
            const overlap = this.overlap();
            if (!this.keepValue || overlap === 0) return;

            const end = document.scrollingElement.scrollHeight - window.innerHeight;
            const missing = Math.ceil(window.scrollY + delta - Math.max(0, end));
            if (missing <= 0) return;

            this.ensureRoom(Math.max(overlap, (this.room ? parseInt(this.room.style.height, 10) : 0) + missing));
            this.roomPicker = wrapper;
            this.roomObserver.disconnect();
            this.roomObserver.observe(wrapper, { attributes: true, attributeFilter: ['class'] });
        } catch {
            // The page scrolls as far as it goes, as without the room
        }
    }

    onPickerChange() {
        if (!this.roomPicker.classList.contains('dropdown-active')) {
            this.leaveRoom();
        } else if (this.roomLeaves) {
            this.schedule();
        }
    }

    publishViewport() {
        if (!this.viewport || Math.abs(this.viewport.scale - 1) > 0.01) return;

        const style = document.documentElement.style;
        style.setProperty('--native-viewport-height', `${Math.round(this.viewport.height)}px`);
        style.setProperty('--native-viewport-top', `${Math.max(0, Math.round(this.viewport.offsetTop))}px`);
        // Where the visible part ends on the page: the white behind the keyboard's bar starts there (_native-app.scss)
        if (this.keepValue) {
            style.setProperty('--native-viewport-page-bottom', `${Math.round(this.viewport.pageTop + this.viewport.height)}px`);
        }
    }

    pickerOf(element) {
        if (!(element instanceof Element)) return null;

        return element.closest('.ts-wrapper');
    }

    isOpenPickersField(element) {
        const wrapper = this.pickerOf(element);

        // A marked entry (several can be chosen): the tap takes the mark off, Tom Select does that
        return wrapper !== null && element.matches('input') && element === document.activeElement && wrapper.classList.contains('dropdown-active')
            && wrapper.querySelector('.ts-control .active') === null;
    }

    // The keyboard animates in and the list fills after a fetch: look now, once the page has its new size, once more, and
    // whenever the list gets other rows
    schedule() {
        this.listObserver.disconnect();
        const list = this.pickerOf(document.activeElement)?.querySelector('.ts-dropdown-content');
        if (list) this.listObserver.observe(list, { childList: true });

        this.timers.forEach((timer) => clearTimeout(timer));
        this.timers = [0, 150, 450].map((delay) => setTimeout(() => this.fit(), delay));
    }

    // The words over a picker ("Artist") stay with it when it goes to the top: in the iOS app, and wherever the list fills the screen
    labelAbove(wrapper, room) {
        return this.keepValue || listsFillTheScreen() ? wordsAbove(document.activeElement, wrapper, room) : 0;
    }

    // Where a list's rows are, from its own top - none where "Add as a new …" sticks to its end
    rowsOf(content) {
        const start = content.getBoundingClientRect().top - content.scrollTop;
        const rows = [...content.querySelectorAll('[data-selectable]')];

        if (rows.some((row) => row.classList.contains('create') && getComputedStyle(row).position === 'sticky')) return [];

        return rows.map((row) => {
            const { top, bottom } = row.getBoundingClientRect();

            return { top: top - start, bottom: bottom - start, last: row.classList.contains('create') };
        });
    }

    // A search that shows its list from the first letters on ("Somebody else?"): the tap brings it to its place already, or the page
    // would move under the typing
    awaitsLetters(wrapper) {
        const tom = wrapper.previousElementSibling?.tomselect;

        return listsFillTheScreen() && this.tapped === wrapper && this.overlap() > 0 && document.activeElement.value === ''
            && tom !== undefined && !tom.settings.preload && (!tom.settings.openOnFocus || Object.keys(tom.options).length === 0);
    }

    fit() {
        try {
            const wrapper = this.pickerOf(document.activeElement);
            const isOpen = wrapper !== null && wrapper.classList.contains('dropdown-active');
            if (!wrapper || (!isOpen && !this.awaitsLetters(wrapper))) return;
            // Its list was there: closed again it moves nothing
            if (isOpen) this.tapped = null;

            const dropdown = wrapper.querySelector('.ts-dropdown');
            const content = wrapper.querySelector('.ts-dropdown-content');
            if (!dropdown || !content) return;

            // What is left above the keyboard, in the page's coordinates. A sheet sized to it is measured itself: once
            // iOS has panned the page, its client coordinates no longer start at the layout viewport
            const sheet = this.keyboardUp() ? wrapper.closest(OWN_SCROLLER) : null;
            const sheetRect = sheet ? sheet.getBoundingClientRect() : null;
            let visibleTop = sheetRect ? sheetRect.top : (this.viewport ? visibleClientTop(this.viewport, window.scrollY) : 0);
            let visibleBottom = sheetRect ? sheetRect.bottom : visibleTop + (this.viewport ? this.viewport.height : window.innerHeight);
            // A window whose title and buttons stay while its fields scroll: the list ends where the fields end, never behind
            // the buttons
            const fills = listsFillTheScreen();
            const fields = wrapper.closest(fills ? WINDOW_FIELDS : '.modal-dialog-scrollable .modal-body');
            if (fields && getComputedStyle(fields).overflowY !== 'visible') {
                const fieldsRect = fields.getBoundingClientRect();
                visibleTop = Math.max(visibleTop, fieldsRect.top);
                visibleBottom = Math.min(visibleBottom, fieldsRect.bottom);
            }
            const margin = 8;

            // A bar docked on the keyboard (_native-app.scss `[data-native-keyboard-dock]`): nothing to scroll, the list
            // opens upwards and gets the room up to the top of what is left. Measured from the bar's end, which sits on
            // the keyboard - no client coordinates, which mean another thing once iOS has panned the page
            const dock = this.keyboardUp() && this.viewport ? wrapper.closest('[data-native-keyboard-dock]') : null;
            if (dock) {
                if (!isOpen) return;

                const below = dock.getBoundingClientRect().bottom - dropdown.getBoundingClientRect().bottom;
                const up = Math.floor(this.viewport.height - below - margin);

                if (up >= 120 && listsFillTheScreen()) {
                    fitList(content, Math.min(up, LIST_AT_MOST));

                    return;
                }

                content.style.maxHeight = up >= 120 ? `${Math.min(up, 480)}px` : '';

                return;
            }

            const wrapperRect = wrapper.getBoundingClientRect();
            // The lines under and over the rows (tom_select_list_help.js, tom_select_list_failed.js) stay above the keyboard
            // with them
            const help = [...dropdown.querySelectorAll('.ts-list-help, .ts-list-failed')].reduce((sum, line) => sum + line.offsetHeight, 0);
            const wanted = isOpen ? Math.min(content.scrollHeight, fills ? LIST_AT_MOST : 320) + help : LIST_AT_MOST;
            const words = this.labelAbove(wrapper, visibleBottom - visibleTop - 3 * margin);
            // Under a window's title a little less, or the lowest strokes of the words above the field show there
            const above = (fields ? margin / 2 : margin) + words;

            if (wrapperRect.bottom + wanted + margin > visibleBottom && wrapperRect.top > visibleTop + above) {
                // The field to the top of what is left: room for the list below it. The page's own scroller (or a
                // modal's) moves, never the page behind a modal. Older shells still show the sticky web header
                // (--header-height, 0 with native bar buttons): the field stops below it. In a window there is none
                if (!sheet) this.roomForPicker(wrapper, wrapperRect.top - visibleTop - above);
                wrapper.style.scrollMarginTop = wrapper.closest(OWN_SCROLLER) ? `${above}px` : `calc(var(--header-height, 0px) + ${above}px)`;
                wrapper.scrollIntoView({ block: 'start', behavior: 'instant' });
                wrapper.style.scrollMarginTop = '';
            }

            if (!isOpen) return;

            // The keyboard's bar may give some room back after the field went up without its words: it stays, and they do too
            const wordsAreSeen = words > 0 && wrapper.getBoundingClientRect().top - words >= visibleTop - 1;

            if (fills && wordsAreSeen && !wrapper.closest(OWN_SCROLLER)) {
                giveCloseButton(wrapper, () => closeList(wrapper));
            } else {
                takeCloseButton(wrapper);
                const head = sheet ? 0 : Number.parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--header-height')) || 0;
                if (fills) nameInField(wrapper, document.activeElement, visibleTop + head);
            }

            // The list down to the keyboard: more than Tom Select's two or three rows, never under the keyboard
            let room = Math.floor(visibleBottom - dropdown.getBoundingClientRect().top - margin - help);
            if (fills) room = roomBesideHelp(content, room);
            // Two rows are enough to scroll in: an iPhone SE leaves the brands 111 px beside their help line, a phone on its
            // side a window hardly more
            const least = this.keepValue || fields ? 64 : 120;

            if (fills && room >= least) {
                fitList(content, Math.min(room, LIST_AT_MOST));

                return;
            }

            // A low window: what follows looks out from below. Not where "Add as a new …" stays in view there itself
            if (fields) room = listEnd(room, this.rowsOf(content));
            content.style.maxHeight = room >= least ? `${Math.min(room, 480)}px` : '';
        } catch {
            // Only comfort: a picker that cannot be measured keeps working as before
        }
    }
}
