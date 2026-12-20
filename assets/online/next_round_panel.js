/**
 * "Next: Pairs - today at 15:30 [Get ready for Pairs]" on the page of a round that is over (docs/features/
 * online-competitions/README.md §5.4 "After a round"): the page stays with that round - the result, the live results, the
 * lounge, the time-lapse - until this button, or until it is time to get ready (OnlineAccess::roundToStayOn()).
 *
 * - **What it shows** is the state's `nextRound` (`{id, name, startsAtMs, staysUntilMs}`, only there while the page stays), its
 *   start in this device's own time - `startsAtMs` null: its day or time is not set yet, and nothing is made up.
 * - **The state may not say it yet**: "End now" reaches the page as a clock push alone, and the heartbeat goes on naming
 *   the same round. So a state read before the end is asked for again once, within a few seconds (spread - a whole round
 *   ends at one moment), and again every ASK_AGAIN_MS while that fails. Only in an event with more rounds than one.
 * - **The button**: `POST …/next-round {roundId}`, then the state - the server's word moves the page, so a reload and the
 *   same link elsewhere open the next round too. Not in an organiser's preview (it sends nothing).
 * - No DOM at import; the timers are injected (tests/online-after-round-harness.mjs).
 */

import { register } from './panels.js';
import { deriveView, roundTopicCount } from './round_state.js';

export const SCREENS = Object.freeze(['after', 'timeup', 'not_entered']);
export const ASK_AFTER_MS = 1000;
export const ASK_SPREAD_MS = 3000;
export const ASK_AGAIN_MS = 10_000;

/**
 * The round on the page is over, and the state held is from before: what comes next is not in it
 */
export function isFromBeforeTheEnd(state, serverNowMs) {
    const { endedAtMs } = deriveView(state, serverNowMs);

    return endedAtMs !== null
        && roundTopicCount(state) > 1
        && state?.nextRound === undefined
        && state?.round?.heldForEnd !== true
        && Number.isFinite(state?.asOfMs)
        && state.asOfMs < endedAtMs;
}

/**
 * The page's language, English as the site writes it: day first, 24 hours (EventsPageDates::dateLocale())
 */
export function dateLocale(lang) {
    return lang === 'en' ? 'en-GB' : (lang || undefined);
}

/**
 * When the next round starts, in this device's time: {day: 'today'|'other'|'soon'|'unknown', date, time}
 */
export function startsWhen(startsAtMs, nowMs, locale = undefined) {
    if (startsAtMs === null) {
        return { day: 'unknown', date: '', time: '' };
    }

    if (!Number.isFinite(startsAtMs) || startsAtMs <= nowMs) {
        return { day: 'soon', date: '', time: '' };
    }

    const at = new Date(startsAtMs);
    const now = new Date(nowMs);
    const today = at.getFullYear() === now.getFullYear() && at.getMonth() === now.getMonth() && at.getDate() === now.getDate();

    return {
        day: today ? 'today' : 'other',
        date: new Intl.DateTimeFormat(locale, { weekday: 'long', day: 'numeric', month: 'long' }).format(at),
        time: new Intl.DateTimeFormat(locale, { hour: 'numeric', minute: '2-digit' }).format(at),
    };
}

export function createNextRoundPanel({
    timers = { set: (task, ms) => setTimeout(task, ms), clear: (timer) => clearTimeout(timer) },
    random = Math.random,
} = {}) {
    let element = null;
    let context = null;
    let state = null;
    let shown = null;
    let timer = null;
    let busy = false;

    const ask = (delayMs) => {
        if (timer !== null) {
            return;
        }

        timer = timers.set(async () => {
            timer = null;

            if (element === null || !isFromBeforeTheEnd(state, context.clock.serverNow())) {
                return;
            }

            // Armed before the request: one that never comes back is asked again
            ask(ASK_AGAIN_MS + random() * ASK_SPREAD_MS);
            await context.refresh();
        }, delayMs);
    };

    const goOn = async (button, roundId) => {
        if (busy) {
            return;
        }

        busy = true;
        button.disabled = true;
        const from = state?.round?.id;
        let answer = null;

        try {
            answer = await context.api.nextRound({ roundId });
        } catch (e) {
            answer = null;
        }

        if (answer?.kind === 'ok') {
            // Their own word: the page goes on at once, whatever is open on it
            await context?.goOn();

            // A read that was under way before the tap answers the round before
            if (element !== null && state?.round?.id === from) {
                await context.refresh();
            }
        }

        busy = false;

        if (element === null) {
            return;
        }

        button.disabled = false;

        if (answer?.kind !== 'ok') {
            context.notify(context.t('next_round_failed'), 'warning');
        }
    };

    const draw = () => {
        const next = state?.nextRound ?? null;

        if (next === null || typeof next.name !== 'string') {
            shown = null;
            element.replaceChildren();

            return;
        }

        const when = startsWhen(next.startsAtMs, context.clock.serverNow(), dateLocale(element.ownerDocument.documentElement?.lang));
        const line = {
            today: () => context.t('next_round_today', { time: when.time }),
            other: () => context.t('next_round_day', { date: when.date, time: when.time }),
            soon: () => context.t('next_round_soon'),
            unknown: () => context.t('next_round_unknown'),
        }[when.day]();
        const key = JSON.stringify([next.id, next.name, line]);

        if (key === shown) {
            return;
        }

        shown = key;
        const doc = element.ownerDocument;
        const card = doc.createElement('section');
        card.className = 'compete-next-round';
        const words = doc.createElement('div');
        const title = doc.createElement('h2');
        title.className = 'compete-next-round__title';
        title.textContent = context.t('next_round_title', { round: next.name });
        const start = doc.createElement('p');
        start.className = 'compete-next-round__start';
        start.textContent = line;
        const help = doc.createElement('p');
        help.className = 'compete-next-round__help';
        help.textContent = context.t('next_round_help');
        words.append(title, start, help);
        card.append(words);

        if (!context.preview) {
            const button = doc.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-primary compete-next-round__go';
            button.textContent = context.t('next_round_button', { round: next.name });
            button.addEventListener('click', () => goOn(button, next.id));
            card.append(button);
        }

        element.replaceChildren(card);
    };

    return {
        name: 'next_round',
        screens: [...SCREENS],

        mount(mountElement, panelContext) {
            element = mountElement;
            context = panelContext;
        },

        update(next) {
            state = next ?? null;
            draw();

            if (isFromBeforeTheEnd(state, context.clock.serverNow())) {
                ask(ASK_AFTER_MS + random() * ASK_SPREAD_MS);
            }
        },

        unmount() {
            // The page goes on - by the button or by itself, wherever it was scrolled to: the next round starts at its top
            if (shown !== null) {
                element?.ownerDocument.defaultView?.scrollTo({ top: 0, behavior: 'instant' });
            }

            timers.clear(timer);
            timer = null;
            element?.replaceChildren();
            element = null;
            context = null;
            state = null;
            shown = null;
            busy = false;
        },
    };
}

export default register(createNextRoundPanel());
