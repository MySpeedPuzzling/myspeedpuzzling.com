import { foldSearchText, searchKeyMatcher } from './search_fold.js';

/**
 * What a filter, a search and an order make of a list's rows (collection_filter_controller.js) - decided on the rows' data
 * alone, never on the page: a row's data has the names of its card's data attributes (`piecesCount`, `solved`, `name`…), so
 * a card's own `dataset` is such data, and so is what the server says of a row that is not in the page.
 *
 * A value that is missing (a card a turbo stream brought without it) never hides a row, and stands last in an order.
 */

/** The row's artists as [{id, name}], null when nothing is said about them */
export const artistsOf = (data) => {
    if (data.artists === undefined) {
        return null;
    }

    try {
        const artists = JSON.parse(data.artists);

        return Array.isArray(artists) ? artists.filter((artist) => artist && typeof artist.id === 'string') : [];
    } catch {
        return [];
    }
};

/**
 * What the search reads of a row: its names and codes - and for the owner of the list the comment and the people the row names
 * (who has the puzzle), which nobody else's rows say. Lines of their own: the end of a name and the start of a comment are no word
 */
export const searchedIn = ({ search = '', comment = '', people = '' }) => `${search}\n${comment}\n${people}`;

/** A whole box on a seller's list says every number of pieces, brand and difficulty of its puzzles, and one that fits is enough */
const everyOf = (said, between = ' ') => (said ?? '').split(between);

/** Inclusive bounds, null = no bound */
export const inRange = (value, { min, max }) => (min === null || value >= min) && (max === null || value <= max);

// "both" is for sale and for a swap, never for free
const isListedAs = (type, wanted) => type === wanted || (type === 'both' && (wanted === 'swap' || wanted === 'sell'));

const answers = (said, wanted) => !wanted || said === undefined || said === wanted;

/** Does the row stay? `chosen`: what the person chose, '' / an empty set / null bounds = not chosen */
export const stays = (data, chosen) => {
    if (chosen.manufacturer && !everyOf(data.manufacturer, '\n').includes(chosen.manufacturer)) {
        return false;
    }

    if (chosen.artist && artistsOf(data)?.some(({ id }) => id === chosen.artist) === false) {
        return false;
    }

    // "0" = not rated yet, which has its own chip, as on the puzzle database
    if (chosen.difficultyTiers.size > 0 && data.difficultyTier !== undefined && !everyOf(data.difficultyTier).some((tier) => chosen.difficultyTiers.has(tier))) {
        return false;
    }

    return everyOf(data.piecesCount).some((pieces) => inRange(parseInt(pieces, 10), chosen.pieces))
        // Solved is the viewer's own, "at home" the owner's
        && answers(data.solved, chosen.solved)
        && answers(data.ownerSolved, chosen.ownerSolved)
        && answers(data.lent, chosen.lent)
        // Every ticked one must hold
        && chosen.availability.every((key) => data[key] === undefined || parseInt(data[key], 10) > 0)
        && (!chosen.listingType || isListedAs(data.listingType, chosen.listingType))
        && ((chosen.price.min === null && chosen.price.max === null) || inRange(parseFloat(data.price) || 0, chosen.price));
};

/**
 * "trefl lake": a brand and a name typed together, either one first - words that stand in no single line of a row. Asked only
 * when no row holds the typed text as it is, so a search that finds something finds the same as ever.
 * The brand from the start of one of its words ("tre"); the rest as every search (searchKeyMatcher).
 */
export const brandAndRest = (typed) => {
    const words = foldSearchText(typed).split(' ');
    const ways = words.slice(1).flatMap((_, index) => {
        const [first, last] = [words.slice(0, index + 1).join(' '), words.slice(index + 1).join(' ')];

        return [[first, last], [last, first]];
    }).map(([brand, rest]) => ({ brand: ` ${brand}`, holdsRest: searchKeyMatcher(rest) }));

    return (data) => ways.some(({ brand, holdsRest }) => ` ${data.brand ?? ''}`.includes(brand) && holdsRest(searchedIn(data)));
};

const number = (value) => (Number.isFinite(value) ? value : null);

const KEYS = {
    name: (data) => data.name ?? null,
    pieces_asc: (data) => number(parseInt(data.piecesCount, 10)),
    pieces_desc: (data) => number(parseInt(data.piecesCount, 10)),
    brand: (data) => data.brand || null,
    ean: (data) => (data.ean ? data.ean.padStart(14, '0') : null),
    easiest: (data) => number(parseFloat(data.difficultyScore ?? '')),
    // Of a box its hardest puzzle
    hardest: (data) => number(parseFloat(data.difficultyScoreHardest ?? data.difficultyScore ?? '')),
};

const DESCENDING = ['pieces_desc', 'hardest'];

