/**
 * The names of the Broadcast's commentator seats (venue-parts.md §3 "As built: B" B3): a seat's video id `k:{publicId}`
 * is nobody of the event's people, so a page's PeopleDirectory has no name for it. `withSeatNames(people)` answers
 * `host(identity)` for a seat by the label the director gave it (the state's `seats` - the program page's and a seat's
 * page's `[{video, name}]`, the director's `seats.list` `[{video, label}]`), everything else as the directory does.
 * Labels are drawn as text, never as HTML (broadcast_program.js `textContent`).
 */

export const SEAT_PREFIX = 'k:';

export function isSeat(identity) {
    return typeof identity === 'string' && identity.startsWith(SEAT_PREFIX);
}

/**
 * {video → name} of a state's seats - both shapes, anything else left out
 *
 * @returns {Map<string, string>}
 */
export function seatNames(seats) {
    const names = new Map();

    for (const seat of Array.isArray(seats) ? seats : []) {
        const name = typeof seat?.name === 'string' ? seat.name : seat?.label;

        if (isSeat(seat?.video) && typeof name === 'string' && name !== '') {
            names.set(seat.video, name);
        }
    }

    return names;
}

/**
 * The page's PeopleDirectory with the seats' names: `setSeats(list)` after every state, `host()` knows them
 */
export function withSeatNames(people) {
    let names = new Map();

    return new Proxy(people, {
        get(target, property) {
            if (property === 'setSeats') {
                return (seats) => {
                    names = seatNames(seats);
                };
            }

            if (property === 'host') {
                return (identity) => {
                    const video = String(identity).toLowerCase().replace(/:screen$/, '');

                    return names.has(video) ? { video, name: names.get(video) } : target.host(identity);
                };
            }

            const value = Reflect.get(target, property, target);

            return typeof value === 'function' ? value.bind(target) : value;
        },
    });
}
