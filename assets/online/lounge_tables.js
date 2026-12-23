/**
 * The lounge's tables (docs/features/online-competitions/venue-parts.md §4 "Tables", "As built: F3") - a part of the
 * lounge panel (lounge_panel.js): the open tables of the venue answer, "Open a table" (name ≤ 40, Knock first), Join /
 * Knock / Leave, the knocks at one's own table (Let in / Not now), the table's own chat and microphone.
 *
 * **The server decides** who sits where (`lounge.tables`, `me.table` - LoungeVenue::tableOf()); this part only shows it
 * and asks. The video goes to a table only on the person's own tap (Join, Open, "Sit down" after a knock was answered),
 * never by itself: `videoTable()` is the table the page's video is at, null = the hall. A refused table key
 * (`not_at_table`) ends it: back to the hall (`refused()`).
 *
 * Names: a person only from `people` (personName()), a table's name is its opener's text - always textContent. Nothing
 * is stored on the device.
 */
import { PacedReader } from './paced_reader.js';

export const TABLE_CHAT_SIGNAL = 'online.table';
export const NAME_MAX = 40;
export const CHAT_MAX = 500;

/**
 * What the tables part shows, from a venue answer: `tables` (by number, each `{id, number, name, knock, seats, knocks,
 * hosts, closesAtMs, countdownFromMs, mine}`), `own` (me.table or null), `openable`, `maxSeats`, `maxTables`
 */
export function tablesView(answer) {
    const lounge = answer?.lounge ?? null;
    const own = answer?.me?.table ?? null;
    const tables = (Array.isArray(lounge?.tables) ? lounge.tables : [])
        .filter((table) => typeof table?.id === 'string')
        .map((table) => ({
            id: table.id,
            number: Number.isInteger(table.number) ? table.number : 0,
            name: typeof table.name === 'string' && table.name !== '' ? table.name : null,
            knock: table.knock === true,
            seats: Array.isArray(table.seats) ? table.seats : [],
            knocks: Array.isArray(table.knocks) ? table.knocks : [],
            hosts: Number.isInteger(table.hosts) ? table.hosts : 0,
            closesAtMs: Number.isFinite(table.closesAtMs) ? table.closesAtMs : null,
            countdownFromMs: Number.isFinite(table.countdownFromMs) ? table.countdownFromMs : null,
            mine: own !== null && own.id === table.id ? own.status : null,
        }));

    return {
        tables,
        own: own !== null && typeof own?.id === 'string' ? own : null,
        openable: lounge?.tablesOpenable === true,
        maxSeats: Number.isInteger(lounge?.maxSeats) ? lounge.maxSeats : 8,
        maxTables: Number.isInteger(lounge?.maxTables) ? lounge.maxTables : 25,
    };
}

/**
 * The cameras of the table the lounge may draw: those of the room (`available`, the runtime's loungeCameras() - the
 * session already filtered by `me.table.cameras`) the server lists for this viewer at their table, and the hosts
 */
export function tableSources(answer, available, personOf = () => null) {
    const cameras = new Set(Array.isArray(answer?.me?.table?.cameras) ? answer.me.table.cameras : []);

    if (!Array.isArray(available)) {
        return [];
    }

    return available.flatMap((entry) => {
        if (entry.kind === 'moderator') {
            return [{ kind: 'host', id: entry.identity, identity: entry.identity, round: null, name: entry.name ?? '', country: null, avatar: null, speaking: false }];
        }

        if (entry.kind !== 'participant' || !cameras.has(entry.identity) || typeof entry.id !== 'string') {
            return [];
        }

        let person = null;

        try {
            person = personOf(entry.id.toLowerCase()) ?? null;
        } catch (e) {
            // Named as the room's entry is
        }

        return [{
            kind: 'participant',
            id: entry.id.toLowerCase(),
            identity: entry.identity,
            round: null,
            name: entry.name || person?.name || '',
            country: entry.country ?? person?.country ?? null,
            avatar: entry.avatar ?? person?.avatar ?? null,
            speaking: false,
        }];
    });
}

