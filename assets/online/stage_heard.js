/**
 * The guests of the Stage who are heard and not seen (docs/features/online-competitions/venue-parts.md §7 "A round without
 * the box picture"): one small pill each under the picture - the microphone and the name, never a tile with initials (it
 * would take half of the picture for two letters). Drawn by the participants' stage panel (stage_panel.js) and by the
 * hosts' preview (online_stage_controller.js); who they are = stageLayout()'s `heard`.
 *
 * update([{video, name, muted}]) - whoever has no name here (blocked, not read yet) has no pill; mark(ids) - the ring of
 * who speaks now, by class alone: nothing moves and nothing is drawn anew with the voice. `block` = the CSS block the
 * classes belong to. Names are set as textContent only. No DOM at import.
 */

export function createHeardRow(doc, { block, muted: mutedText }) {
    const element = doc.createElement('div');
    element.className = `${block}__heard`;
    element.hidden = true;
    const pills = new Map();
    let speaking = new Set();

    const make = (video) => {
        const pill = doc.createElement('span');
        pill.className = `${block}__heard-person`;
        const icon = doc.createElement('i');
        icon.setAttribute('aria-hidden', 'true');
        const name = doc.createElement('span');
        name.className = `${block}__heard-name`;
        const off = doc.createElement('span');
        off.className = 'visually-hidden';
        pill.append(icon, name, off);
        pills.set(video, { pill, icon, name, off, muted: false });

        return pills.get(video);
    };

    const ring = () => {
        for (const [video, { pill, muted }] of pills) {
            pill.classList.toggle('is-speaking', !muted && speaking.has(video));
        }
    };

    return {
        element,

        update(people) {
            const named = people.filter(({ name }) => typeof name === 'string' && name !== '');
            const order = named.map(({ video }) => video);

            for (const video of [...pills.keys()]) {
                if (!order.includes(video)) {
                    pills.delete(video);
                }
            }

            for (const { video, name, muted } of named) {
                const one = pills.get(video) ?? make(video);
                one.muted = muted === true;
                one.icon.className = `bi ${one.muted ? 'bi-mic-mute-fill' : 'bi-mic-fill'}`;
                one.off.textContent = one.muted ? ` ${mutedText}` : '';

                if (one.name.textContent !== name) {
                    one.name.textContent = name;
                }
            }

            const nodes = order.map((video) => pills.get(video).pill);

            if (nodes.length !== element.children.length || nodes.some((node, index) => element.children[index] !== node)) {
                element.replaceChildren(...nodes);
            }

            element.hidden = nodes.length === 0;
            ring();
        },

        mark(ids) {
            speaking = ids instanceof Set ? ids : new Set(ids);
            ring();
        },
    };
}
