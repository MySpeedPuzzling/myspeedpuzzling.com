// More styles of the result picture (docs/features/result-picture.md "Styles"), drawn with the hand of engine.js and added
// to its list: two labels over the photo and four whole pictures. Only the picture editor loads them. As in the engine
// there are no words here, and every picture is drawn whole: its frame takes its shape, never the other way round.
import {
    CORAL, FACTS, HAND, HEAD, INK, NAVY, OT, RUBIK, SAFE, SERIF, STYLES, TALL, addLabel, block, brand, brandWidth, contain, cover, facts, fit, font, foot2,
    mainText, metaText, mg, noShadow, palette, pills, rr, shadow, shorten, size, textBlock, tone, who, within,
} from './engine.js';

// The whole picture in the middle of a place, nothing of it cut away
function place(image, x, y, w, h) {
    const [iw, ih] = contain(image, w, h);

    return { x: x + (w - iw) / 2, y: y + (h - ih) / 2, w: iw, h: ih };
}
function mount(g, image, at, radius, view, strength = 0.32) {
    g.save();
    shadow(g, 44, 18, `rgba(14,18,30,${strength})`);
    g.fillStyle = '#fff';
    rr(g, at.x, at.y, at.w, at.h, radius);
    g.fill();
    noShadow(g);
    rr(g, at.x, at.y, at.w, at.h, radius);
    g.clip();
    cover(g, image, at.x, at.y, at.w, at.h, view);
    g.restore();
}
const plain = (c) => [metaText(c.d, c.show).replace('   ', ' · '), ...facts(c.d, c.show).map(([text]) => text)].filter(Boolean);

// Two lines of about the same length, never one word left alone
function balanced(g, text, max, size, weight, rows, family, min) {
    const b = block(g, text, max, size, weight, rows, family, min);
    if (b.lines.length < 2) return b;
    for (let width = max * 0.96; width > max * 0.4; width -= max * 0.04) {
        const next = block(g, text, width, b.size, weight, 9, family, b.size);
        if (next.lines.length > b.lines.length || next.lines.some((line) => g.measureText(line).width > width)) break;
        b.lines = next.lines;
    }

    return b;
}

// ---------- LABELS

// The start number of a race: what it is for in its band - the competition, else who runs
addLabel('bib', {
    tones: true,
    auto: CORAL,
    rot: -0.022,
    whole: true,
    corners: ['post', 'square'],
    base: { story: 0.7, post: 0.48, square: 0.42 },
    make(c) {
        const g = mg,
            w = 900,
            P = 50,
            iw = w - 2 * P,
            p = palette(c.art || c.pic),
            band = { night: { bg: NAVY, ink: '#fff' }, pale: { bg: p.pale, ink: p.deep }, mid: { bg: p.mid, ink: '#fff' } }[c.tone] || OT.coral,
            said = facts(c.d, c.show),
            race = (key) => key === 'event' || key === 'round',
            event = said.filter(([, key]) => race(key)).map(([text]) => text).join(' · '),
            runner = who(c.d, c.show),
            T = mainText(c.d, c.show),
            head = event ? block(g, event, iw - 60, 46, 600, 2, RUBIK, 28) : block(g, runner || c.d.stampTop, iw - 60, runner ? 104 : 54, 700, 2, runner ? TALL : RUBIK, 44),
            bandH = head.lines.length * head.lh + (event ? 48 : 40),
            ts = fit(g, T, iw, 440, 700, TALL),
            name = c.show.puzzle && block(g, c.d.puzzle, iw, 54, 600, 2, RUBIK),
            about = within(g, [...[c.show.pieces && c.d.piecesLine, c.show.brand && c.d.brand].filter(Boolean), ...said.filter(([, key]) => !race(key)).map(([text]) => text)], iw, 36, 400, 2, 28, RUBIK),
            own = c.caption && block(g, c.caption, iw, 40, 500, 2, RUBIK),
            h = bandH + 42 + ts * 0.7 + 28 + (name ? name.lines.length * name.lh + 6 : 0) + (own ? own.lines.length * own.lh + 10 : 0) + (about ? about.lines.length * about.lh + 10 : 0) + 84;

        return {
            w,
            h,
            draw(g) {
                g.save();
                shadow(g, 46, 16, 'rgba(0,0,0,.32)');
                g.fillStyle = '#fff';
                rr(g, 0, 0, w, h, 22);
                g.fill();
                noShadow(g);
                rr(g, 0, 0, w, h, 22);
                g.clip();
                g.fillStyle = band.bg;
                g.fillRect(0, 0, w, bandH);
                g.restore();
                // The two studs it hangs on
                for (const x of [36, w - 36]) {
                    g.fillStyle = '#eef1f6';
                    g.strokeStyle = 'rgba(43,52,69,.28)';
                    g.lineWidth = 3;
                    g.beginPath();
                    g.arc(x, 36, 14, 0, 7);
                    g.fill();
                    g.stroke();
                }
                const middle = (b, y, weight, family) => {
                    g.font = font(weight, b.size, family);
                    b.lines.forEach((line, i) => g.fillText(line, w / 2, y + b.size * 0.8 + i * b.lh));

                    return y + b.lines.length * b.lh;
                };
                g.textAlign = 'center';
                g.fillStyle = band.ink;
                middle(head, event ? 26 : runner ? 30 : 22, event ? 600 : 700, runner && !event ? TALL : RUBIK);
                g.fillStyle = INK;
                let y = bandH + 42 + ts * 0.7;
                g.font = font(700, ts, TALL);
                g.fillText(T, w / 2, y);
                y += 28;
                if (name) y = middle(name, y, 600, RUBIK) + 6;
                if (own) y = middle(own, y, 500, RUBIK) + 10;
                if (about) {
                    g.globalAlpha = 0.8;
                    middle(about, y, 400, RUBIK);
                    g.globalAlpha = 1;
                }
                if (event && runner) foot2(g, c, P + 6, iw - 12, h - 34, INK);
                else brand(g, w / 2, h - 34, INK, 'center', 0.88);
            },
        };
    },
});

