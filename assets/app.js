// Platform detection for native apps (must run before anything else). The same markers as
// src/Services/PlatformDetector.php: Hotwire Native's own tokens and our MySpeedPuzzling prefix.
(function() {
    const userAgent = navigator.userAgent || '';

    if (/Hotwire Native iOS|Turbo Native iOS|MySpeedPuzzling iOS/.test(userAgent)) {
        window.nativePlatform = 'ios';
    } else if (/Hotwire Native Android|Turbo Native Android|MySpeedPuzzling Android/.test(userAgent)) {
        window.nativePlatform = 'android';
    } else {
        window.nativePlatform = 'web';
    }

    window.isNativeApp = window.nativePlatform !== 'web';

    // Add classes to document root for CSS targeting
    document.documentElement.classList.add('platform-' + window.nativePlatform);
    if (window.isNativeApp) {
        document.documentElement.classList.add('native-app');
    }
})();

// Safari before 16 has no form.requestSubmit(): before everything that hears a click or a submit
import './request_submit.js';
// Before Turbo: a page with something unsaved hears Back first
import './back_question.js';
import './styles/app.scss';
import './styles/live_refresh.scss';

// start the Stimulus application
import { app } from './bootstrap';
import { installChartColours } from './chart_colours.js';

// Bootstrap - selective JS imports via named exports (tree-shakes unused components)
import { Modal, Dropdown, Collapse, Tab } from 'bootstrap';
import 'bootstrap-icons/font/bootstrap-icons.min.css';

// Expose on window.bootstrap for controllers that use bootstrap.Modal etc.
window.bootstrap = { Modal, Dropdown, Collapse, Tab };

import * as Turbo from '@hotwired/turbo';
import './turbo-stream-actions.js'
import { installQuestion } from './question.js';
import { installWindowKeyboard } from './window_keyboard.js';
import { installPhoneBar } from './phone_bar.js';
import { installListOverKeyboard } from './list_over_keyboard.js';
import { installListSwipe } from './list_swipe.js';
import { installPhoneMenu } from './phone_menu.js';
import { installKeptWords } from './kept_words.js';
import { installSending } from './sending.js';
import { installFormSetAside } from './form_set_aside.js';
import { installActionLists } from './action_list.js';
import { installDropdownAfterRedraw } from './dropdown_after_redraw.js';
import { installClearedFilters } from './cleared_filters.js';
import { installChosenPhotoKept } from './chosen_photo_kept.js';
import { installCreateOptionLabels } from './tom_select_create_option.js';
import { installDefaultOptionBadges } from './tom_select_default_option.js';
import { installCursorRoom } from './tom_select_cursor_room.js';
import { installPunctuationSearch } from './tom_select_punctuation.js';

installCreateOptionLabels();
installDefaultOptionBadges();
installCursorRoom();
installPunctuationSearch();

