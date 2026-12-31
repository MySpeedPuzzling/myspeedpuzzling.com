import { Controller } from '@hotwired/stimulus';
import { playerFace } from '../player_face.js';
import { showWaitingRows } from '../waiting_rows.js';

export default class extends Controller {
    static values = {
        url: String,
        // The town after the code in the list, and the face as everywhere; an online event's pages say false
        town: { type: Boolean, default: true },
    };

    initialize() {
        this._onPreConnect = this._onPreConnect.bind(this);
    }

    connect() {
        this.element.addEventListener('autocomplete:pre-connect', this._onPreConnect);
    }

    disconnect() {
        this.element.removeEventListener('autocomplete:pre-connect', this._onPreConnect);
    }

    _onPreConnect(event) {
        const url = this.urlValue;
        const showsTown = this.townValue;

        // Everything in `text` comes escaped from the server
        const row = (item) => {
            const line = document.createElement('div');
            line.innerHTML = item.text;
            const words = line.querySelector('[data-player-words]');

            if (showsTown && item.face && words) {
                words.parentElement.replaceChildren(playerFace(item.face, 'copuzzler-avatar--line'), words);
            }

            return line;
        };

        event.detail.options.shouldLoad = (query) => query.length >= 2;

        event.detail.options.score = () => () => 1;

        event.detail.options.render = {
            ...event.detail.options.render,
            // The town comes escaped too; the chosen person's chip keeps name and code only
            option: (item) => {
                const option = row(item);

                if (showsTown && item.town) {
                    // Among the name's words: on a narrow phone it goes under the name
                    option.querySelector('[data-player-words]')?.insertAdjacentHTML('beforeend', `&ensp;<small class="text-muted d-inline-block">${item.town}</small>`);
                }

                return option;
            },
            item: (item) => row(item),
        };

        event.detail.options.load = function (query, callback) {
            fetch(`${url}?query=${encodeURIComponent(query)}`)
                .then(response => response.json())
                .then(data => callback(data))
                .catch(() => callback());
        };

        showWaitingRows(event.detail.options, { kind: 'person' });
    }
}
