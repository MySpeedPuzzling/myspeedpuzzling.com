// A picker of one thing keeps its height when it loses the cursor. Tom Select's input wants 7rem beside the chosen entry, so
// under a long name it took a line of its own, and the field got lower as the finger touched the next one: the tap on Puzzle
// after a new brand landed beside it (2026-12-26). Tom Select's own plugin gives the input the room of what is typed, and
// the entry leaves the cursor its place (_tom-select.scss).
// Every picker built by Symfony UX Autocomplete gets it here; one that builds its own Tom Select takes CURSOR_ROOM.
// The pages that stay as they are until the online events of February 2027 are over keep their pickers too (docs/TODO.md).
export const CURSOR_ROOM = { input_autogrow: {} };

export const installCursorRoom = (root = document) => {
    root.addEventListener('autocomplete:pre-connect', ({ target, detail }) => {
        const options = detail?.options;

        if (target.ownerDocument.body.classList.contains('links-as-before')) {
            return;
        }

        if (options && (options.maxItems === 1 || (target.tagName === 'SELECT' && !target.multiple))) {
            options.plugins = { ...options.plugins, ...CURSOR_ROOM };
        }
    });
};
