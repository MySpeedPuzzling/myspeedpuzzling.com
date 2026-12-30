/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

const TIMEOUT_MS = 10000;
// A calendar tells the day twice (its own field and ours): one request for both
const TOGETHER_MS = 100;

/**
 * "Is it one of these?" under the day of a new event (docs/features/competitions-management/creation-wizard.md "The same event
 * twice"): once the name, the day and the country (or online) are there it asks the server and shows its answer. Asked when
 * a field is left (`change`), never while typing, and only when what is asked about differs. The newest question counts.
 *
 * Only said: slow, failed or not signed in any more = nothing is shown, and nothing here can stop, wait for or send the form.
 */
export default class extends Controller {
    static values = {
        url: String,
        draft: String,
    };

    connect() {
        this.form = this.element.closest('form');
        this.asked = null;
        this.onChange = () => this.askSoon();
        this.form?.addEventListener('change', this.onChange);

        // A draft opened again, or a page shown again after a refused save
        this.askSoon();
    }

    disconnect() {
        this.form?.removeEventListener('change', this.onChange);
        clearTimeout(this.timer);
        this.request?.abort();
    }

    askSoon() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.ask(), TOGETHER_MS);
    }

    async ask() {
        const question = this.question();

        if (question === this.asked) {
            return;
        }

        this.request?.abort();
        this.asked = question;

        if (question === null) {
            this.show('');
            return;
        }

        const request = new AbortController();
        this.request = request;
        const timeout = setTimeout(() => request.abort(), TIMEOUT_MS);
        let answer = '';
        let failed = false;

        try {
            const response = await fetch(this.urlValue + '?' + question, { credentials: 'same-origin', signal: request.signal });

            failed = !response.ok || response.redirected;
            answer = failed ? '' : await response.text();
        } catch {
            failed = true;
        } finally {
            clearTimeout(timeout);
        }

        if (this.request === request && this.asked === question) {
            this.show(answer);
            // The next change may ask the same again
            this.asked = failed ? null : question;
        }
    }

    /** What to ask about - null while something is missing */
    question() {
        const name = this.valueOf('name');
        const day = this.valueOf('dateFrom');
        const country = this.valueOf('locationCountryCode');
        const online = this.valueOf('isOnline') === '1';

        if (name === '' || day === '' || (country === '' && !online)) {
            return null;
        }

        return new URLSearchParams({
            name,
            day,
            country,
            online: online ? '1' : '0',
            location: online ? '' : this.valueOf('location'),
            draft: this.draftValue,
        }).toString();
    }

    valueOf(field) {
        const inputs = Array.from(this.form?.elements ?? []).filter((input) => input.name?.endsWith(`[${field}]`));
        const input = inputs[0]?.type === 'radio' ? inputs.find((radio) => radio.checked) : inputs[0];

        return (input?.value ?? '').trim();
    }

    show(html) {
        if (html !== '' || this.element.childElementCount > 0) {
            this.element.innerHTML = html;
        }
    }
}