// Big letters cut out like a sticker: one white edge around all of it
addLabel('sticker', {
    tones: true,
    types: true,
    auto: CORAL,
    rot: -0.06,
    whole: true,
    base: { story: 0.76, post: 0.66, square: 0.56 },
    make(c) {
        const g = mg,
            w = 940,
            P = 40,
            iw = w - 2 * P,
            p = palette(c.art || c.pic),
            t = { night: { fill: '#fff', ink: '#fff', edge: NAVY }, pale: { fill: p.deep, ink: p.deep, edge: p.pale }, mid: { fill: p.mid, ink: INK, edge: '#fff' } }[c.tone] || { fill: '#f4484a', ink: INK, edge: '#fff' },
            T = mainText(c.d, c.show),
            ts = fit(g, T, iw, 330, 900, HEAD),
            name = c.show.puzzle && block(g, c.d.puzzle, iw, 70, 800, 2, HEAD),
            small = within(g, plain(c), iw, 38, 600, 2, 28),
            own = c.caption && balanced(g, c.caption, iw, 46, 600, 2),
            rows = [];
        let y = 46 + ts * 0.74;
        rows.push({ text: T, size: ts, weight: 900, y, fill: t.fill, edge: 62, family: HEAD });
        y += 30;
        const add = (b, weight, gap, family) => {
            if (!b) return;
            b.lines.forEach((text, i) => rows.push({ text, size: b.size, weight, y: y + b.size * 0.8 + i * b.lh, fill: t.ink, edge: 50, family }));
            y += b.lines.length * b.lh + gap;
        };
        add(name, 800, 8, HEAD);
        add(own, 600, 8);
        add(small, 600, 8);
        const h = y + 96,
            widths = rows.map((row) => {
                g.font = font(row.weight, row.size, row.family);

                return g.measureText(row.text).width;
            }),
            // The bar with the name ends where the widest line above it does
            signs = brandWidth(g, 0.88),
            wide = Math.min(iw, Math.max(signs + (who(c.d, c.show) ? 190 : 60), ...widths.map((width) => width + 50))),
            // A short line between two wide ones gets their width, no bays with a shadow in them
            plates = rows.map((row, i) => (i ? Math.min(Math.max(...widths.slice(0, i)), Math.max(wide - 50, ...widths.slice(i + 1))) : 0));

        return {
            w,
            h,
            draw(g) {
                g.save();
                g.textAlign = 'center';
                g.lineJoin = 'round';
                g.strokeStyle = t.edge;
                // Two rounds: the shadow first, so it never falls on the edge of the line above
                for (const shaded of [true, false]) {
                    if (shaded) shadow(g, 26, 10, 'rgba(0,0,0,.34)');
                    else noShadow(g);
                    for (const row of rows) {
                        g.font = font(row.weight, row.size, row.family);
                        g.lineWidth = row.edge;
                        g.strokeText(row.text, w / 2, row.y);
                        // Chromium leaves a pinhole in the small round of an 8 under a wide line
                        if (!shaded) {
                            g.lineWidth = row.edge / 2;
                            g.strokeText(row.text, w / 2, row.y);
                        }
                    }
                    g.fillStyle = t.edge;
                    rr(g, (w - wide) / 2, h - 88, wide, 76, 38);
                    g.fill();
                    plates.forEach((plate, i) => {
                        if (plate < widths[i] + 40) return;
                        rr(g, (w - plate) / 2 - 20, rows[i].y - rows[i].size * 0.8 - 14, plate + 40, rows[i].size + 28, 20);
                        g.fill();
                    });
                    // No slits between two lines: filled as far as both of them reach
                    if (!shaded) {
                        rr(g, (w - widths[0] * 0.86) / 2, rows[0].y - ts * 0.64, widths[0] * 0.86, ts * 0.6, 20);
                        g.fill();
                        rows.forEach((row, i) => {
                            const reach = Math.min(widths[i], widths[i + 1] ?? wide - 60) + 24;
                            const from = row.y - row.size * 0.3;
                            rr(g, (w - reach) / 2, from, reach, (rows[i + 1]?.y ?? h - 50) - from, 22);
                            g.fill();
                        });
                    }
                }
                for (const row of rows) {
                    g.font = font(row.weight, row.size, row.family);
                    g.fillStyle = row.fill;
                    g.fillText(row.text, w / 2, row.y);
                }
                g.restore();
                if (who(c.d, c.show)) foot2(g, c, (w - wide) / 2 + 34, wide - 68, h - 38, t.ink);
                else brand(g, w / 2, h - 38, t.ink, 'center', 0.88);
            },
        };
    },
});

// ---------- WHOLE PICTURES

