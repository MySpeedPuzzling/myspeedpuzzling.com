import { Controller } from '@hotwired/stimulus';
import { sayNothingFound } from '../nothing_found.js';
import { foldSearchText, holdsLoosely } from '../search_fold.js';

/**
 * The realtime search of the A–Z directories - artists (templates/artist/directory.html.twig) and brands
 * (templates/puzzle/brands_directory.html.twig): like the puzzle page's search, the list narrows while typing. The
 * page always renders the whole list (a `?q=` view has the other entries `hidden`), so a keystroke only shows and
 * hides: an `entry` matches when its `data-search` (the name folded on the server with |search_fold; the browser
 * folds only what was typed - the controllers' SearchText::foldedContains() asks the same) holds the text, a
 * `section` (one letter) shows while one of its entries does, a `letter` link while its section does. The URL keeps
 * `?q=` (history.replaceState), so a reload or a shared link shows the same list. Without JavaScript it is a plain
 * GET form - its button is hidden only once this connects.
 */
export default class extends Controller {
    static targets = ['input', 'submit', 'entry', 'section', 'letter', 'noMatch', 'showAll', 'whileBrowsing'];

    connect() {
        if (this.hasSubmitTarget) {
            this.submitTarget.hidden = true;
        }

        this.entries = this.entryTargets.map((element) => ({ element, search: element.dataset.search ?? '' }));
        this.filter();
    }

    disconnect() {
        clearTimeout(this.urlTimer);
    }

    filter() {
        const typed = this.hasInputTarget ? this.inputTarget.value.trim() : '';
        const query = foldSearchText(typed);
        const shownSections = new Set();
        let shown = 0;

        for (const entry of this.entries) {
            const show = query === '' || holdsLoosely(entry.search, query);
            entry.element.hidden = !show;

            if (show) {
                shown += 1;
                shownSections.add(entry.element.closest('[data-directory-search-target~="section"]'));
            }
        }

        this.sectionTargets.forEach((section) => {
            section.hidden = !shownSections.has(section);
        });

        this.letterTargets.forEach((letter) => {
            const section = document.getElementById(letter.dataset.section ?? '');
            letter.hidden = section === null || section.hidden;
        });

        if (this.hasNoMatchTarget) {
            this.noMatchTarget.hidden = query === '' || shown > 0;
            sayNothingFound(this.noMatchTarget, { query: typed });
        }

        if (this.hasShowAllTarget) {
            // Nothing found has this way out as its button
            this.showAllTarget.hidden = query === '' || shown === 0;
        }

        this.whileBrowsingTargets.forEach((element) => {
            element.hidden = query !== '';
        });

        this.rememberInUrl(query === '' ? '' : typed);
    }

    // The list is filtered already: Enter only puts the phone's keyboard away
    submit(event) {
        event.preventDefault();
        this.inputTarget.blur();
    }

    // "Show all" clears the box instead of loading the page again
    showAll(event) {
        event.preventDefault();
        this.inputTarget.value = '';
        this.filter();
        this.inputTarget.focus();
    }

    rememberInUrl(query) {
        clearTimeout(this.urlTimer);
        this.urlTimer = setTimeout(() => {
            const url = new URL(window.location.href);

            if (query === '') {
                url.searchParams.delete('q');
            } else {
                url.searchParams.set('q', query);
            }

            if (url.href !== window.location.href) {
                history.replaceState(history.state, '', url.pathname + url.search + url.hash);
            }
        }, 300);
    }
}
