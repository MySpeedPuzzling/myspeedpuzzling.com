/**
 * "Add my result to my profile" on the compete page (docs/features/online-competitions/venue-parts.md §1 "The result
 * goes to the profile", "As built: B") - the person's own row:
 *
 * - **Get ready** (checklist, waiting): the switch, on at first. The server keeps it
 *   (`competition_participant.online_result_to_profile`; never answered counts as on - Jan, 2026-12-18 - and the
 *   server answers it as on): nothing is stored until the person taps it.
 *   A guest, or a name merely picked from the list, gets nothing on any screen (results go to a profile only for
 *   somebody taking part with their account - the welcome screen's "Sign in to keep this result" says it; until
 *   2026-12-21 the panel repeated a sentence about it on five screens).
 * - **After Done** (finished, time up, after - lent into the result window by result_panel.js): what became of the
 *   result (on the profile + its link / shown at the reveal / why not / on its way), the switch, "Was this your first
 *   try?" with Yes and No - **nothing preselected**, never assumed - and the finish photo that goes with it (the
 *   sharpest still after Done, chosen on the server) with "Remove" and "Show to others". A pair's or team's result on a
 *   teammate's profile: one sentence, nothing to change - no switch either, it decides nothing about this result (there
 *   again on Get ready of their next round).
 * - **What it reads**: `GET /api/compete/{token}/profile` (compete_api.js profile()) at mount and every POLL_MS while
 *   the result is on its way, for at most POLL_FOR_MS; answers = `POST` of the same URL, its answer drawn at once.
 * - **Another round**: whose profile the last result went to, its first try and its photo are forgotten at once, before the
 *   next read and also when that fails; the switch is the person's, it stays. A read of the round before is dropped.
 * - A burst's frame is a slice of one object: fetched once and cut by offset/length (sliceUrl, injectable).
 * - No DOM at import; the timers are injected (tests/online-profile-panel-harness.mjs).
 */

import { register } from './panels.js';

export const SCREENS = Object.freeze(['checklist', 'waiting', 'finished', 'timeup', 'after']);
export const GET_READY = Object.freeze(['checklist', 'waiting']);
export const POLL_MS = 15_000;
export const POLL_FOR_MS = 30 * 60_000;

/**
 * Whether the switch shows on: the stored answer, else on (the default)
 */
export function switchShowsOn(answer) {
    return answer?.on !== false;
}

/**
 * What the status line says: 'added' | 'hidden' | 'refused' | 'teammates' | 'off' | 'on_its_way'
 */
export function statusOf(answer) {
    const status = answer?.result?.status ?? null;

    // Whatever their own switch says: the result is on somebody else's profile
    if (status === 'teammates') {
        return 'teammates';
    }

    if (answer?.on === false) {
        return 'off';
    }

    if (status === 'added' || status === 'hidden' || status === 'refused') {
        return status;
    }

    return 'on_its_way';
}

async function defaultSliceUrl(url, offset, length) {
    if (!Number.isInteger(offset) || !Number.isInteger(length)) {
        return url;
    }

    const response = await fetch(url, { credentials: 'omit' });
    const blob = await response.blob();

    return URL.createObjectURL(blob.slice(offset, offset + length, 'image/jpeg'));
}