const comparator = (sort) => {
    // Equal values by name - also a difficulty's: within one score, and the puzzles not rated yet at the end, the page's own
    // order (most recently added) looked random to a player sorting by difficulty
    const tieByName = sort in KEYS && sort !== 'name';

    return (a, b) => {
        if (a.primary !== b.primary) {
            if (a.primary === null) return 1;
            if (b.primary === null) return -1;
            const order = a.primary < b.primary ? -1 : 1;
            return DESCENDING.includes(sort) ? -order : order;
        }

        if (tieByName && a.name !== b.name) {
            // A row without its name after the named ones, like a missing value
            if (a.name === '') return 1;
            if (b.name === '') return -1;
            return a.name < b.name ? -1 : 1;
        }

        // The page's own order from its other end: "Oldest" where the newest stand first, "Latest" where the oldest do
        return ['oldest', 'latest'].includes(sort) ? b.position - a.position : a.position - b.position;
    };
};

/**
 * The rows in the order of `sort` ('' = the page's own), the boxes among them; answers their `row`s. Each key is read once.
 *
 * rows: [{ row, data, position }], boxes: [{ row, puzzles: [id, …], name, isApart }]
 *
 * Together, a box stands where its first puzzle would (by name: where its own name belongs) with its puzzles behind it, in
 * the box's order; apart, every puzzle keeps its own place and the hidden box waits at the first one.
 */
export const inOrder = (rows, boxes, sort) => {
    const compare = comparator(sort);
    const key = KEYS[sort] ?? (() => null);
    const sorted = rows
        .map(({ row, data, position }) => ({ id: data.puzzleId, primary: key(data), name: data.name ?? '', position, rows: [{ row, id: data.puzzleId }] }))
        .sort(compare);

    if (boxes.length === 0) {
        return sorted.map((one) => one.rows[0].row);
    }

    const boxOf = new Map(boxes.flatMap((box) => box.puzzles.map((id) => [id, box])));
    const heads = new Map();
    const arranged = [];

    sorted.forEach((one) => {
        const box = boxOf.get(one.id);
        const head = heads.get(box);

        if (box === undefined || (head !== undefined && box.isApart)) {
            arranged.push(one);
        } else if (head !== undefined) {
            head.rows.push(one.rows[0]);
        } else {
            const name = box.name ?? one.name;
            const first = { ...one, ...(box.isApart ? {} : { name, primary: sort === 'name' ? name : one.primary }) };
            heads.set(box, first);
            arranged.push(first);
        }
    });

    heads.forEach((head, box) => {
        const place = new Map(box.puzzles.map((id, index) => [id, index]));
        head.rows = [{ row: box.row }, ...head.rows.sort((a, b) => place.get(a.id) - place.get(b.id))];
    });

    return arranged.sort(compare).flatMap((one) => one.rows.map(({ row }) => row));
};

/**
 * The lines a person sees, of what inOrder() put in order: a box that stands together is one, with its puzzles in it - to be seen
 * only when it is open. Hidden rows are in none.
 *
 * ordered: [{ id, hidden }, or a box { puzzles, open }], together: Set of boxes; answers [{ cards: [a row or a box, …], puzzles }]
 */
export const linesOf = (ordered, together) => {
    const lines = [];
    const inBox = new Map();

    ordered.forEach((one) => {
        if (one.puzzles !== undefined) {
            if (together.has(one)) {
                const line = { cards: [one], puzzles: 0 };
                lines.push(line);
                one.puzzles.forEach((id) => inBox.set(id, { line, box: one }));
            }

            return;
        }

        const place = inBox.get(one.id);

        if (place !== undefined) {
            place.line.puzzles++;
            if (place.box.open) place.line.cards.push(one);
        } else if (!one.hidden) {
            lines.push({ cards: [one], puzzles: 1 });
        }
    });

    return lines;
};

/** What the filters can offer: brands with their numbers, artists with name and number, the piece counts, the difficulties */
export const choicesOf = (rows) => {
    const manufacturers = new Map();
    const artists = new Map();
    const pieces = new Set();
    const difficulties = new Set();

    rows.forEach((data) => {
        if (data.manufacturer) {
            everyOf(data.manufacturer, '\n').forEach((brand) => manufacturers.set(brand, (manufacturers.get(brand) ?? 0) + 1));
        }

        everyOf(data.piecesCount).filter(Boolean).forEach((count) => pieces.add(parseInt(count, 10)));

        everyOf(data.difficultyTier).forEach((tier) => difficulties.add(tier));

        artistsOf(data)?.forEach(({ id, name }) => {
            const artist = artists.get(id) ?? { name, count: 0 };
            artist.count++;
            artists.set(id, artist);
        });
    });

    return { manufacturers, artists, pieces, difficulties };
};