// The front page of a newspaper
STYLES.news = {
    tones: true,
    auto: '#f5eedf',
    draw(g, W, H, c) {
        const story = c.fmt === 'story',
            square = c.fmt === 'square',
            [safeTop, safeBottom] = SAFE[c.fmt],
            M = 64,
            max = W - 2 * M,
            t = tone(c, 'sand'),
            [iw, ih] = size(c.pic),
            // An upright picture has no room between the lines of a square: there it stands beside them. In a story the
            // lines are smaller for it
            upright = iw / ih < 1.15,
            beside = square && upright,
            top = story ? safeTop - 80 : square ? 40 : 52,
            foot = H - (story ? safeBottom - 10 : square ? 40 : 54),
            T = mainText(c.d, c.show),
            rule = (y, high) => g.fillRect(M, y, max, high);
        g.fillStyle = t.bg;
        g.fillRect(0, 0, W, H);
        g.fillStyle = t.ink;

        // The paper's name, and what it is about in the line under it
        const title = fit(g, c.d.news.name, max, story ? 136 : square ? 84 : 116, 700, SERIF),
            dateline = [c.show.date && c.d.facts.date, metaText(c.d, c.show).replace('   ', ', ')].filter(Boolean);
        g.textAlign = 'center';
        g.font = font(700, title, SERIF);
        g.fillText(c.d.news.name, W / 2, top + title * 0.78);
        g.textAlign = 'left';
        let y = top + title * (c.d.news.name === c.d.news.name.toUpperCase() ? 0.98 : 1.06);
        rule(y, 5);
        rule(y + 10, 2);
        y += 12;
        if (dateline.length) {
            const s = Math.min(...dateline.map((text) => fit(g, text, dateline.length > 1 ? max / 2 - 20 : max, square ? 28 : 36, 400, SERIF, 24)));
            g.font = font(400, s, SERIF);
            const room = dateline.length > 1 ? max / 2 - 20 : max;
            g.textAlign = dateline.length > 1 ? 'left' : 'center';
            g.fillText(shorten(g, dateline[0], room), dateline.length > 1 ? M : W / 2, y + 22 + s * 0.6);
            if (dateline.length > 1) {
                g.textAlign = 'right';
                g.fillText(shorten(g, dateline[1], room), W - M, y + 22 + s * 0.6);
            }
            g.textAlign = 'left';
            y += 30 + s * 0.9;
            rule(y, 2);
        }
        y += square ? 34 : 54;

        const bottom = foot - (square ? 58 : 76),
            frame = (at) => {
                g.save();
                g.beginPath();
                g.rect(at.x, at.y, at.w, at.h);
                g.clip();
                cover(g, c.pic, at.x, at.y, at.w, at.h, c.view);
                g.restore();
                g.strokeStyle = t.ink;
                g.lineWidth = 2;
                g.strokeRect(at.x - 1, at.y - 1, at.w + 2, at.h + 2);
            };
        let x = M,
            width = max;
        if (beside) {
            const [w, h] = contain(c.pic, max * 0.54, bottom - y - 8);
            frame({ x: M + 1, y: y + (bottom - 8 - y - h) / 2, w, h });
            x = M + w + 40;
            width = W - M - x;
        }

        // The headline: the time, then what happened
        const said = c.show.puzzle ? c.d.news.headline : '',
            tell = FACTS.filter((key) => c.show[key] && c.d.tiles[key]),
            // Beside the picture only what matters most
            shown = beside ? ['event', 'first', 'best', 'team', 'rank', ...tell].filter((key, i, all) => tell.includes(key) && all.indexOf(key) === i).slice(0, 3) : tell,
            // Much to tell, or an upright picture: it keeps its room, the headline is smaller
            busy = (shown.length > 4 ? 0.74 : 1) * (story && upright ? 0.74 : 1),
            big = fit(g, T, width, (story ? 290 : square ? 150 : 220) * busy, 700, SERIF),
            air = square ? 36 : 44,
            middle = (b, top, weight, style = '') => {
                g.textAlign = 'center';
                g.font = `${style}${font(weight, b.size, SERIF)}`;
                b.lines.forEach((line, i) => g.fillText(line, x + width / 2, top + b.size * 0.8 + i * b.lh));
                g.textAlign = 'left';

                return top + b.lines.length * b.lh;
            };

        // What the player is proud of, in columns like short news
        let columns = shown.map((key) => c.d.tiles[key]);
        const across = beside ? 1 : columns.length === 4 ? 2 : Math.min(3, columns.length),
            gap = 44,
            cw = (width - gap * (across - 1)) / Math.max(1, across),
            between = square ? 18 : 22,
            small = story && upright ? 0.88 : 1,
            // The least a picture between the lines gets
            least = H * (square ? 0.3 : 0.34);
        let measured,
            rows,
            colH,
            head,
            own,
            around,
            k = 1;
        // All of it gets smaller until it fits, never too small to be read - then the last fact stays out
        for (;;) {
            head = said && balanced(g, said, width, (story ? 66 : square ? 42 : 56) * (story && upright ? 0.8 : 1) * k, 700, beside ? 5 : 2, SERIF, 26);
            own = c.caption && block(g, c.caption, width, Math.max(24, (story ? 46 : 38) * k), 400, beside ? 4 : 2, SERIF, 24);
            measured = columns.map(([title, text]) => ({
                big: balanced(g, title, cw, Math.max(24, (story ? 44 : square ? 32 : 38) * small * k * (columns.length === 1 && !beside ? 1.3 : 1)), 700, 2, SERIF, 24),
                text: block(g, text, cw, Math.max(24, (story ? 34 : square ? 25 : 29) * small * k * (columns.length === 1 && !beside ? 1.3 : 1)), 400, beside ? 4 : 3, SERIF, 24),
            }));
            rows = [];
            measured.forEach((column, i) => {
                const row = Math.floor(i / across);
                rows[row] = Math.max(rows[row] || 0, column.big.lines.length * column.big.lh + column.text.lines.length * column.text.lh + 6);
            });
            colH = rows.reduce((a, b) => a + b, 0) + Math.max(0, rows.length - 1) * between;
            around = big * 0.72 + air + (head ? head.lines.length * head.lh + 6 : 0) + (own ? own.lines.length * own.lh + 10 : 0) + 34;
            if (colH + around + (beside ? 0 : least) <= bottom - 8 - y) break;
            if (k > 0.6) k -= 0.06;
            else if (columns.length) columns = columns.slice(0, -1);
            else break;
        }
        if (beside) {
            const all = around + (columns.length ? colH : -34);
            y += Math.max(0, (bottom - 8 - y - all) / 2);
        }
        g.font = font(700, big, SERIF);
        g.textAlign = 'center';
        g.fillText(T, x + width / 2, y + big * 0.72);
        g.textAlign = 'left';
        y += big * 0.72 + air;
        if (head) y = middle(head, y, 700) + 6;
        if (own) y = middle(own, y + 4, 400, 'italic ') + 6;
        let cy = beside ? y + 28 : bottom - colH;
        if (!beside) frame(place(c.pic, M, y + (square ? 10 : 18), max, (columns.length ? cy - (square ? 26 : 38) : bottom) - y - (square ? 10 : 18)));
        if (columns.length) g.fillRect(x, cy - (square ? 13 : 19), width, 2);
        rows.forEach((high, row) => {
            measured.slice(row * across, (row + 1) * across).forEach((column, i, all) => {
                // Two under three stand in the middle
                const left = x + ((across - all.length) * (cw + gap)) / 2 + i * (cw + gap);
                g.textAlign = 'center';
                g.font = font(700, column.big.size, SERIF);
                column.big.lines.forEach((line, n) => g.fillText(line, left + cw / 2, cy + column.big.size * 0.8 + n * column.big.lh));
                g.globalAlpha = 0.86;
                g.font = font(400, column.text.size, SERIF);
                column.text.lines.forEach((line, n) =>
                    g.fillText(line, left + cw / 2, cy + column.big.lines.length * column.big.lh + 6 + column.text.size * 0.8 + n * column.text.lh),
                );
                g.globalAlpha = 1;
                g.textAlign = 'left';
                if (i) g.fillRect(left - gap / 2 - 1, cy, 2, high);
            });
            cy += high + between;
        });
        rule(bottom + (square ? 12 : 18), 2);
        foot2(g, c, M, max, foot, t.ink);
    },
};