/**
 * Seconds left of a table's countdown (null: none stands yet)
 */
export function countdownSeconds(table, serverNowMs) {
    if (table?.countdownFromMs === null || table?.closesAtMs === null || !Number.isFinite(serverNowMs) || serverNowMs < table.countdownFromMs) {
        return null;
    }

    return Math.max(0, Math.ceil((table.closesAtMs - serverNowMs) / 1000));
}

/**
 * @param {object} options
 * @param {Document} options.doc
 * @param {function(string, object=): string} options.t
 * @param {object} options.api                    compete_api.js: loungeTable(), lounge({table}), loungeSend({tableId})
 * @param {function(string): (string|null)} options.personName
 * @param {function({atOnce?: boolean}=): void} options.changed  the lounge reads the venue again and redraws -
 *                                                `atOnce`: the server took this page's own act (PacedReader readAtOnce())
 * @param {function(): number} [options.serverNow]
 * @param {function(): string} [options.newId]   uuid v7 of a new table / line
 * @param {object} [options.readerOptions]
 * @param {function(): boolean} [options.streamLive]
 */
export function createLoungeTables({
    doc,
    t,
    api,
    personName,
    changed,
    serverNow = () => Date.now(),
    newId,
    readerOptions = {},
    streamLive = () => false,
    timers = { set: (task, ms) => setTimeout(task, ms), clear: (timer) => clearTimeout(timer) },
}) {
    let view = tablesView(null);
    // The table the person tapped to sit at (Join, Open, Sit down) - the video goes there only then
    let tapped = null;
    // Whether a venue answer has listed the person sitting at `tapped` since the tap
    let tappedSeen = false;
    let busy = false;
    let said = '';
    let micOn = false;
    let chatTable = null;
    let lines = new Map();
    let last = null;
    let reader = null;
    let videoDown = false;
    // A host in the table's room (the video knows it before the venue read does)
    let moderatorHere = false;
    // The video is on its way to the table (its room not joined yet): "Moving to Table 2"
    let moving = false;
    // The browser refused the microphone: the table's button never looks on (the lounge's line says it, with Try again)
    let micRefused = false;
    // The countdown's second ticks (only while one stands)
    let tick = null;

    const make = (tag, className, text = null) => {
        const node = doc.createElement(tag);
        node.className = className;

        if (text !== null) {
            node.textContent = text;
        }

        return node;
    };

    const refusalText = (reason) => {
        switch (reason) {
            case 'table_full': return t('lounge_table_refused_full');
            case 'table_gone': return t('lounge_table_refused_gone');
            case 'too_many_tables': return t('lounge_table_refused_too_many', { max: view.maxTables });
            case 'round_soon': return t('lounge_table_refused_round_soon');
            case 'not_at_table': return t('lounge_table_refused_not_at_table');
            case 'knock_gone': return t('lounge_table_refused_knock_gone');
            case 'empty': return t('lounge_table_refused_empty');
            case 'too_long': return t('lounge_table_refused_too_long', { max: NAME_MAX });
            case 'still_solving': return t('lounge_refused_still_solving');
            case 'closed': return t('lounge_refused_closed');
            case 'taken_out': return t('lounge_refused_taken_out');
            case 'too_soon': return t('lounge_refused_too_soon');
            case 'chat_closed': return t('lounge_refused_chat_closed');
            default: return t('lounge_refused');
        }
    };

    const tableTitle = (table) => (table.name === null
        ? t('lounge_table_number', { number: table.number })
        : t('lounge_table_named', { number: table.number, name: table.name }));

    // ---- the elements
    const section = make('section', 'compete-lounge__tables');
    section.setAttribute('aria-label', t('lounge_tables_title'));
    const heading = make('h3', 'compete-lounge__tables-title', t('lounge_tables_title'));
    const line = make('p', 'small mb-1 compete-lounge__tables-line');
    line.setAttribute('role', 'status');

    // One's own table: where they are, the knocks, the microphone, Leave, the chat
    const own = make('div', 'compete-lounge__own-table');
    const ownTitle = make('p', 'compete-lounge__own-title mb-1');
    const ownNote = make('p', 'small mb-1 compete-lounge__own-note');
    ownNote.setAttribute('role', 'status');
    const knocks = make('ul', 'list-unstyled compete-lounge__knocks');
    const ownButtons = make('div', 'compete-lounge__own-buttons');
    const sitDown = make('button', 'btn btn-primary btn-sm compete-lounge__sit', t('lounge_table_sit_down'));
    sitDown.type = 'button';
    sitDown.addEventListener('click', () => {
        tapped = view.own?.id ?? null;
        tappedSeen = false;
        changed();
    });
    const mic = make('button', 'btn btn-outline-primary btn-sm compete-lounge__table-mic');
    mic.type = 'button';
    mic.addEventListener('click', () => {
        micOn = !micOn;
        changed();
    });
    const leave = make('button', 'btn btn-outline-secondary btn-sm compete-lounge__leave', t('lounge_table_leave'));
    leave.type = 'button';
    leave.addEventListener('click', () => act({ action: 'leave' }));
    ownButtons.append(sitDown, mic, leave);
    const chat = make('div', 'compete-lounge__table-chat');
    const chatList = make('ol', 'list-unstyled compete-lounge__table-lines');
    chatList.setAttribute('aria-live', 'polite');
    const chatForm = make('form', 'compete-lounge__table-form');
    const chatLabel = make('label', 'visually-hidden', t('lounge_table_chat_label'));
    chatLabel.htmlFor = 'compete-lounge-table-text';
    const chatText = make('input', 'form-control form-control-sm');
    chatText.id = 'compete-lounge-table-text';
    chatText.type = 'text';
    chatText.maxLength = CHAT_MAX;
    chatText.autocomplete = 'off';
    const chatSend = make('button', 'btn btn-primary btn-sm', t('lounge_send'));
    chatSend.type = 'submit';
    chatForm.append(chatLabel, chatText, chatSend);
    chatForm.addEventListener('submit', (event) => {
        event.preventDefault();
        sendLine();
    });
    chat.append(chatList, chatForm);
    own.append(ownTitle, ownNote, knocks, ownButtons, chat);

    // The list of tables
    const list = make('ul', 'list-unstyled compete-lounge__table-list');
    const empty = make('p', 'small mb-1 compete-lounge__tables-empty', t('lounge_tables_empty'));

    // "Open a table"
    const openToggle = make('button', 'btn btn-outline-primary btn-sm compete-lounge__table-open', t('lounge_table_open'));
    openToggle.type = 'button';
    const openForm = make('form', 'compete-lounge__table-new');
    openForm.hidden = true;
    const nameLabel = make('label', 'form-label small mb-1', t('lounge_table_name_label'));
    nameLabel.htmlFor = 'compete-lounge-table-name';
    const nameInput = make('input', 'form-control form-control-sm');
    nameInput.id = 'compete-lounge-table-name';
    nameInput.type = 'text';
    nameInput.maxLength = NAME_MAX;
    nameInput.autocomplete = 'off';
    nameInput.placeholder = t('lounge_table_name_placeholder');
    const knockWrap = make('div', 'form-check small mt-1');
    const knockBox = make('input', 'form-check-input');
    knockBox.type = 'checkbox';
    knockBox.id = 'compete-lounge-table-knock';
    const knockLabel = make('label', 'form-check-label', t('lounge_table_knock_label'));
    knockLabel.htmlFor = 'compete-lounge-table-knock';
    knockWrap.append(knockBox, knockLabel);
    const create = make('button', 'btn btn-primary btn-sm mt-1', t('lounge_table_create'));
    create.type = 'submit';
    openForm.append(nameLabel, nameInput, knockWrap, create);
    openToggle.addEventListener('click', () => {
        openForm.hidden = !openForm.hidden;

        if (!openForm.hidden) {
            nameInput.focus?.();
        }

        draw();
    });
    openForm.addEventListener('submit', (event) => {
        event.preventDefault();
        const tableId = newId();
        act({ action: 'open', tableId, name: nameInput.value, knock: knockBox.checked === true }, () => {
            tapped = tableId;
            tappedSeen = false;
            nameInput.value = '';
            knockBox.checked = false;
            openForm.hidden = true;
        });
    });

    section.append(heading, line, own, list, empty, openToggle, openForm);

    // ---- writes
    const act = async (body, onDone = () => {}) => {
        if (busy) {
            return;
        }

        busy = true;
        said = '';
        draw();
        let read = null;

        try {
            read = await api.loungeTable(body);
        } catch (e) {
            read = null;
        }

        busy = false;
        const data = read?.kind === 'ok' ? read.data : null;

        if (data === null) {
            said = t('lounge_offline');
        } else if (data.done === false) {
            said = refusalText(data.refused);
        } else {
            onDone(data);
        }

        if (body.action === 'leave') {
            tapped = null;
            tappedSeen = false;
            micOn = false;
        }

        // The server took this page's own act: its answer changed - read now, not after the signal's spread (a "Let in"
        // left the knock on the page for up to 5 s, and a second tap on it was refused - walk of 2026-12-20)
        changed({ atOnce: data !== null && data.done !== false });
    };

    const join = (table) => act({ action: 'join', tableId: table.id }, (data) => {
        // Sat down at once (no knock): the person tapped - the video goes there
        if (data.status === 'sitting') {
            tapped = table.id;
            tappedSeen = false;
        }
    });

    // ---- the table's chat
    const takeChat = (read) => {
        if (read === null || typeof read !== 'object' || !Array.isArray(read.messages)) {
            return;
        }

        for (const message of read.messages) {
            if (typeof message?.id === 'string') {
                lines.set(message.id, message);
            }
        }

        for (const id of Array.isArray(read.deleted) ? read.deleted : []) {
            lines.delete(id);
        }

        if (Number.isInteger(read.last)) {
            last = Math.max(last ?? 0, read.last);
        }

        drawChat();
    };

    const sendLine = async () => {
        const text = chatText.value.trim();
        const tableId = view.own?.status === 'sitting' ? view.own.id : null;

        if (text === '' || tableId === null || busy) {
            return;
        }

        busy = true;
        let read = null;

        try {
            read = await api.loungeSend({ id: newId(), text, tableId });
        } catch (e) {
            read = null;
        }

        busy = false;
        const data = read?.kind === 'ok' ? read.data : null;

        if (data === null) {
            said = t('lounge_offline');
        } else if (data.done === false) {
            said = refusalText(data.refused);
        } else {
            said = '';
            chatText.value = '';
            reader?.signal();
        }

        draw();
    };

    const syncChat = () => {
        const sitting = view.own?.status === 'sitting' ? view.own.id : null;

        if (sitting === chatTable) {
            return;
        }

        reader?.stop();
        reader = null;
        chatTable = sitting;
        lines = new Map();
        last = null;
        drawChat();

        if (sitting === null) {
            return;
        }

        reader = new PacedReader({
            load: async () => {
                const read = await api.lounge({ after: last, table: sitting });

                return read?.kind === 'ok' ? read.data : null;
            },
            onAnswer: (read) => takeChat(read),
            streamLive,
            ...readerOptions,
        });
        reader.start();
    };

    const drawChat = () => {
        const items = [...lines.values()]
            .sort((a, b) => (a.seq ?? 0) - (b.seq ?? 0))
            .map((message) => {
                const item = make('li', 'compete-lounge__table-msg small');
                const who = make('strong', 'me-1', message.host === true ? t('lounge_host') : (personName(String(message.from ?? '').toLowerCase()) ?? t('lounge_table_someone')));
                const text = make('span', '', typeof message.text === 'string' ? message.text : '');
                item.append(who, text);

                return item;
            });

        if (items.length === 0) {
            items.push(make('li', 'compete-lounge__table-msg small text-muted', t('lounge_table_chat_empty')));
        }

        chatList.replaceChildren(...items);
    };

    // ---- drawing
    const draw = () => {
        const ownTable = view.own;
        const sittingId = ownTable?.status === 'sitting' ? ownTable.id : null;

        // The tap is confirmed once a venue answer lists the person sitting there (Join's answer comes before that read)
        if (tapped !== null && tapped === sittingId) {
            tappedSeen = true;
        }

        // The person's own table went (left, closed, a start): the video is back in the hall, the microphone off
        if (tapped !== null && tappedSeen && tapped !== sittingId) {
            tapped = null;
            tappedSeen = false;
            micOn = false;
        }

        const ownEntry = ownTable === null ? null : view.tables.find((table) => table.id === ownTable.id) ?? null;
        own.hidden = ownTable === null || ownEntry === null;

        if (ownTable !== null && ownEntry !== null) {
            const knocking = ownTable.status === 'knocking';
            const atTable = tapped !== null && tapped === sittingId;
            ownTitle.textContent = knocking
                ? t('lounge_table_knocking', { table: tableTitle(ownEntry) })
                : (atTable ? t('lounge_table_you_are_at', { table: tableTitle(ownEntry) }) : t('lounge_table_let_in_you', { table: tableTitle(ownEntry) }));
            const seconds = countdownSeconds(ownEntry, serverNow());
            const notes = [
                ...(ownTable.moderator === true || (atTable && moderatorHere) ? [t('lounge_table_moderator')] : []),
                ...(atTable && moving && !videoDown ? [t('lounge_table_moving', { table: tableTitle(ownEntry) })] : []),
                ...(seconds !== null ? [t('lounge_table_closing', { seconds })] : []),
                ...(atTable && videoDown ? [t('lounge_table_video_down')] : []),
            ];
            ownNote.textContent = notes.join(' ');
            sitDown.hidden = knocking || atTable;
            mic.hidden = !atTable || videoDown;
            mic.textContent = micOn && !micRefused ? t('lounge_table_mic_stop') : t('lounge_table_mic');
            mic.setAttribute('aria-pressed', micOn && !micRefused ? 'true' : 'false');
            leave.textContent = knocking ? t('lounge_table_cancel') : t('lounge_table_leave');
            leave.disabled = busy;
            chat.hidden = knocking;
            knocks.replaceChildren(...(knocking ? [] : (Array.isArray(ownTable.knocks) ? ownTable.knocks : [])).map((knockerId) => {
                const item = make('li', 'compete-lounge__knock small');
                const name = personName(String(knockerId).toLowerCase()) ?? t('lounge_table_someone');
                const text = make('span', 'me-2', t('lounge_table_would_join', { name }));
                const yes = make('button', 'btn btn-primary btn-sm me-1', t('lounge_table_let_in'));
                yes.type = 'button';
                yes.disabled = busy;
                yes.addEventListener('click', () => act({ action: 'answer', tableId: ownTable.id, knockerId, letIn: true }));
                const no = make('button', 'btn btn-link btn-sm', t('lounge_table_not_now'));
                no.type = 'button';
                no.disabled = busy;
                no.addEventListener('click', () => act({ action: 'answer', tableId: ownTable.id, knockerId, letIn: false }));
                item.append(text, yes, no);

                return item;
            }));
        }

        const items = view.tables.map((table) => {
            const item = make('li', `compete-lounge__table${table.mine !== null ? ' is-mine' : ''}`);
            const title = make('span', 'compete-lounge__table-name', tableTitle(table));
            const facts = [t('lounge_table_seats', { count: table.seats.length, max: view.maxSeats })];

            if (table.knock) {
                facts.push(t('lounge_table_knock_first'));
            }

            if (table.hosts > 0) {
                facts.push(t('lounge_table_moderator'));
            }

            const seconds = countdownSeconds(table, serverNow());

            if (seconds !== null) {
                facts.push(t('lounge_table_closing', { seconds }));
            }

            const about = make('span', 'small text-muted compete-lounge__table-facts', facts.join(' · '));
            item.append(title, about);

            if (table.mine === null) {
                const full = table.seats.length >= view.maxSeats;
                const button = make('button', `btn btn-sm ${full ? 'btn-outline-secondary' : 'btn-outline-primary'} compete-lounge__table-join`);
                button.type = 'button';
                button.textContent = full ? t('lounge_table_full') : (table.knock ? t('lounge_table_knock') : t('lounge_table_join'));
                button.disabled = busy || full;
                button.addEventListener('click', () => join(table));
                item.append(button);
            }

            return item;
        });

        list.replaceChildren(...items);
        empty.hidden = view.tables.length > 0;
        openToggle.hidden = !view.openable || ownTable !== null;

        if (openToggle.hidden) {
            openForm.hidden = true;
        }

        create.disabled = busy;
        const notOpenable = !view.openable && ownTable === null
            // Only tables somebody sits at count toward the cap (LoungeTables::countingTowardsTheCap())
            ? (view.tables.filter((table) => table.seats.length > 0).length >= view.maxTables ? t('lounge_table_all_taken', { max: view.maxTables }) : t('lounge_table_round_soon'))
            : '';
        line.textContent = [said, notOpenable].filter((text) => text !== '').join(' ');

        // "Closes in 30 s" counts down by itself (a redraw each second while a countdown stands)
        timers.clear(tick);
        tick = view.tables.some((table) => (countdownSeconds(table, serverNow()) ?? 0) > 0) ? timers.set(() => draw(), 1000) : null;
    };

    return {
        element: section,

        /** A new venue answer (or the same drawn again) */
        update(answer, { down = false, moderatorHere: hostInRoom = false, moving: joining = false, micRefused: refused = false } = {}) {
            moving = joining === true;
            micRefused = refused === true;
            view = tablesView(answer);
            videoDown = down === true;
            moderatorHere = hostInRoom === true;
            syncChat();
            draw();
        },

        /** The table the page's video is at - null: the hall */
        videoTable() {
            return tapped !== null && view.own?.status === 'sitting' && view.own.id === tapped ? tapped : null;
        },

        micOn() {
            return micOn && this.videoTable() !== null;
        },

        /**
         * The table's key was refused or its room ended: back to the hall (the venue tells the rest). `ended` (the table
         * closed - Call tables back, a start, the lounge's end - or the person was moved out) says nothing: the venue read
         * after it shows why, while "not at this table" stood after every close (walk of 2026-12-20). That read is the
         * signal's (spread): a close ends the room of every seated page at one moment - up to 25 × 8 - and the tidy
         * signals the venue anyway; a refused key is this page's alone and reads at once
         */
        refused(tableId, code = null) {
            if (tapped === tableId) {
                tapped = null;
                tappedSeen = false;
                micOn = false;
                said = code === 'ended' ? '' : t('lounge_table_refused_not_at_table');
                changed({ atOnce: code !== 'ended' });
            }
        },

        received(data) {
            if (data?.type === TABLE_CHAT_SIGNAL && typeof data.table === 'string' && data.table === chatTable) {
                reader?.signal();
            }
        },

        resumed() {
            reader?.resume();
        },

        stop() {
            timers.clear(tick);
            tick = null;
            reader?.stop();
            reader = null;
            chatTable = null;
            tapped = null;
            tappedSeen = false;
            micOn = false;
        },
    };
}