// After a sign-out (or another player signing in) the live result entry's saved rounds and drafts of the previous
// player leave the device (competition toolkit C4, live_entry_device.js) - one localStorage read on every other device
import { leftLiveEntryCleanup } from './live_entry_device.js';
import { installAnchorAfterForm } from './anchor_after_form.js';
import { installRefusedForms } from './refused_form.js';
import { installBackOnTheWeb } from './back_in_place.js';
import { keepEntryOverReload } from './entry_over_reload.js';
import { installErrorPage } from './error_page.js';
import { installHeldRow } from './held_row.js';
import { installKeptRows } from './kept_rows.js';
import { installRememberedLists } from './remembered_lists.js';
import { installStayInPlace } from './stay_in_place.js';
import { installTrackedParts } from './tracked_parts.js';
import { keepScrollRestorationManualInApps } from './native_scroll_restoration.js';
import { installNativeAddFormScroll } from './native_add_form_scroll.js';
import { installNativeBackAddress } from './native_back_address.js';
import { installNativePageCache } from './native_page_cache.js';
import { installNativeLanguage } from './native_language.js';
import { installNativeHandedMessage } from './native_handed_message.js';
import { installNativeKeptAnswer } from './native_kept_answer.js';
import { installNativePageRefresh } from './native_page_refresh.js';
import { installNativeUnsavedWork } from './native_unsaved_work.js';
import { installNativeVisitLimit } from './native_visit_limit.js';
import { installNativeSheets } from './native_sheets.js';
import { installNativeWindowDim } from './native_window_dim.js';
import { installNativeWindowStrips } from './native_window_strips.js';
import { installNativeTabFront } from './native_tab_front.js';
import { installNativeHorizontalScroll } from './native_horizontal_scroll.js';
import { installNativeRefreshHold } from './native_refresh_hold.js';
import { installNativeNewPageAtTop } from './native_new_page_at_top.js';
import { installNativeWindowPull } from './native_window_pull.js';
import { installViewerLockRelease } from './viewer_lock.js';
import { installStaleScrollLockRelease } from './stale_scroll_lock.js';
import { installLeftPageRelease } from './left_page_release.js';
import { getComponent } from '@symfony/ux-live-component';
import { prefersReducedMotion } from './reduced_motion.js';
import { installLazyImageReveal, revealLoadedLazyImages } from './lazy_image_reveal.js';
import { installLiveLostRequest } from './live_lost_request.js';
import { installShowMoreLate } from './show_more_late.js';
import { installFrameLost } from './frame_lost.js';
import { installFrameMore } from './frame_more.js';
import { installPushOpenMarkerCleanup } from './push_open_marker.js';
import { useLettersOfThePage } from './chart_letters.js';
import { installChartTooltipDismiss } from './chart_tooltip_dismiss.js';

document.addEventListener('turbo:load', () => leftLiveEntryCleanup());
// Stopwatch taps the server has not heard of yet (stopped offline, then the app went elsewhere): sent from whatever page
// is open - one localStorage read, the module only when something waits (stopwatch_sync.js)
document.addEventListener('turbo:load', () => {
    try {
        if (window.localStorage.getItem('stopwatch-outbox') !== null || window.localStorage.getItem('stopwatch-queue') !== null) {
            import('./stopwatch_sync.js').then(({ stopwatchOutbox }) => stopwatchOutbox().drain());
        }
    } catch {
        // No storage: nothing can be waiting
    }
});

// A push's page drops its `?pushed=` marker from the address once loaded (push_open_marker.js)
installPushOpenMarkerCleanup(document, window);

Turbo.config.drive.progressBarDelay = 0;

// "Delete this comment?" in our own window instead of the browser's box - web only (question.js)
installQuestion(Turbo);
// The end of a window above a phone browser's keyboard
installWindowKeyboard();
installPhoneBar();
// The list under a field goes down to the keyboard, its field to the top of the page
installListOverKeyboard();
installListSwipe();
installPhoneMenu();
// The lists behind ⋯: from the bottom on a phone (action_list.js)
installActionLists(Dropdown);
// A button that stayed while its list was redrawn opens the new one (dropdown_after_redraw.js)
installDropdownAfterRedraw(Dropdown);
// "Clear all" in an empty place: the focus goes to the list (cleared_filters.js)
installClearedFilters();
// The window of files opened again and left: the photo chosen before stays (chosen_photo_kept.js)
installChosenPhotoKept();
// Comments and messages not sent yet: what was kept for a day, a signed-out or another account goes (kept_words.js)
installKeptWords();
// The ring in a button while its form is on its way, and what a form says that could not be sent (sending.js)
installSending();

// Back and Forward on the web (back_in_place.js). Not in the apps: there Back pops a native screen and Hotwire Native runs
// its own restore visit (docs/features/mobile-apps/README.md D3)
if (!window.isNativeApp) {
    installBackOnTheWeb(Turbo.session.history);
    // A reload finds the rows that were shown and the old place (entry_over_reload.js)
    keepEntryOverReload(Turbo.session.history);
}

