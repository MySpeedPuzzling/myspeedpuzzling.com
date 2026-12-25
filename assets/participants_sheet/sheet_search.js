import { escapeHtml } from './sheet_grid.js';
import { iconHtml } from './sheet_icon.js';

/**
 * The shared search field (templates/filters/_search.html.twig) in what the sheet builds. Its × empties the field and tells
 * the script as typing does (search_field_controller.js); a placeholder is a must, the × shows by it.
 *
 * @param {string} attributes of the field: its type, its name for a script, what a list under it needs
 * @param {{placeholder: string, clear: string, classes?: string}} words
 */
export function searchFieldHtml(attributes, { placeholder, clear, classes = '' }) {
    return `<div class="search-field" data-controller="search-field">
            ${iconHtml('search', 'search-field-icon')}
            <input class="form-control search-field-input${classes === '' ? '' : ` ${classes}`}" ${attributes} data-search-field-target="input" autocomplete="off" autocapitalize="off" spellcheck="false" enterkeyhint="search" placeholder="${escapeHtml(placeholder)}">
            <button type="button" class="search-field-clear" data-action="search-field#clear" aria-label="${escapeHtml(clear)}"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
        </div>`;
}