// A postage stamp on a letter
STYLES.letter = {
    tones: true,
    // Its own stripes are coral
    without: ['coral'],
    types: true,
    draw(g, W, H, c) {
        const story = c.fmt === 'story',
            square = c.fmt === 'square',
            [safeTop, safeBottom] = SAFE[c.fmt],
            edge = 26,
            M = 84,
            max = W - 2 * M,
            t = tone({ ...c, tone: c.tone === 'coral' ? undefined : c.tone }, 'pale'),
            T = mainText(c.d, c.show),
            foot = H - (story ? safeBottom - 10 : edge + 48),
            [pw, ph] = size(c.pic),
            // An upright stamp in a square: the writing stands beside it
            beside = square && pw / ph < 1.15;
        g.fillStyle = t.bg;
        g.fillRect(0, 0, W, H);

        // The stripes of air mail around it
        g.save();
        g.beginPath();
        g.rect(0, 0, W, H);
        g.rect(edge, edge, W - 2 * edge, H - 2 * edge);
        g.clip('evenodd');
        const stripe = 54;
        for (let i = -H / stripe - 1, k = 0; i < W / stripe + 1; i++, k++) {
            g.fillStyle = [CORAL, '#fff', palette(c.art || c.pic).mid, '#fff'][k % 4];
            g.beginPath();
            g.moveTo(i * stripe, H);
            g.lineTo((i + 1) * stripe, H);
            g.lineTo((i + 1) * stripe + H, 0);
            g.lineTo(i * stripe + H, 0);
            g.fill();
        }
        g.restore();

        // The stamp: the picture whole, its name under it, the edge cut in small waves
        const frame = square ? 26 : 34,
            named = [c.show.puzzle && c.d.puzzle, c.show.brand && c.d.brand].filter(Boolean).join(' · '),
            stamp = (x, y, w, h) => {
                const inside = (strip) => place(c.pic, x, y, w - 2 * frame, h - 2 * frame - strip);
                let at = inside(0),
                    said = null,
                    strip = 0;
                if (named) {
                    // The narrower the stamp, the more lines; they take from the picture's height
                    for (let i = 0; i < 2; i++) {
                        said = block(g, named, at.w, square ? 28 : 34, 600, 4, undefined, 18);
                        strip = said.lines.length * said.lh + (square ? 8 : 14);
                        at = inside(strip);
                    }
                    said = block(g, named, at.w, said.size, 600, said.lines.length, undefined, 12);
                }
                const sw = at.w + 2 * frame,
                    sh = at.h + 2 * frame + strip,
                    sx = beside ? x : x + (w - sw) / 2,
                    sy = y + (h - sh) / 2;
                g.save();
                shadow(g, 40, 18, 'rgba(14,18,30,.30)');
                g.fillStyle = '#fffdf8';
                waves(g, sx, sy, sw, sh, 13);
                g.fill();
                g.restore();
                cover(g, c.pic, sx + frame, sy + frame, at.w, at.h, c.view);
                if (said) {
                    g.fillStyle = INK;
                    g.font = font(600, said.size);
                    g.textAlign = 'center';
                    said.lines.forEach((line, i) => g.fillText(line, sx + sw / 2, sy + frame + at.h + (square ? 12 : 18) + said.size * 0.8 + i * said.lh));
                    g.textAlign = 'left';
                }

                return sw;
            },
            // As far from the stripes as the writing
            stampTop = story ? safeTop - 60 : M,
            left = beside ? M + stamp(M, stampTop, max * 0.5, foot - 70 - stampTop) + 40 : M,
            width = W - M - left;

        // From the bottom: the handwriting on its lines, the time with the postmark
        const ink = t.ink,
            text = [c.caption, ...facts(c.d, c.show).map(([said]) => said)].filter(Boolean).join(', '),
            hand = text ? block(g, text, width, story ? 66 : square ? 46 : 56, 600, beside ? 7 : story ? 4 : 3, HAND, beside ? 26 : 28) : null,
            mark = c.show.pieces ? (story ? 118 : beside ? 112 : square ? 84 : 102) : 0,
            ts = fit(g, T, width - (mark && !beside ? mark * 2 + 50 : 0), story ? 220 : beside ? 200 : square ? 140 : 180, 700, HEAD);
        let y = foot - (square ? 70 : 84);
        if (hand) {
            const lh = hand.size * 1.2;
            hand.lines.forEach((line, i) => {
                const base = y - (hand.lines.length - 1 - i) * lh;
                g.fillStyle = ink;
                g.font = font(600, hand.size, HAND);
                g.fillText(line, left, base);
                g.globalAlpha = 0.22;
                g.fillRect(left, base + hand.size * 0.22, width, 2);
                g.globalAlpha = 1;
            });
            y -= hand.lines.length * lh + (square ? 4 : 16);
        }
        const rowH = beside ? ts * 0.74 : Math.max(ts * 0.74, mark * 2),
            middle = y - rowH / 2,
            // Over the time when there is no room beside it
            markY = beside ? Math.max(stampTop + mark, middle - rowH / 2 - mark - 34) : middle;
        g.fillStyle = ink;
        g.font = font(700, ts, HEAD);
        g.fillText(T, left - ts * 0.03, middle + ts * 0.36);
        if (mark) {
            const x = W - M - mark;
            g.save();
            g.globalAlpha = 0.78;
            g.strokeStyle = ink;
            g.translate(x, markY);
            g.rotate(-0.16);
            for (const [r, width] of [[mark, 5], [mark - 14, 2]]) {
                g.lineWidth = width;
                g.beginPath();
                g.arc(0, 0, r, 0, 7);
                g.stroke();
            }
            g.textAlign = 'center';
            const room = (mark - 22) * 1.7,
                n = fit(g, c.d.pieces, room, mark * 0.72, 700);
            g.font = font(700, n);
            g.fillText(c.d.pieces, 0, n * 0.22);
            g.font = font(500, fit(g, c.d.piecesWord, room * 0.82, mark * 0.28, 500, undefined, 14));
            g.fillText(c.d.piecesWord, 0, n * 0.22 + mark * 0.36);
            g.restore();
            g.textAlign = 'left';
        }

        if (!beside) stamp(M, stampTop, max, middle - rowH / 2 - (square ? 26 : 44) - stampTop);
        foot2(g, c, M, max, foot, ink);
    },
};
// A sheet with the edge of a stamp: half circles bitten out, a whole number of them on every side
function waves(g, x, y, w, h, r) {
    const side = (length) => Math.max(4, Math.round(length / (r * 3)));
    g.beginPath();
    g.moveTo(x, y);
    for (const [fx, fy, dx, dy, length] of [[x, y, 1, 0, w], [x + w, y, 0, 1, h], [x + w, y + h, -1, 0, w], [x, y + h, 0, -1, h]]) {
        const n = side(length),
            step = length / n,
            angle = Math.atan2(dy, dx);
        for (let i = 0; i < n; i++) {
            const at = (i + 0.5) * step;
            g.arc(fx + dx * at, fy + dy * at, r, angle + Math.PI, angle, true);
        }
        g.lineTo(fx + dx * length, fy + dy * length);
    }
    g.closePath();
}

