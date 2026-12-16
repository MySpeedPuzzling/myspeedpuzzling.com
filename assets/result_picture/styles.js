// More styles of the result picture (docs/features/result-picture.md "Styles"), drawn with the hand of engine.js and added
// to its list: two labels over the photo and four whole pictures. Only the picture editor loads them. As in the engine
// there are no words here, and every picture is drawn whole: its frame takes its shape, never the other way round.
import {
    CORAL, FACTS, HAND, INK, NAVY, OT, RUBIK, SAFE, SERIF, STYLES, TALL, addLabel, block, brand, contain, cover, facts, fit, font, foot2, mainText, mg,
    metaText, noShadow, palette, pills, rr, shadow, size, textBlock, tone, who,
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

// The start number of a race
addLabel('bib', {
    tones: true,
    auto: CORAL,
    rot: -0.022,
    whole: true,
    base: { story: 0.7, post: 0.58, square: 0.5 },
    make(c) {
        const g = mg,
            w = 900,
            P = 56,
            iw = w - 2 * P,
            band = { night: { bg: NAVY, ink: '#fff' }, pale: { bg: palette(c.art || c.pic).pale, ink: palette(c.art || c.pic).deep }, mid: { bg: palette(c.art || c.pic).mid, ink: '#fff' } }[c.tone] || OT.coral,
            said = facts(c.d, c.show),
            event = said.filter(([, key]) => key === 'event' || key === 'round').map(([text]) => text).join(' · '),
            top = event || c.d.stampTop,
            T = mainText(c.d, c.show),
            head = block(g, top, iw - 60, 40, 600, 2, RUBIK, 26),
            bandH = head.lines.length * head.lh + 48,
            ts = fit(g, T, iw, 360, 700, TALL),
            name = c.show.puzzle && block(g, c.d.puzzle, iw, 50, 600, 2, RUBIK),
            meta = metaText(c.d, c.show),
            rest = said.filter(([, key]) => key !== 'event' && key !== 'round'),
            high = rest.length ? pills(g, rest, 0, 0, iw, { measure: true, h: 56, size: 29 }) : 0,
            own = c.caption && block(g, c.caption, iw, 38, 500, 2, RUBIK),
            h = bandH + 44 + ts * 0.7 + 30 + (name ? name.lines.length * name.lh + 4 : 0) + (meta ? 48 : 0) + (own ? own.lines.length * own.lh + 14 : 0) + (high ? high + 26 : 0) + 92;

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
                // The four studs that hold it
                for (const [x, y] of [[34, 34], [w - 34, 34], [34, h - 34], [w - 34, h - 34]]) {
                    g.fillStyle = '#eef1f6';
                    g.strokeStyle = 'rgba(43,52,69,.28)';
                    g.lineWidth = 3;
                    g.beginPath();
                    g.arc(x, y, 13, 0, 7);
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
                middle(head, 26, 600, RUBIK);
                g.fillStyle = INK;
                let y = bandH + 44 + ts * 0.7;
                g.font = font(700, ts, TALL);
                g.fillText(T, w / 2, y);
                y += 30;
                if (name) y = middle(name, y, 600, RUBIK) + 4;
                if (meta) {
                    g.globalAlpha = 0.76;
                    g.font = font(400, fit(g, meta, iw, 34, 400, RUBIK), RUBIK);
                    g.fillText(meta, w / 2, y + 32);
                    g.globalAlpha = 1;
                    y += 48;
                }
                if (own) y = middle(own, y + 8, 500, RUBIK) + 6;
                if (high) pills(g, rest, P, y + 14, iw, { align: 'center', bg: '#ffecec', ink: INK, h: 56, size: 29 });
                foot2(g, c, P + 14, iw - 28, h - 36, INK);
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
            ts = fit(g, T, iw, 330, 900),
            name = c.show.puzzle && block(g, c.d.puzzle, iw, 70, 800, 2),
            said = plain(c),
            small = said.length ? block(g, said.join(' · '), iw, 38, 600, 3) : null,
            own = c.caption && block(g, c.caption, iw, 46, 600, 2),
            rows = [];
        let y = 46 + ts * 0.74;
        rows.push({ text: T, size: ts, weight: 900, y, fill: t.fill, edge: 62 });
        y += 30;
        const add = (b, weight, gap) => {
            if (!b) return;
            b.lines.forEach((text, i) => rows.push({ text, size: b.size, weight, y: y + b.size * 0.8 + i * b.lh, fill: t.ink, edge: 50 }));
            y += b.lines.length * b.lh + gap;
        };
        add(name, 800, 8);
        add(own, 600, 8);
        add(small, 600, 8);
        const h = y + 96,
            wide = who(c.d, c.show) ? iw : 470,
            widths = rows.map((row) => {
                g.font = font(row.weight, row.size);

                return g.measureText(row.text).width;
            });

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
                        g.font = font(row.weight, row.size);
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
                    // No slits between two lines: filled as far as both of them reach
                    if (!shaded) {
                        rr(g, (w - widths[0] * 0.8) / 2, rows[0].y - ts * 0.48, widths[0] * 0.8, ts * 0.44, 20);
                        g.fill();
                        rows.forEach((row, i) => {
                            const reach = Math.min(widths[i], widths[i + 1] ?? wide - 60) + 24;
                            const from = row.y - row.size * 0.3;
                            g.fillRect((w - reach) / 2, from, reach, (rows[i + 1]?.y ?? h - 50) - from);
                        });
                    }
                }
                for (const row of rows) {
                    g.font = font(row.weight, row.size);
                    g.fillStyle = row.fill;
                    g.fillText(row.text, w / 2, row.y);
                }
                g.restore();
                if (who(c.d, c.show)) foot2(g, c, P + 34, iw - 68, h - 38, t.ink);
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
            const s = Math.min(...dateline.map((text) => fit(g, text, dateline.length > 1 ? max / 2 - 20 : max, square ? 28 : 36, 400, SERIF, 18)));
            g.font = font(400, s, SERIF);
            g.textAlign = dateline.length > 1 ? 'left' : 'center';
            g.fillText(dateline[0], dateline.length > 1 ? M : W / 2, y + 22 + s * 0.6);
            if (dateline.length > 1) {
                g.textAlign = 'right';
                g.fillText(dateline[1], W - M, y + 22 + s * 0.6);
            }
            g.textAlign = 'left';
            y += 30 + s * 0.9;
            rule(y, 2);
        }
        y += square ? 22 : 34;

        const bottom = foot - (square ? 58 : 76),
            [iw, ih] = size(c.pic),
            // An upright picture has no room between the lines of a square: there it stands beside them
            beside = square && iw / ih < 1.15,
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
            shown = FACTS.filter((key) => c.show[key] && c.d.tiles[key]),
            // Much to tell: the picture keeps its room, the headline is smaller
            busy = shown.length > 4 ? 0.74 : 1,
            big = fit(g, T, width, (story ? 290 : square ? 150 : 220) * busy, 700, SERIF),
            head = said && balanced(g, said, width, story ? 66 : square ? 42 : 56, 700, beside ? 5 : 2, SERIF, 24),
            own = c.caption && block(g, c.caption, width, story ? 46 : 38, 400, beside ? 4 : 2, SERIF, 24),
            middle = (b, top, weight, style = '') => {
                g.textAlign = 'center';
                g.font = `${style}${font(weight, b.size, SERIF)}`;
                b.lines.forEach((line, i) => g.fillText(line, x + width / 2, top + b.size * 0.8 + i * b.lh));
                g.textAlign = 'left';

                return top + b.lines.length * b.lh;
            };

        // What the player is proud of, in columns like short news
        const columns = shown.map((key) => c.d.tiles[key]),
            across = beside ? Math.ceil(columns.length / 3) : columns.length === 4 ? 2 : Math.min(3, columns.length),
            gap = 44,
            cw = (width - gap * (across - 1)) / Math.max(1, across),
            between = square ? 18 : 22,
            around = big * 0.72 + 18 + (head ? head.lines.length * head.lh + 6 : 0) + (own ? own.lines.length * own.lh + 10 : 0) + 34;
        let measured,
            rows,
            colH,
            k = columns.length === 1 && !beside ? 1.3 : 1;
        // Beside the picture they get smaller until the last one fits
        do {
            measured = columns.map(([title, text]) => ({
                big: block(g, title, cw, (story ? 44 : square ? 32 : 38) * k, 700, 2, SERIF, 14),
                text: block(g, text, cw, (story ? 34 : square ? 25 : 29) * k, 400, beside ? 4 : 3, SERIF, 12),
            }));
            rows = [];
            measured.forEach((column, i) => {
                const row = Math.floor(i / across);
                rows[row] = Math.max(rows[row] || 0, column.big.lines.length * column.big.lh + column.text.lines.length * column.text.lh + 6);
            });
            colH = rows.reduce((a, b) => a + b, 0) + Math.max(0, rows.length - 1) * between;
            k *= 0.92;
        } while (beside && colH + around > bottom - 8 - y && k > 0.4);
        if (beside) {
            const all = around + (columns.length ? colH : -34);
            y += Math.max(0, (bottom - 8 - y - all) / 2);
        }
        g.font = font(700, big, SERIF);
        g.textAlign = 'center';
        g.fillText(T, x + width / 2, y + big * 0.72);
        g.textAlign = 'left';
        y += big * 0.72 + (square ? 18 : 28);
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
    types: true,
    draw(g, W, H, c) {
        const story = c.fmt === 'story',
            square = c.fmt === 'square',
            [safeTop, safeBottom] = SAFE[c.fmt],
            edge = 26,
            M = 84,
            max = W - 2 * M,
            t = tone(c, 'pale'),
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
            stampTop = story ? safeTop - 60 : edge + (square ? 30 : 44),
            left = beside ? M - 24 + stamp(M - 24, stampTop, max * 0.56, foot - 70 - stampTop) + 36 : M,
            width = W - M - left;

        // From the bottom: the handwriting on its lines, the time with the postmark
        const ink = t.ink,
            text = [c.caption, ...facts(c.d, c.show).map(([said]) => said)].filter(Boolean).join(', '),
            hand = text ? block(g, text, width, story ? 66 : square ? 46 : 56, 600, beside ? 8 : story ? 3 : 2, HAND, beside ? 34 : 30) : null,
            mark = c.show.pieces ? (story ? 118 : square ? 84 : 102) : 0,
            ts = fit(g, T, width - (mark && !beside ? mark * 2 + 50 : 0), story ? 220 : square ? 140 : 180, 700);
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
        g.font = font(700, ts);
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
const displayWidth = (text) => [...text].reduce((sum, sign) => sum + (sign === ':' ? COLON : DIGIT) + GAP, -GAP);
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
        for (const [name, line] of Object.entries(places)) {
            const on = BARS[sign]?.includes(name);
            g.fillStyle = on ? lit : unlit;
            bar(...line);
        }
        g.translate(h * (DIGIT + GAP), 0);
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
            side = beside ? place(c.pic, M, 64, max * 0.54, H - 2 * 64) : null,
            x = beside ? M + side.w + 40 : M,
            width = W - M - x,
            L = beside ? null : textBlock(g, W, H, c, M, safeBottom, { time: false, pill }),
            P = beside ? 34 : 52,
            high = timed ? Math.min(story ? 270 : square ? 170 : 220, (width - 2 * P) / displayWidth(T)) : story ? 170 : 130,
            panel = high + 2 * (square ? 34 : 46),
            py = beside ? 64 : L.top - (square ? 20 : 34) - panel,
            top = story ? safeTop - 50 : square ? 48 : 64;
        if (beside) side.x = M;
        mount(g, c.pic, side || place(c.pic, M, top, max, py - (square ? 26 : 40) - top), 18, c.view, 0.42);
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
        const lit = c.tone === 'night' ? '#8fe3c0' : '#ff8078';
        if (timed) {
            const left = x + (width - displayWidth(T) * high) / 2;
            g.save();
            shadow(g, 26, 0, c.tone === 'night' ? 'rgba(143,227,192,.45)' : 'rgba(255,105,106,.5)');
            display(g, T, left, py + (panel - high) / 2, high, lit, 'transparent');
            g.restore();
            display(g, T.replace(/\d/g, '8'), left, py + (panel - high) / 2, high, 'rgba(255,255,255,.055)', 'transparent');
            display(g, T, left, py + (panel - high) / 2, high, lit, 'transparent');
        } else {
            g.fillStyle = lit;
            g.textAlign = 'center';
            const s = fit(g, T, width - 2 * P, high, 700);
            g.font = font(700, s);
            g.fillText(T, x + width / 2, py + panel / 2 + s * 0.36);
            g.textAlign = 'left';
        }
        if (L) {
            L.draw(t.ink);
            return;
        }
        // Beside the picture: name, pieces, facts and own words under the display, the mark at the bottom
        const foot = H - 64,
            said = facts(c.d, c.show),
            name = c.show.puzzle && block(g, c.d.puzzle, width, 46, 600, 4, RUBIK, 26),
            own = c.caption && block(g, c.caption, width, 34, 400, 3, RUBIK, 24),
            p = who(c.d, c.show);
        let y = py + panel + 34;
        g.fillStyle = t.ink;
        const write = (b, weight, gap) => {
            g.font = font(weight, b.size);
            b.lines.forEach((line, i) => g.fillText(line, x, y + b.size * 0.8 + i * b.lh));
            y += b.lines.length * b.lh + gap;
        };
        if (name) write(name, 600, 8);
        for (const text of [c.show.pieces && c.d.piecesLine, c.show.brand && c.d.brand].filter(Boolean)) write(block(g, text, width, 32, 400, 1, RUBIK, 18), 400, 4);
        if (own) write(own, 400, 8);
        y += 12;
        if (said.length) {
            // As large as there is room for above the mark
            const room = foot - (p ? 120 : 70) - y;
            let h = 54;
            while (h > 34 && pills(g, said, x, y, width, { measure: true, h, size: h / 2 }) > room) h -= 4;
            pills(g, said, x, y, width, { ...pill, h, size: h / 2 });
        }
        g.fillStyle = t.ink;
        if (p) {
            g.font = font(600, fit(g, p, width, 34, 600, RUBIK), RUBIK);
            g.fillText(p, x, foot - 58);
        }
        brand(g, x, foot - 8, t.ink, 'left', Math.min(0.9, width / 400));
    },
};

// All the photos of the result together, each one whole
export function mosaic(ratios, W, H, gap) {
    const n = ratios.length;
    let best = null;
    // Rows as wide as the place, or columns as high as it - every way to part them, in their order
    for (const upright of [false, true]) {
        const along = upright ? H : W,
            across = upright ? W : H,
            shapes = upright ? ratios.map((r) => 1 / r) : ratios;
        for (let cut = 0; cut < 2 ** (n - 1); cut++) {
            const groups = [[0]];
            for (let i = 1; i < n; i++) {
                if (cut & (2 ** (i - 1))) groups.push([i]);
                else groups[groups.length - 1].push(i);
            }
            // With the gaps between them fixed, the whole is made smaller until it fits both ways
            const sums = groups.map((group) => group.reduce((sum, i) => sum + shapes[i], 0)),
                deep = (length) => groups.reduce((sum, group, k) => sum + (length - gap * (group.length - 1)) / sums[k], gap * (groups.length - 1));
            let length = along;
            if (deep(along) > across) {
                const a = groups.reduce((sum, _, k) => sum + 1 / sums[k], 0),
                    b = deep(0);
                length = (across - b) / a;
            }
            const sizes = groups.map((group, k) => (length - gap * (group.length - 1)) / sums[k]);
            if (length <= 0 || Math.min(...sizes) <= 0) continue;
            const area = groups.reduce((sum, _, k) => sum + sums[k] * sizes[k] ** 2, 0),
                areas = groups.flatMap((group, k) => group.map((i) => shapes[i] * sizes[k] ** 2)),
                worth = area * (0.4 + 0.6 * Math.sqrt(Math.min(...areas) / Math.max(...areas)));
            if (!best || worth > best.worth) best = { worth, groups, sizes, shapes, length, depth: deep(length), upright };
        }
    }
    const out = [];
    let y = ((best.upright ? W : H) - best.depth) / 2;
    best.groups.forEach((group, k) => {
        let x = ((best.upright ? H : W) - best.length) / 2;
        for (const i of group) {
            const w = best.shapes[i] * best.sizes[k],
                h = best.sizes[k];
            out[i] = best.upright ? { x: y, y: x, w: h, h: w } : { x, y, w, h };
            x += w + gap;
        }
        y += best.sizes[k] + gap;
    });

    return out;
}
// A square has little height: the time and what was solved beside each other
function inOneRow(g, W, H, c, M, pill) {
    const max = W - 2 * M,
        foot = H - 56,
        T = mainText(c.d, c.show),
        said = facts(c.d, c.show),
        high = said.length ? pills(g, said, M, 0, max, { measure: true, h: 52, size: 27 }) : 0,
        own = c.caption && block(g, c.caption, max, 34, 400, 2),
        about = [c.show.brand && c.d.brand, c.show.pieces && c.d.piecesLine].filter(Boolean),
        ts = fit(g, T, c.show.puzzle || about.length ? max * 0.5 : max, 140, 700);
    g.font = font(700, ts);
    const x = M + g.measureText(T).width + 40,
        width = W - M - x,
        name = c.show.puzzle && block(g, c.d.puzzle, width, 42, 600, 3, undefined, 22),
        side = (name ? name.lines.length * name.lh + 4 : 0) + about.length * 38,
        row = Math.max(ts * 0.74, side),
        pY = foot - 66 - high,
        oY = pY - (high ? 22 : 0) - (own ? own.lines.length * own.lh : 0),
        top = oY - (own ? 14 : 0) - (high || own ? 0 : 10) - row;

    return {
        top,
        draw(ink) {
            g.fillStyle = ink;
            g.font = font(700, ts);
            g.fillText(T, M - ts * 0.03, top + (row + ts * 0.72) / 2);
            let y = top + (row - side) / 2;
            if (name) {
                g.font = font(600, name.size);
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
            if (high) pills(g, said, M, pY, max, { ...pill, h: 52, size: 27 });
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
            L = c.fmt === 'square' ? inOneRow(g, W, H, c, M, pill) : textBlock(g, W, H, c, M + 8, safeBottom, { size: story ? 208 : 168, pill }),
            top = story ? safeTop - 60 : 56,
            pictures = c.more?.length > 1 ? c.more : [c.pic],
            ratios = pictures.map((image) => size(image)[0] / size(image)[1]);
        mosaic(ratios, W - 2 * M, L.top - 46 - top, 16).forEach((at, i) =>
            mount(g, pictures[i], { ...at, x: at.x + M, y: at.y + top }, 12, pictures[i] === c.pic ? c.view : undefined, 0.2),
        );
        L.draw(t.ink);
    },
};

/** Fonts the styles and types above need beside the engine's own: fetched after the first drawing */
export const FONTS = ['400 40px "Bebas Neue Picture"'];
