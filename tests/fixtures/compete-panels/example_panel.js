// A test-only panel of the compete page's seam (assets/online/panels.js, venue-parts.md §0) - never in assets/, so never
// on a page. It is what a part's assets/online/<name>_panel.js looks like: it registers itself when imported, writes
// its element only, and asks for its own texts (_example_texts.html.twig beside it) and one of the page's (`go`).
// Used by tests/online-panels-harness.mjs (it runs) and tests/CompeteTextsTest.php (its texts are checked).

import { register } from '../../../assets/online/panels.js';

export default register({
    name: 'example',
    screens: ['waiting', 'countdown'],
    element: null,
    context: null,

    mount(element, context) {
        this.element = element;
        this.context = context;
    },

    update(state, { screen }) {
        const { t, tc } = this.context;
        const lines = [t('example_waiting'), tc('example_minutes', state?.round?.minutesLimit ?? 0)];

        if (screen === 'countdown') {
            lines.push(t('go'));
        }

        this.element.textContent = lines.join(' · ');
    },

    unmount() {
        this.element.textContent = '';
        this.element = null;
        this.context = null;
    },
});