export function createProfilePanel({
    schedule = (fn, ms) => setTimeout(fn, ms),
    cancel = (id) => clearTimeout(id),
    now = () => Date.now(),
    sliceUrl = defaultSliceUrl,
} = {}) {
    return {
        name: 'profile',
        screens: SCREENS,
        element: null,
        context: null,
        answer: null,
        screen: null,
        timer: null,
        since: 0,
        busy: false,
        photoKey: null,
        photoSrc: null,
        // A host removed the official result (the state's `entry.noResult`): what went to the profile is taken off it
        noResult: false,
        // undefined: no state yet (the first one is no change)
        roundId: undefined,
        // How many rounds the page went through: an answer asked for before the last change is not about this one
        rounds: 0,

        mount(element, context) {
            this.element = element;
            this.context = context;
            this.answer = null;
            this.since = now();
            this.read();
        },

        update(state, { screen } = {}) {
            if (this.element === null) {
                return;
            }

            if (this.context.preview) {
                this.element.replaceChildren();

                return;
            }

            // A page that stays with a round that is over names it: the link may be at the next already
            this.named = state?.nextRound ? { roundId: state.round?.id ?? null } : undefined;
            const changed = screen !== this.screen;
            this.screen = screen ?? this.screen;
            const isAnotherRound = this.changeRound(state?.round?.id ?? null);
            const noResult = state?.entry?.noResult === true;

            if (isAnotherRound) {
                this.noResult = noResult;
                this.since = now();
                this.draw();
                this.read();

                return;
            }

            if (noResult !== this.noResult) {
                this.noResult = noResult;
                this.since = now();
                this.draw();

                // There is one again: what became of it
                if (!noResult && !GET_READY.includes(this.screen) && !this.busy) {
                    this.read();
                }
            }

            if (changed) {
                this.since = now();
                this.draw();

                if (!GET_READY.includes(this.screen) && this.timer === null && !this.busy) {
                    this.read();
                }
            }
        },

        unmount() {
            this.stop();

            if (this.element !== null) {
                this.element.replaceChildren();
            }

            this.element = null;
            this.context = null;
            this.answer = null;
            this.screen = null;
            this.noResult = false;
            this.roundId = undefined;
            this.named = undefined;
            this.rounds += 1;
            this.photoKey = null;
            this.photoSrc = null;
        },

        // ---- internals

        /** @returns {boolean} whether the page went on to another round */
        changeRound(id) {
            const before = this.roundId;
            this.roundId = id;

            if (before === undefined || before === id) {
                return false;
            }

            this.rounds += 1;
            this.photoKey = null;
            this.photoSrc = null;

            if (this.answer !== null) {
                this.answer = { ...this.answer, result: null, firstTry: null, photo: null };
            }

            return true;
        },

        async read() {
            const asked = this.rounds;
            this.busy = true;
            let answer = null;

            try {
                answer = await this.context.api.profile(null, this.named);
            } catch (e) {
                answer = null;
            }

            if (asked !== this.rounds) {
                return;
            }

            this.busy = false;

            if (this.element === null) {
                return;
            }

            if (answer?.kind === 'ok' && answer.data !== null && typeof answer.data === 'object') {
                this.answer = answer.data;
                this.draw();
            }

            this.later();
        },

        later() {
            this.stop();

            const waiting = this.answer === null || (this.answer.offered === true && !this.noResult && statusOf(this.answer) === 'on_its_way');

            if (!GET_READY.includes(this.screen) && waiting && now() - this.since < POLL_FOR_MS) {
                this.timer = schedule(() => {
                    this.timer = null;

                    if (this.element !== null) {
                        this.read();
                    }
                }, POLL_MS);
            }
        },

        stop() {
            if (this.timer !== null) {
                cancel(this.timer);
                this.timer = null;
            }
        },

        async send(body) {
            const asked = this.rounds;
            let answer = null;

            try {
                answer = await this.context.api.profile(body, this.named);
            } catch (e) {
                answer = null;
            }

            if (this.element === null) {
                return false;
            }

            if (asked !== this.rounds) {
                this.read();

                return true;
            }

            if (answer?.kind === 'ok' && answer.data !== null && typeof answer.data === 'object') {
                this.answer = answer.data;
                this.draw();
                this.later();

                return true;
            }

            this.context.notify?.(this.context.t('profile_failed'), 'warning');

            this.draw();

            return false;
        },

        draw() {
            if (this.element === null || this.answer === null || this.screen === null) {
                return;
            }

            const { t } = this.context;
            const box = document.createElement('div');
            box.className = 'compete-profile';

            // A guest (or a name merely picked from the list): nothing here (2026-12-21) - the same 18 words in a card on
            // every screen, the moment of finishing too, said nothing new: the welcome screen's "Sign in to keep this
            // result on your profile" already says it
            if (this.answer.offered !== true) {
                this.element.replaceChildren();

                return;
            }

            const afterDone = !GET_READY.includes(this.screen);

            if (afterDone) {
                box.append(this.status());
            }

            const isTeammates = afterDone && !this.noResult && statusOf(this.answer) === 'teammates';

            if (!isTeammates) {
                box.append(this.switchRow());
            }

            // No result: nothing to say of a first try or a photo of it; on a teammate's profile: theirs to say
            if (afterDone && this.answer.on !== false && !this.noResult && !isTeammates) {
                box.append(this.firstTry());
                const photo = this.photo();

                if (photo !== null) {
                    box.append(photo);
                }
            }

            this.element.replaceChildren(box);
        },

        status() {
            const { t } = this.context;
            const line = document.createElement('p');
            line.className = 'compete-profile__status';
            line.setAttribute('role', 'status');
            const answered = statusOf(this.answer);
            // "Once it is official" - not "on your profile" with a link to what is no longer there
            const status = this.noResult && answered !== 'off' ? 'on_its_way' : answered;
            line.dataset.status = status;
            const words = {
                added: t('profile_status_added'),
                hidden: t('profile_status_hidden'),
                refused: t('profile_status_refused'),
                teammates: t('profile_status_teammates'),
                off: t('profile_status_off'),
                on_its_way: t('profile_status_on_its_way'),
            };
            line.textContent = words[status];

            if (status === 'hidden' && Number.isFinite(this.answer.result?.showsAtMs)) {
                line.textContent = t('profile_status_hidden_at').replace('%moment%', new Date(this.answer.result.showsAtMs).toLocaleString());
            }

            if (status === 'added' && typeof this.answer.result?.url === 'string') {
                const link = document.createElement('a');
                link.className = 'compete-profile__link';
                link.href = this.answer.result.url;
                link.setAttribute('data-turbo', 'false');
                link.textContent = t('profile_open');
                line.append(' ', link);
            }

            return line;
        },

        switchRow() {
            const { t } = this.context;
            const row = document.createElement('div');
            row.className = 'form-check form-switch compete-profile__switch';
            const input = document.createElement('input');
            input.type = 'checkbox';
            input.className = 'form-check-input';
            input.id = 'compete-profile-switch';
            input.setAttribute('role', 'switch');
            input.checked = switchShowsOn(this.answer);
            input.addEventListener('change', async () => {
                input.disabled = true;
                const sent = await this.send({ on: input.checked });

                if (!sent) {
                    input.checked = !input.checked;
                }

                input.disabled = false;
            });
            const label = document.createElement('label');
            label.className = 'form-check-label fw-semibold';
            label.htmlFor = input.id;
            label.textContent = t('profile_switch');
            const help = document.createElement('div');
            help.className = 'form-text';
            help.textContent = t('profile_switch_help');
            row.append(input, label, help);

            return row;
        },

        firstTry() {
            const { t } = this.context;
            const row = document.createElement('div');
            row.className = 'compete-profile__first-try';
            const question = document.createElement('span');
            question.textContent = t('profile_first_try');
            row.append(question);

            for (const [value, word] of [[true, t('profile_yes')], [false, t('profile_no')]]) {
                const button = document.createElement('button');
                button.type = 'button';
                const chosen = this.answer.firstTry === value;
                button.className = `btn btn-sm ${chosen ? 'btn-primary' : 'btn-outline-primary'}`;
                button.setAttribute('aria-pressed', chosen ? 'true' : 'false');
                button.textContent = word;
                button.addEventListener('click', () => {
                    button.disabled = true;
                    this.send({ firstTry: value });
                });
                row.append(button);
            }

            return row;
        },

        photo() {
            const photo = this.answer.photo;

            if (photo === null || typeof photo !== 'object' || typeof photo.url !== 'string' || photo.kept !== true) {
                return null;
            }

            const { t } = this.context;
            const figure = document.createElement('div');
            figure.className = 'compete-profile__photo';
            const image = document.createElement('img');
            image.className = 'compete-profile__image';
            image.alt = t('profile_photo');
            const key = `${photo.url.split('?')[0]}#${photo.offset}`;

            if (key === this.photoKey && this.photoSrc !== null) {
                image.src = this.photoSrc;
            } else {
                this.photoKey = key;
                this.photoSrc = null;
                Promise.resolve(sliceUrl(photo.url, photo.offset, photo.length)).then((src) => {
                    if (this.photoKey === key) {
                        this.photoSrc = src;
                        image.src = src;
                    }
                }).catch(() => {});
            }

            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'btn btn-sm btn-outline-danger compete-profile__remove';
            remove.textContent = t('profile_photo_remove');
            remove.addEventListener('click', () => {
                remove.disabled = true;
                this.send({ keepPhoto: false });
            });

            const share = document.createElement('div');
            share.className = 'form-check form-switch';
            const input = document.createElement('input');
            input.type = 'checkbox';
            input.className = 'form-check-input';
            input.id = 'compete-profile-photo-public';
            input.setAttribute('role', 'switch');
            input.checked = photo.public === true;
            input.addEventListener('change', () => {
                input.disabled = true;
                this.send({ photoPublic: input.checked });
            });
            const label = document.createElement('label');
            label.className = 'form-check-label';
            label.htmlFor = input.id;
            label.textContent = t('profile_photo_public');
            share.append(input, label);

            figure.append(image, remove, share);

            return figure;
        },
    };
}

export default register(createProfilePanel());
