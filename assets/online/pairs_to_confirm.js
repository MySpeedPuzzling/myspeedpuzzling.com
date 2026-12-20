/**
 * "3 pairs or teams to confirm" on the control room and the Round Stopwatch (templates/online_rounds/
 * _pairs_to_confirm.html.twig, venue-parts.md §9): the count of the last answer of `online_live` (`partnersToConfirm`, only for
 * a pair or team round). Without an answer the line stays as it is.
 */
import { chooseTranslation } from '../translation_choice.js';

export function paintPairsToConfirm(root, live) {
    const line = root?.querySelector?.('[data-online-pairs-to-confirm]') ?? null;

    if (line === null || !Number.isFinite(live?.partnersToConfirm)) {
        return;
    }

    const count = live.partnersToConfirm;

    if (count > 0) {
        const { message, locale } = JSON.parse(line.dataset.onlinePairsToConfirm);
        const text = (chooseTranslation(message, count, locale) ?? String(count)).replaceAll('%count%', String(count));
        const link = line.querySelector('a');

        // Read out when it changes, not with every answer
        if (link.textContent !== text) {
            link.textContent = text;
        }
    }

    line.hidden = count === 0;
}
