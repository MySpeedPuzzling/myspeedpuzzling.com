/**
 * The choice of a division on the league's page (templates/league/_divisions.html.twig) says what the chosen radio of the table
 * part says: the switch, or the button, the tick in its list and the arrows. The server prints the part for the table the page
 * opens with; after a choice, a live update or another part of the league it is brought up to date here.
 *
 * Every attribute is written again, also when it does not change: the live update compares two copies of the part as text, and
 * both come out of here alike (standing_live_controller.js).
 */

const tabsOf = (container) => [...container.querySelectorAll('[data-league-tab-input]')];

/** The radio of the table before (-1) or after (1) the open one, undefined where there is none */
export function tableOfStep(container, step) {
    const tabs = tabsOf(container);

    return tabs[tabs.findIndex((tab) => tab.checked) + step];
}

export function listIsOpen(container) {
    return container.querySelector('.lg-choice-row [data-bs-toggle="dropdown"][aria-expanded="true"]') !== null;
}

/** What a closed list leaves behind (Popper's place): the live update compares the part as text */
function tidyLists(container) {
    if (!listIsOpen(container)) {
        container.querySelectorAll('.lg-choice-row .dropdown-menu').forEach((list) => list.removeAttribute('style'));
    }
}

export function followDivision(container) {
    tidyLists(container);
    const part = container.querySelector('[data-league-choices]');
    const chosen = tabsOf(container).find((tab) => tab.checked);

    if (part === null || chosen === undefined) {
        return;
    }

    const links = [...part.querySelectorAll('[data-league-choice]')];
    const at = links.findIndex((link) => link.dataset.leagueChoice === chosen.value);

    if (at === -1) {
        return;
    }

    showChosen(part, links, at);
    const line = part.querySelector('[data-league-choice-line]');

    if (line !== null) {
        line.textContent = links[at].dataset.leagueChoiceSays;
    }
}

/** The switch, or the button, the tick in its list and the arrows say that the link at this place is the chosen one */
export function showChosen(part, links, at) {
    links.forEach((link, index) => {
        link.removeAttribute('aria-current');

        if (index === at) {
            link.setAttribute('aria-current', 'page');
        }

        const place = link.querySelector('.action-list-icon');

        if (place !== null) {
            place.innerHTML = index === at ? '<i class="bi bi-check-lg" aria-hidden="true"></i>' : '';
        }
    });

    const button = part.querySelector('.lg-choice-button');

    if (button === null) {
        return;
    }

    button.querySelector('b').textContent = links[at].querySelector('.action-list-words').textContent;

    part.querySelectorAll('.lg-choice-step').forEach((arrow) => {
        const next = links[at + Number(arrow.dataset.leagueChoiceStep ?? arrow.dataset.leaguePartStep)];
        arrow.setAttribute('href', (next ?? links[at]).getAttribute('href'));
        arrow.setAttribute('aria-disabled', next === undefined ? 'true' : 'false');
        arrow.classList.toggle('disabled', next === undefined);
    });
}
