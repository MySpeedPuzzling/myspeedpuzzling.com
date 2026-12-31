/**
 * Results of the call's measuring page on their way to our server (`/admin/call/result`): each stays on the phone until
 * the server says it has it - over a lost connection, a reload and the next run. No DOM; run under node by
 * tests/online-call-measurement-harness.mjs.
 */
const UNSAVED = 'msp-call-measurement-unsaved';

export class ResultOutbox {
    /**
     * @param {{storage: Storage, api: {ask: function(object): Promise<object>}, onChange: function({waiting: number, saved: number, error: ?string}): void}} options
     */
    constructor({ storage, api, onChange }) {
        this.storage = storage;
        this.api = api;
        this.onChange = onChange;
        this.sending = Promise.resolve();
    }

    /** Runs not saved yet: run id → result (resultToSave()) */
    waiting() {
        try {
            return JSON.parse(this.storage.getItem(UNSAVED) ?? '{}') ?? {};
        } catch (e) {
            // Nothing usable
            return {};
        }
    }

    /** What was not typed this time leaves what waits already */
    put(result) {
        const before = this.waiting();
        const typed = Object.fromEntries(Object.entries(result).filter(([, value]) => value !== null));
        this.storage.setItem(UNSAVED, JSON.stringify({ ...before, [result.runId]: { ...before[result.runId], ...typed } }));
    }

    /** One after another: a result sent again must not be overtaken by its earlier self */
    send() {
        this.sending = this.sending.then(() => this.sendAll());

        return this.sending;
    }

    async sendAll() {
        const all = Object.entries(this.waiting());
        let saved = 0;
        let error = null;

        for (const [runId, result] of all) {
            try {
                const answer = await this.api.ask(result);

                if (answer?.saved !== true) {
                    throw new Error('The server did not say that it has it');
                }

                saved += 1;
                this.drop(runId, result);
            } catch (e) {
                error = e?.message ?? String(e);
            }
        }

        if (all.length > 0) {
            this.onChange({ waiting: Object.keys(this.waiting()).length, saved, error });
        }
    }

    /** Something typed while it was being sent waits for the next time */
    drop(runId, sent) {
        const now = this.waiting();

        if (JSON.stringify(now[runId]) === JSON.stringify(sent)) {
            delete now[runId];
            this.storage.setItem(UNSAVED, JSON.stringify(now));
        }
    }
}