// An error page inside the site runs no script a second time (error_page.js)
installErrorPage();

// Back to the add form finds what was typed, on the web and in the apps (form_set_aside.js)
installFormSetAside(Turbo.session, app);

// A list opened with "Show more" comes back as long as it was, in the apps too: that tap drops their kept copy (kept_rows.js)
installKeptRows(Turbo.session);
installRememberedLists(Turbo.session);

// A page loaded again after a change in a window over it stays in its place (stay_in_place.js)
installStayInPlace(Turbo.session);
installHeldRow();

// A form that leads to a place on a page (`#hidden-results`) opens it there (anchor_after_form.js)
installAnchorAfterForm();

// A page that Turbo loads twice, because its sheets are other ones, keeps its one-time message (tracked_parts.js)
installTrackedParts(Turbo.session);

// A refused form shows its topmost mistake
installRefusedForms();

// After Turbo morph/render, cached images lose the "loaded" class.
// Re-check all lazy images and mark already-complete ones as loaded.
function revealCachedLazyImages() {
    revealLoadedLazyImages(document);
}
// The same after every Live Component render: another sort or filter moves a row from the first four (rendered loaded)
// further down, the morph takes "loaded" away and the picture stayed a grey box (lazy_image_reveal.js)
installLazyImageReveal(document);
document.addEventListener('turbo:render', revealCachedLazyImages);
document.addEventListener('turbo:morph', revealCachedLazyImages);
document.addEventListener('turbo:frame-render', revealCachedLazyImages);

// A Live component whose request was cut off answers again and says so (live_lost_request.js)
installLiveLostRequest(document);
// "Show more" that takes long says so (show_more_late.js)
installShowMoreLate(document);
// ... and a link that brings a list's next rows into a frame shows that it works and what went wrong (frame_more.js)
installFrameMore(document);
installFrameLost(document);
// A Turbo Stream that morphs a part of the page (`method="morph"`) takes "loaded" off the pictures it keeps too
document.addEventListener('turbo:morph-element', function (event) {
    var img = event.target;

    if (img instanceof HTMLImageElement && img.classList.contains('lazy-img') && img.complete && img.naturalWidth > 0) {
        img.classList.add('loaded');
    }
});

// The charts' colours in the light and in the dark look (chart_colours.js)
installChartColours(app);

// register zoom plugin only when a chart initializes (lazy-loaded)
document.addEventListener('chartjs:init', function (event) {
    useLettersOfThePage(event.detail.Chart);
    // Charts draw at once when the visitor asked their system for less motion (reduced_motion.js)
    if (prefersReducedMotion()) {
        event.detail.Chart.defaults.animation = false;
    }
    // A touch outside a chart (a tap or the start of a scroll) closes its tooltip (chart_tooltip_dismiss.js)
    installChartTooltipDismiss(document, event.detail.Chart);
    import('chartjs-plugin-zoom').then(function (module) {
        const Chart = event.detail.Chart;
        Chart.register(module.default);
    });
});

// A page loaded again in the apps starts at the top, not where the previous load was scrolled (native_scroll_restoration.js)
if (window.isNativeApp) {
    keepScrollRestorationManualInApps();
    // The add form after a save (Back from the recap, a re-tap of Add) starts at the top too (native_add_form_scroll.js)
    installNativeAddFormScroll();
}

// A photo viewer left open when its page went (Back in the apps, a tapped push) leaves no scroll lock on the next page:
// <html> outlives Turbo's visits (viewer_lock.js)
installViewerLockRelease(document);
// The same for a scroll lock on <body> that no open modal / sheet / search owns any more - taken off when a page is put in
// place, refreshed, shown again or a stream was rendered (stale_scroll_lock.js; the apps' kept copies never carry one)
installStaleScrollLockRelease(document, window);

// Bootstrap instances left on the page that went (a dropdown or collapse opened through its data API, a modal nobody
// disposed) and Chromium's hold on responsive pictures kept that whole <body> alive for the document's life - in the
// apps one document per tab for the session (left_page_release.js)
installLeftPageRelease(document, [Modal, Dropdown, Collapse, Tab]);