// The display of a timer, its figures built of seven bars
const BARS = { 0: 'abcdef', 1: 'bc', 2: 'abged', 3: 'abgcd', 4: 'fgbc', 5: 'afgcd', 6: 'afgedc', 7: 'abc', 8: 'abcdefg', 9: 'abcdfg' };
const DIGIT = 0.54,
    COLON = 0.2,
    GAP = 0.13;
// A one has only its right side: it stands as close to the others as they to each other
const ONE = 0.2;
const signWidth = (sign) => (sign === ':' ? COLON : sign === '1' ? ONE : DIGIT);
const displayWidth = (text) => [...text].reduce((sum, sign) => sum + signWidth(sign) + GAP, -GAP);
function display(g, text, x, y, h, lit, unlit) {
    const s = h * 0.115,
        w = h * DIGIT;
    const bar = (x1, y1, x2, y2) => {
        const flat = y1 === y2,
            k = s / 2,
            e = s * 0.16;
        g.beginPath();
        if (flat) {
            g.moveTo(x1 + e, y1);
            g.lineTo(x1 + e + k, y1 - k);
            g.lineTo(x2 - e - k, y1 - k);
            g.lineTo(x2 - e, y1);
            g.lineTo(x2 - e - k, y1 + k);
            g.lineTo(x1 + e + k, y1 + k);
        } else {
            g.moveTo(x1, y1 + e);
            g.lineTo(x1 + k, y1 + e + k);
            g.lineTo(x1 + k, y2 - e - k);
            g.lineTo(x1, y2 - e);
            g.lineTo(x1 - k, y2 - e - k);
            g.lineTo(x1 - k, y1 + e + k);
        }
        g.closePath();
        g.fill();
    };
    const l = s / 2,
        places = {
            a: [l, l, w - l, l], g: [l, h / 2, w - l, h / 2], d: [l, h - l, w - l, h - l],
            f: [l, l, l, h / 2], b: [w - l, l, w - l, h / 2], e: [l, h / 2, l, h - l], c: [w - l, h / 2, w - l, h - l],
        };
    g.save();
    g.translate(x, y);
    // Leaning a little, as they do
    g.transform(1, 0, -0.07, 1, h * 0.035, 0);
    for (const sign of text) {
        g.fillStyle = lit;
        if (sign === ':') {
            for (const at of [0.32, 0.68]) g.fillRect((h * COLON - s * 1.1) / 2, h * at - s * 0.55, s * 1.1, s * 1.1);
            g.translate(h * (COLON + GAP), 0);
            continue;
        }
        g.save();
        if (sign === '1') g.translate((h * ONE) / 2 - w + l, 0);
        for (const [name, line] of Object.entries(places)) {
            const on = BARS[sign].includes(name);
            if (!on && (sign === '1' || !unlit)) continue;
            g.fillStyle = on ? lit : unlit;
            bar(...line);
        }
        g.restore();
        g.translate(h * (signWidth(sign) + GAP), 0);
    }
    g.restore();
}
STYLES.timer = {
    tones: true,
    needsTime: true,
    draw(g, W, H, c) {
        const story = c.fmt === 'story',
            square = c.fmt === 'square',
            [safeTop, safeBottom] = SAFE[c.fmt],
            M = 72,
            max = W - 2 * M,
            t = tone(c, 'deep'),
            light = t.ink !== '#fff',
            pill = { bg: light ? '#fff' : 'rgba(255,255,255,.16)', ink: t.ink, ...(facts(c.d, c.show).length > 4 ? { h: 50, size: 26 } : {}) },
            T = mainText(c.d, c.show),
            timed = /^[\d:]+$/.test(T);
        g.fillStyle = t.bg;
        g.fillRect(0, 0, W, H);
        const [iw, ih] = size(c.pic),
            // An upright picture has no room above the display of a square: there it stands beside it
            beside = square && iw / ih < 1.15,
            [bw, bh] = beside ? contain(c.pic, max * 0.54, H - 2 * 64) : [0, 0],
            x = beside ? M + bw + 40 : M,
            width = W - M - x,
            P = beside ? 30 : 52,
            most = beside ? 190 : story ? 270 : square ? 170 : 220,
            high = timed ? Math.min(most, (width - 2 * P) / displayWidth(T)) : beside ? 110 : story ? 170 : 130,
            panel = high + 2 * (square ? 34 : 46),
            top = story ? safeTop - 50 : square ? 48 : 64,
            under = square ? 26 : 40,
            over = square ? 20 : 34,
            show = (py) => {
                g.save();
                shadow(g, 40, 16, 'rgba(8,10,18,.36)');
                g.fillStyle = '#0d121d';
                rr(g, x, py, width, panel, 34);
                g.fill();
                g.restore();
                g.strokeStyle = 'rgba(255,255,255,.14)';
                g.lineWidth = 3;
                rr(g, x + 1.5, py + 1.5, width - 3, panel - 3, 33);
                g.stroke();
                const lit = '#ff8078';
                if (timed) {
                    const left = x + (width - displayWidth(T) * high) / 2;
                    g.save();
                    shadow(g, 26, 0, 'rgba(255,105,106,.5)');
                    display(g, T, left, py + (panel - high) / 2, high, lit);
                    g.restore();
                    display(g, T, left, py + (panel - high) / 2, high, lit, 'rgba(255,255,255,.055)');
                } else {
                    g.fillStyle = lit;
                    g.textAlign = 'center';
                    const s = fit(g, T, width - 2 * P, high, 700);
                    g.font = font(700, s);
                    g.fillText(T, x + width / 2, py + panel / 2 + s * 0.36);
                    g.textAlign = 'left';
                }
            };
        if (!beside) {
            // The text leaves the picture a third of the height, whatever there is to tell
            const L = textBlock(g, W, H, c, M, safeBottom, { time: false, pill, least: top + H * (story ? 0.3 : 0.32) + under + panel + over }),
                py = L.top - over - panel;
            mount(g, c.pic, place(c.pic, M, top, max, py - under - top), 18, c.view, 0.42);
            show(py);
            L.draw(t.ink);

            return;
        }

        // Beside the picture: its top is the display's, its bottom the mark's, the writing is spread between them
        const said = facts(c.d, c.show),
            about = [c.show.pieces && c.d.piecesLine, c.show.brand && c.d.brand].filter(Boolean),
            p = who(c.d, c.show),
            markH = p ? 92 : 40,
            room = H - 2 * 64 - panel - markH;
        let parts,
            k = 1;
        for (;;) {
            parts = [];
            if (c.show.puzzle) parts.push({ b: block(g, c.d.puzzle, width, 48 * k, 600, 4, RUBIK, 26), weight: 600 });
            if (about.length) parts.push({ b: block(g, about.join(' · '), width, 32 * k, 400, 2, RUBIK, 22), weight: 400, close: true });
            if (c.caption) parts.push({ b: block(g, c.caption, width, 34 * k, 400, 3, RUBIK, 22), weight: 400 });
            // Short facts each in its pill, much to tell as plain lines
            const h = Math.max(44, 54 * k),
                asPills = said.length ? pills(g, said, x, 0, width, { measure: true, h, size: h / 2 }) : 0;
            if (said.length) {
                if (asPills < H * 0.3) parts.push({ high: asPills, h });
                else parts.push({ b: block(g, said.map(([text]) => text).join(' · '), width, 32 * k, 500, 9, RUBIK, 20), weight: 500 });
            }
            parts.forEach((part) => { part.high ??= part.b.lines.length * part.b.lh; });
            if (parts.reduce((sum, part) => sum + part.high + (part.close ? 8 : 26), 26) <= room || k < 0.5) break;
            k -= 0.05;
        }
        const text = parts.reduce((sum, part) => sum + part.high, 0),
            tall = Math.min(H - 2 * 64, Math.max(bh, panel + markH + text + parts.reduce((sum, part) => sum + (part.close ? 8 : 26), 26))),
            py = (H - tall) / 2,
            loose = parts.filter((part) => !part.close).length + 1,
            gap = Math.max(8, (tall - panel - markH - text - parts.filter((part) => part.close).length * 8) / loose);
        mount(g, c.pic, { x: M, y: py, w: bw, h: bh }, 18, c.view, 0.42);
        show(py);
        let y = py + panel;
        for (const part of parts) {
            y += part.close ? 8 : gap;
            g.fillStyle = t.ink;
            if (part.b) {
                g.font = font(part.weight, part.b.size, RUBIK);
                part.b.lines.forEach((line, i) => g.fillText(line, x, y + part.b.size * 0.8 + i * part.b.lh));
            } else pills(g, said, x, y, width, { ...pill, h: part.h, size: part.h / 2 });
            y += part.high;
        }
        g.fillStyle = t.ink;
        if (p) {
            g.font = font(600, fit(g, p, width, 36, 600, RUBIK, 24), RUBIK);
            g.fillText(shorten(g, p, width), x, py + tall - 62);
        }
        brand(g, x, py + tall - 8, t.ink, 'left', Math.min(0.9, width / 400));
    },
};

