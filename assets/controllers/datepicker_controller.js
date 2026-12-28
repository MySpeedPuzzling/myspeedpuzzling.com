import { Controller } from '@hotwired/stimulus';
import { addClearButton, fitDeviceInput, isTouchFirst, keepGivenValue, labelShownInput, openOverWindow, pickerOptions, startOnOwnDay } from '../datepicker_locale.js';

// The page language's month and weekday names, loaded only on a page that needs them (English is flatpickr's own)
const L10N = {
    cs: () => import('flatpickr/dist/esm/l10n/cs.js').then((module) => module.Czech),
    de: () => import('flatpickr/dist/esm/l10n/de.js').then((module) => module.German),
    es: () => import('flatpickr/dist/esm/l10n/es.js').then((module) => module.Spanish),
    fr: () => import('flatpickr/dist/esm/l10n/fr.js').then((module) => module.French),
    ja: () => import('flatpickr/dist/esm/l10n/ja.js').then((module) => module.Japanese),
};

/*
 * Every `.date-picker` input inside the controller's element (on <body> the whole page; a modal or a Live Component's
 * part carries its own, `openOverWindow()`) gets a flatpickr with its `data-datepicker-options`. The first day of the week is the
 * visitor's and a field with `altInput` shows the day with its weekday ("Mon, 5 Oct 2026") - assets/datepicker_locale.js.
 * On a touch-first device flatpickr shows the device's own picker instead (a native input next to the hidden original,
 * written back in the form's format): the field's label opens it and it keeps the field's min and max.
 */
export default class extends Controller {
    async connect() {
        // A field set up before (the page's controller ran first, or a second run) - and the inputs flatpickr made:
        // the shown one and the device's own one carry the field's classes (.date-picker too), they are no field
        const pickers = [...this.element.querySelectorAll('.date-picker')].filter((picker) => !picker._flatpickr
            && !picker.classList.contains('flatpickr-mobile')
            && !picker.closest('.flatpickr-calendar'));
        const shownInputs = new Set([...this.element.querySelectorAll('.date-picker')]
            .map((picker) => picker._flatpickr?.altInput).filter(Boolean));

        if (pickers.length === 0) return;

        const pageLang = document.documentElement.lang;
        const [{ default: flatpickr }, l10n] = await Promise.all([
            import('flatpickr'),
            L10N[pageLang] ? L10N[pageLang]() : Promise.resolve({}),
        ]);

        await import('flatpickr/dist/flatpickr.min.css');

        const touchFirst = isTouchFirst(window);

        for (const picker of pickers) {
            if (shownInputs.has(picker) || picker._flatpickr || !picker.isConnected) continue;

            const userOptions = picker.dataset.datepickerOptions !== undefined ? JSON.parse(picker.dataset.datepickerOptions) : {};

            keepGivenValue(picker);

            // The day a new result starts with: the player's today
            const latest = startOnOwnDay(picker);

            if (latest !== null) {
                userOptions.maxDate = latest;
            }

            const instance = flatpickr(picker, pickerOptions(userOptions, {
                pageLang,
                visitorLocale: navigator.language,
                l10n,
                defaultFormat: flatpickr.formatDate,
                touchFirst,
            }));

            // The apps' in-place refresh never morphs flatpickr's own inputs away (native_page_refresh.js WIDGETS)
            instance.altInput?.classList.add('flatpickr-alt');

            if (instance.mobileInput) {
                fitDeviceInput(instance);
                labelShownInput(picker, instance.mobileInput, { retarget: true });
            } else {
                // The label points at the hidden original - the visible input gets its name
                labelShownInput(picker, instance.altInput);
                openOverWindow(instance);
                addClearButton(instance, document.body.dataset.datepickerClear);
            }
        }
    }

    // Its calendar on <body> and its listeners on the document go with the fields (a Live re-render or a closed
    // modal takes the controller's element away)
    disconnect() {
        this.element.querySelectorAll('.date-picker').forEach((picker) => {
            picker._flatpickr?.destroy();
            // flatpickr leaves its mark on the field: with it a form that comes back (form_set_aside.js) gets no new one
            delete picker._flatpickr;
        });
    }
}