// A sideways swipe on a strip (Trending, Your events, chips) is not taken by Android's pull-to-refresh at the top of a
// page (native_horizontal_scroll.js) - Hotwire Android only spares vertical scrollers
if (window.nativePlatform === 'android') {
    installNativeHorizontalScroll(window);
    // Nor a flick that closes a card or a sheet (native_refresh_hold.js)
    installNativeRefreshHold(window);
}

// A finger on a window's head or on the dim never pulls away the iPhone app's own sheet under it (native_window_pull.js)
if (window.nativePlatform === 'ios') {
    installNativeWindowPull(window);
    // A page opened from far down on another one starts at its top (native_new_page_at_top.js)
    installNativeNewPageAtTop(Turbo, window);
}

// The apps' page cache (class A pages, NativeSnapshotPolicy): the rules that keep Turbo's copies honest - Hotwire iOS
// #276, every WebView's copies dropped on forms / actions / a new viewer, the age cap, clean copies (native_page_cache.js)
if (window.isNativeApp) {
    installNativePageCache(Turbo);
    // Back opens a list with the filters it was left with (native_back_address.js)
    installNativeBackAddress(Turbo.session);
    // "Saved" after a form that leads back to the screen before (native_handed_message.js). After the line above: it goes by
    // the address the shell asks for, not by the one the list was left with. On Android together with the page the form leads
    // to, which is never sent through the app (native_kept_answer.js)
    if (window.nativePlatform === 'android') {
        installNativeKeptAnswer(Turbo);
    } else {
        installNativeHandedMessage(Turbo);
    }
    // A tab left in another language loads again when it is shown (native_language.js)
    installNativeLanguage(Turbo);
    // Class B pages (Home, puzzle and player pages...): the copy shown on Back is refreshed in place (native_page_refresh.js)
    installNativePageRefresh(Turbo, window, getComponent);
    // The Me tab opens its menu again, except over work that is not saved (native_unsaved_work.js)
    installNativeUnsavedWork(window);
    // A page the server never answers ends in the shell's "Try again", not in endless loading (native_visit_limit.js)
    installNativeVisitLimit(Turbo, window);
    // The Android tab shown tells the other tabs' pages they are behind - a scanner there gives the camera back
    // (native_tab_front.js)
    installNativeTabFront(document);
    // One dim behind every window; on the iPhone the strips behind the glass bars dim with it (native_window_strips.js)
    installNativeWindowDim(document);
    // Windows to look at and forms are sheets with a handle a finger pulls down (native_sheets.js)
    installNativeSheets(Modal);
    installNativeWindowStrips(window);
}

// The apps keep one WebView per tab: publish whether this page was rendered signed in (meta `msp-native-auth`, apps
// only), so a guest page in another tab can follow a sign-in (controllers/native_auth_gate_controller.js listens for
// the `storage` event the change fires in the other WebViews)
if (window.isNativeApp) {
    document.addEventListener('turbo:load', () => {
        const state = document.querySelector('meta[name="msp-native-auth"]')?.content;

        if (!state) {
            return;
        }

        try {
            if (window.localStorage.getItem('msp-native-auth') !== state) {
                window.localStorage.setItem('msp-native-auth', state);
            }
        } catch {
            // Storage unavailable: the other tabs catch up when they are shown or refreshed
        }
    });
}

// Service Worker registration (skip in native apps)
if (!window.isNativeApp && 'serviceWorker' in navigator) {
    window.addEventListener('load', function () {
        navigator.serviceWorker.register('/service-worker.js')
            .then(function (registration) {
                // Check for updates every 60 minutes (for long-lived tabs like stopwatch)
                setInterval(function () {
                    registration.update();
                }, 60 * 60 * 1000);
            })
            .catch(function (error) {
                console.warn('SW registration failed:', error);
            });
    });
}