// All the photos of the result together, each one whole. `main` (the photo in hand) is never the smallest; `full`: only
// what is as wide as the place, null when nothing is
export function mosaic(ratios, W, H, gap, main = 0, full = false) {
    const n = ratios.length,
        own = ratios.map((_, i) => i),
        // In their order, or the one in hand first
        orders = main > 0 ? [own, [main, ...own.filter((i) => i !== main)]] : [own];
    let best = null;
    for (const order of orders)
        // Rows as wide as the place, or columns as high as it - every way to part them
        for (const upright of [false, true]) {
            const along = upright ? H : W,
                across = upright ? W : H,
                shapes = order.map((i) => (upright ? 1 / ratios[i] : ratios[i]));
            for (let cut = 0; cut < 2 ** (n - 1); cut++) {
                const groups = [[0]];
                for (let i = 1; i < n; i++) {
                    if (cut & (2 ** (i - 1))) groups.push([i]);
                    else groups[groups.length - 1].push(i);
                }
                // With the gaps between them fixed, the whole is made smaller until it fits both ways
                const sums = groups.map((group) => group.reduce((sum, i) => sum + shapes[i], 0)),
                    deep = (length) => groups.reduce((sum, group, k) => sum + (length - gap * (group.length - 1)) / sums[k], gap * (groups.length - 1)),
                    thin = groups.reduce((sum, _, k) => sum + 1 / sums[k], 0);
                const length = deep(along) > across ? (across - deep(0)) / thin : along,
                    sizes = groups.map((group, k) => (length - gap * (group.length - 1)) / sums[k]);
                if (length <= 0 || Math.min(...sizes) <= 0) continue;
                if (full && (upright ? deep(length) : length) < W - 1) continue;
                const areas = groups.flatMap((group, k) => group.map((i) => shapes[i] * sizes[k] ** 2)),
                    area = areas.reduce((a, b) => a + b, 0),
                    hand = areas[order.indexOf(main)],
                    smallest = hand <= Math.min(...areas) * 1.001 && Math.max(...areas) > hand * 1.05,
                    worth = (smallest ? 0.001 : 1) * area * (0.2 + 0.8 * Math.sqrt(Math.min(...areas) / Math.max(...areas)));
                if (!best || worth > best.worth) best = { worth, order, groups, sizes, shapes, length, depth: deep(length), upright };
            }
        }
    if (!best) return null;
    const out = [];
    let y = ((best.upright ? W : H) - best.depth) / 2;
    best.groups.forEach((group, k) => {
        let x = ((best.upright ? H : W) - best.length) / 2;
        for (const i of group) {
            const w = best.shapes[i] * best.sizes[k],
                h = best.sizes[k];
            out[best.order[i]] = best.upright ? { x: y, y: x, w: h, h: w } : { x, y, w, h };
            x += w + gap;
        }
        y += best.sizes[k] + gap;
    });
    out.worth = best.worth;

    return out;
}
// A square has little height: the time and what was solved beside each other
function inOneRow(g, W, H, c, M, pill) {
    const max = W - 2 * M,
        foot = H - 56,
        T = mainText(c.d, c.show),
        said = facts(c.d, c.show),
        // Much to tell: smaller, the photos keep half of the square
        small = { h: 52, size: 27 },
        tall = () => (said.length ? pills(g, said, M, 0, max, { measure: true, ...small }) : 0);
    while (tall() > 190 && small.size > 20) Object.assign(small, { h: small.h - 2, size: small.size - 1 });
    const high = tall(),
        own = c.caption && block(g, c.caption, max, 34, 400, 2),
        about = [c.show.brand && c.d.brand, c.show.pieces && c.d.piecesLine].filter(Boolean),
        ts = fit(g, T, c.show.puzzle || about.length ? max * 0.5 : max, 140, 700, HEAD);
    g.font = font(700, ts, HEAD);
    const x = M + g.measureText(T).width + 40,
        width = W - M - x,
        name = c.show.puzzle && block(g, c.d.puzzle, width, 42, 600, 3, HEAD, 22),
        side = (name ? name.lines.length * name.lh + 4 : 0) + about.length * 38,
        row = Math.max(ts * 0.74, side),
        pY = foot - 66 - high,
        oY = pY - (high ? 22 : 0) - (own ? own.lines.length * own.lh : 0),
        top = oY - (own ? 14 : 0) - (high || own ? 0 : 10) - row;

    return {
        top,
        draw(ink) {
            g.fillStyle = ink;
            g.font = font(700, ts, HEAD);
            g.fillText(T, M - ts * 0.03, top + (row + ts * 0.72) / 2);
            let y = top + (row - side) / 2;
            if (name) {
                g.font = font(600, name.size, HEAD);
                name.lines.forEach((line, i) => g.fillText(line, x, y + name.size * 0.8 + i * name.lh));
                y += name.lines.length * name.lh + 4;
            }
            g.globalAlpha = 0.82;
            for (const text of about) {
                g.font = font(400, fit(g, text, width, 31, 400));
                g.fillText(text, x, y + 29);
                y += 38;
            }
            g.globalAlpha = 1;
            if (own) {
                g.font = font(400, own.size);
                own.lines.forEach((line, i) => g.fillText(line, M, oY + own.size * 0.8 + i * own.lh));
            }
            if (high) pills(g, said, M, pY, max, { ...pill, ...small });
            foot2(g, c, M, max, foot, ink);
        },
    };
}
STYLES.mosaic = {
    tones: true,
    auto: '#f5eedf',
    types: true,
    needsMore: true,
    draw(g, W, H, c) {
        const story = c.fmt === 'story',
            [safeTop, safeBottom] = SAFE[c.fmt],
            M = 64,
            t = tone(c, 'sand'),
            light = t.ink !== '#fff';
        g.fillStyle = t.bg;
        g.fillRect(0, 0, W, H);
        const pill = { bg: light ? '#fff' : 'rgba(255,255,255,.16)', ink: t.ink, ...(facts(c.d, c.show).length > 4 ? { h: 50, size: 26 } : {}) },
            top = story ? safeTop - 60 : 56,
            pictures = c.more?.length > 1 ? c.more : [c.pic],
            main = Math.max(0, pictures.indexOf(c.pic)),
            ratios = pictures.map((image) => size(image)[0] / size(image)[1]);
        let left = M,
            L,
            at;
        if (c.fmt === 'square') {
            L = inOneRow(g, W, H, c, M, pill);
            at = mosaic(ratios, W - 2 * M, L.top - 46 - top, 16, main);
        } else {
            // The photos and the writing under them begin and end on the same lines: the best of the widths that fit
            for (let edge = M; edge <= 210; edge += 14) {
                const text = textBlock(g, W, H, c, edge, safeBottom, { size: story ? 190 : 160, pill }),
                    tried = mosaic(ratios, W - 2 * edge, text.top - 46 - top, 16, main, true);
                if (tried && (!at || tried.worth > at.worth)) [at, L, left] = [tried, text, edge];
            }
            if (!at) {
                L = textBlock(g, W, H, c, M, safeBottom, { size: story ? 190 : 160, pill });
                at = mosaic(ratios, W - 2 * M, L.top - 46 - top, 16, main);
            }
        }
        at.forEach((place, i) => mount(g, pictures[i], { ...place, x: place.x + left, y: place.y + top }, 12, pictures[i] === c.pic ? c.view : undefined, 0.2));
        L.draw(t.ink);
    },
};

/** Fonts the styles and types above need beside the engine's own: fetched after the first drawing */
export const FONTS = ['400 40px "Bebas Neue Picture"', '400 40px "Picture Serif"'];
