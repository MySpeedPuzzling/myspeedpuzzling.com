// The month recap's pages (docs/features/month-recap.md): page types x looks, and one layer that runs through all the pages.
// Drawn with the picture engine's hand (engine.js). No words here: every text is in the facts the server sends
// (MonthRecapFacts), already in the player's language with its plurals.
import {
    CORAL, FORMATS, HAND, INK, RUBIK, block, contain, cover as paint, fit, fmt, font, hsl, mk, noShadow, palette as coloursOf, rr, scratch, shadow, signature, size,
} from './engine.js';

// Every picture of a page is drawn, or gives its colours, through these two: usedBy() listens here
let used = null;
const cover = (g, image, ...rest) => {
    used?.add(image);
    paint(g, image, ...rest);
};
const palette = (image) => {
    used?.add(image);

    return coloursOf(image);
};

const NAVY = '#1c2333',
    // What phones and computers have themselves, with figures of one height
    SERIF = 'Baskerville, "Palatino Linotype", Palatino, "Times New Roman", "Hiragino Mincho ProN", "Noto Serif JP", "Yu Mincho", serif',
    MONO = '"Courier Prime", "Hiragino Sans", "Noto Sans JP", "Noto Sans CJK JP", "Yu Gothic", monospace';
const FONTS = ['900 40px "Rubik Picture"', '400 40px "Courier Prime"', '700 40px "Courier Prime"'];
const THEMES = ['covers', 'light', 'night', 'coral', 'winter'];
const MAX_PAGES = 10;
// A month without a single picture
const NO_PICTURE = { deep: 'hsla(222,40%,18%,1)', mid: 'hsla(222,40%,40%,1)', pale: 'hsla(4,70%,94%,1)', hues: [{ h: 4, s: 70 }] };

// The same "chance" every time, so a page looks the same in the preview and in the file
const random = (seed) => {
    let q = (seed * 7919 + 13) % 2147483647;

    return () => (q = (q * 16807) % 2147483647) / 2147483647;
};
const turned = (g, x, y, angle, draw) => {
    g.save();
    g.translate(x, y);
    g.rotate(angle);
    draw();
    g.restore();
};
const ratio = (image) => {
    const [w, h] = size(image);

    return Math.max(0.62, Math.min(1.7, w / h));
};

// Whole pictures in even rows, nothing cropped more than a few per cent
function rows(images, W, H, gap) {
    if (images.length === 0) {
        return [];
    }

    const ratios = images.map((image) => {
        const [w, h] = size(image);

        return Math.max(0.6, Math.min(1.75, w / h));
    });
    const sum = ratios.reduce((a, b) => a + b, 0);
    let best = null;

    for (let n = 1; n <= Math.min(12, images.length); n++) {
        const target = sum / n,
            list = [[]];
        let s = 0;
        ratios.forEach((a, i) => {
            if (list.length < n && s + a / 2 > target * list.length - 1e-6 && list[list.length - 1].length) list.push([]);
            list[list.length - 1].push(i);
            s += a;
        });
        const heights = list.map((r) => (W - gap * (r.length - 1)) / r.reduce((a, i) => a + ratios[i], 0));
        // The gaps alone are wider than the page: so many pictures need more rows
        if (Math.min(...heights) <= 0) continue;
        const total = heights.reduce((a, b) => a + b, 0) + gap * (list.length - 1),
            off = Math.abs(Math.log(total / H)) + (Math.max(...heights) / Math.min(...heights) - 1) * 0.25;
        if (!best || off < best.off) best = { off, list, heights, total };
    }

    const gaps = gap * (best.list.length - 1),
        k = Math.max(0.82, Math.min(1.22, (H - gaps) / (best.total - gaps))),
        used = best.heights.reduce((a, b) => a + b * k, 0) + gaps,
        q = Math.min(1, H / used),
        left = (W - W * q) / 2,
        out = [];
    let y = Math.max(0, (H - used * q) / 2);
    best.list.forEach((r, j) => {
        let x = 0;
        const h = best.heights[j] * k;
        r.forEach((i) => {
            const w = best.heights[j] * ratios[i];
            out.push([i, left + x * q, y, w * q, h * q]);
            x += w + gap;
        });
        y += (h + gap) * q;
    });

    return out;
}

function snow(g, W, H, c) {
    const r = random(c.i + 77);
    g.fillStyle = '#fff';
    for (let i = 0; i < 70; i++) {
        g.globalAlpha = 0.12 + r() * 0.4;
        g.beginPath();
        g.arc(r() * W, r() * H, 2 + r() * 7, 0, 7);
        g.fill();
    }
    g.globalAlpha = 1;
}

/**
 * The month's name in letters as high as the strip and as wide as all the pages, each cut out of one of the player's puzzles.
 * A short name ("MAY", "12月") is written again rather than stretched. `left` is where this page starts in the whole strip.
 */
function letters(g, word, pictures, { width, total = width, left = 0, y = 0, height, colour, scale = 1, aside: canvasOf = scratch }) {
    g.save();
    g.font = font(900, 400);
    const gap = 26,
        M = 40,
        chars = [...word].map((l) => {
            const m = g.measureText(l);

            return { l, w: m.actualBoundingBoxLeft + m.actualBoundingBoxRight || m.width, a: m.actualBoundingBoxAscent, b: m.actualBoundingBoxLeft, d: m.actualBoundingBoxDescent };
        });
    g.restore();
    // Each as high as the strip: the accent of an "É" makes that letter alone lower, not all the others
    const once = chars.reduce((a, x) => a + x.w, 0),
        tall = Math.max(...chars.map((x) => x.a + x.d)),
        times = Math.max(1, Math.round((total - 2 * M) / (((once * height) / tall + gap * chars.length) * 1.45))),
        all = Array.from({ length: times }, () => chars).flat(),
        sx = (total - 2 * M - gap * (all.length - 1) - 2 * gap * (times - 1)) / (once * times);
    let x = M - left;

    all.forEach((l, k) => {
        if (k && k % chars.length === 0) x += 2 * gap;
        const w = l.w * sx,
            sy = height / (l.a + l.d || 1);

        if (x < width && x + w > 0) {
            const aside = canvasOf(width * scale, (height + 8) * scale),
                z = aside.getContext('2d');
            z.setTransform(scale, 0, 0, scale, 0, 0);
            z.save();
            z.translate(x + l.b * sx, height - l.d * sy);
            z.scale(sx, sy);
            z.font = font(900, 400);
            z.textBaseline = 'alphabetic';
            z.textAlign = 'left';
            z.fillStyle = colour;
            z.fillText(l.l, 0, 0);
            z.restore();

            if (pictures.length) {
                z.globalCompositeOperation = 'source-in';
                cover(z, pictures[k % pictures.length], x, 0, w, height + 8);
                z.globalCompositeOperation = 'destination-in';
                z.fillRect(x, 0, w, height + 8);
                z.globalCompositeOperation = 'source-over';
            }

            g.drawImage(aside, 0, y, width, height + 8);
        }

        x += w + gap;
    });
}

// ---------- four looks: ground, type, how a picture is mounted, the layer that runs through all the pages
const LOOKS = {
    clean: {
        title: RUBIK, weight: 700, figures: RUBIK, figuresWeight: 800, scale: 1, gap: 16,
        colours(theme, p) {
            return {
                covers: { bg: p.deep, bg2: p.mid, ink: '#fff', soft: 'rgba(255,255,255,.16)' },
                light: { bg: '#fff', bg2: '#fff1f1', ink: INK, soft: '#f3f5f9' },
                night: { bg: NAVY, bg2: '#2b3650', ink: '#fff', soft: 'rgba(255,255,255,.12)' },
                coral: { bg: CORAL, bg2: '#ff8f86', ink: '#2a1015', soft: 'rgba(255,255,255,.34)' },
                winter: { bg: '#12304a', bg2: '#2f6c8f', ink: '#fff', soft: 'rgba(255,255,255,.15)', snow: true },
            }[theme];
        },
        ground(g, W, H, t, c) {
            const gradient = g.createLinearGradient(-c.i * W, 0, (c.n - c.i) * W, H);
            gradient.addColorStop(0, t.bg2);
            gradient.addColorStop(0.55, t.bg);
            gradient.addColorStop(1, t.bg2);
            g.fillStyle = gradient;
            g.fillRect(0, 0, W, H);
            if (t.snow) snow(g, W, H, c);
        },
        mount(g, image, x, y, w, h) {
            g.save();
            rr(g, x, y, w, h, 18);
            g.clip();
            cover(g, image, x, y, w, h);
            g.restore();
        },
        strip(c, W, h) {
            const sum = c.flow.reduce((a, image) => a + ratio(image), 0),
                total = W * c.n;
            let times = 1;
            while (total / (sum * times) > h) times++;
            const one = total / (sum * times),
                lines = one < h * 0.42 ? 2 : 1;

            return { times, lines, h: Math.min(h, lines === 2 ? one * 4 + 12 : one) };
        },
        along(g, W, H, t, c, y, h) {
            const { times, lines } = this.strip(c, W, h),
                all = Array.from({ length: times }, () => c.flow).flat(),
                gap = 12,
                per = Math.ceil(all.length / lines);
            for (let r = 0; r < lines; r++) {
                const row = all.slice(r * per, r * per + per),
                    high = (h - gap * (lines - 1)) / lines,
                    q = (W * c.n - gap * (row.length - 1)) / row.reduce((a, image) => a + ratio(image), 0),
                    top = y + r * (high + gap);
                let x = -c.i * W;
                for (const image of row) {
                    const w = ratio(image) * q;
                    if (x < W && x + w > 0) {
                        g.save();
                        rr(g, x, top, w, high, 14);
                        g.clip();
                        cover(g, image, x, top, w, high);
                        g.restore();
                    }
                    x += w + gap;
                }
            }
        },
    },
    scrap: {
        title: HAND, weight: 700, figures: HAND, figuresWeight: 700, scale: 1.5, gap: 30,
        colours(theme, p) {
            const base = { ink: '#2f3442', soft: '#fff', notes: ['#ffe7a3', '#ffc9c4', '#c9e8d4', '#cfe0f7', '#f3d7ee', '#ffdcb8'] };

            return {
                covers: { ...base, bg: p.pale },
                light: { ...base, bg: '#f7f1e6' },
                night: { ...base, bg: '#23262f', ink: '#fff' },
                coral: { ...base, bg: '#ffd9d4' },
                winter: { ...base, bg: '#dcebf2', snow: true },
            }[theme];
        },
        ground(g, W, H, t, c) {
            g.fillStyle = t.bg;
            g.fillRect(0, 0, W, H);
            const r = random(c.i + 3);
            g.fillStyle = t.ink;
            for (let i = 0; i < 420; i++) {
                g.globalAlpha = 0.02 + r() * 0.045;
                const x = r() * W,
                    y = r() * H;
                g.fillRect(x, y, 2 + r() * 10, 1.5);
            }
            g.globalAlpha = 1;
            if (t.snow) snow(g, W, H, c);
        },
        mount(g, image, x, y, w, h, t, o = {}) {
            const r = random(Math.round(x + y + w)),
                angle = (o.flat ? 0.004 : 0.014) * (r() > 0.5 ? 1 : -1) * (1 + r()),
                b = Math.min(18, w * 0.035);
            turned(g, x + w / 2, y + h / 2, angle, () => {
                shadow(g, 26, 10, 'rgba(30,26,20,.28)');
                g.fillStyle = '#fffefb';
                g.fillRect(-w / 2, -h / 2, w, h);
                noShadow(g);
                cover(g, image, -w / 2 + b, -h / 2 + b, w - 2 * b, h - 2 * b);
                if (!o.plain) {
                    g.fillStyle = ['rgba(254,105,106,.6)', 'rgba(120,180,170,.6)', 'rgba(240,190,90,.65)'][Math.floor(r() * 3)];
                    turned(g, (r() - 0.5) * w * 0.3, -h / 2, (r() - 0.5) * 0.14, () => g.fillRect(-58, -17, 116, 34));
                }
            });
        },
        along(g, W, H, t, c, y, h) {
            const step = W * 0.4,
                top = y + 18,
                sag = 26,
                high = h - 70,
                left = c.i * W,
                string = (x) => top + Math.abs(Math.sin((x / step) * Math.PI)) * sag;
            g.strokeStyle = t.ink;
            g.globalAlpha = 0.55;
            g.lineWidth = 3.5;
            g.beginPath();
            for (let x = -10; x <= W + 10; x += 12) g.lineTo(x, string(x + left));
            g.stroke();
            g.globalAlpha = 1;
            for (let k = Math.max(0, Math.floor(left / step) - 1); k <= Math.ceil((left + W) / step) + 1; k++) {
                const image = c.flow[k % c.flow.length],
                    x = (k + 0.5) * step - left,
                    r = random(k + 5),
                    R = ratio(image),
                    w = Math.min(step - 34, high * 0.86 * R + 24),
                    inner = Math.min(high - 54, (w - 24) / R);
                turned(g, x, string(x + left) - 6, (r() - 0.5) * 0.075, () => {
                    shadow(g, 22, 9, 'rgba(30,26,20,.28)');
                    g.fillStyle = '#fffefb';
                    g.fillRect(-w / 2, 8, w, inner + 54);
                    noShadow(g);
                    cover(g, image, -w / 2 + 12, 20, w - 24, inner);
                    g.fillStyle = '#c99a5b';
                    rr(g, -8, -14, 16, 44, 4);
                    g.fill();
                    g.fillStyle = 'rgba(0,0,0,.18)';
                    g.fillRect(-8, 6, 16, 4);
                });
            }
        },
    },
    gallery: {
        title: SERIF, weight: 400, figures: SERIF, figuresWeight: 400, scale: 1, gap: 40,
        colours(theme, p) {
            const base = { ink: '#23262e', soft: '#fff', frame: '#2a2622' };

            return {
                covers: { ...base, bg: p.deep, ink: '#fff', frame: '#d9b777' },
                light: { ...base, bg: '#f1eee8' },
                night: { ...base, bg: '#1d222c', ink: '#fff', frame: '#d9b777' },
                coral: { ...base, bg: '#b93f43', ink: '#fff', frame: '#fff' },
                winter: { ...base, bg: '#24485f', ink: '#fff', frame: '#e9eef2' },
            }[theme];
        },
        ground(g, W, H, t, c) {
            g.fillStyle = t.bg;
            g.fillRect(0, 0, W, H);
            const gradient = g.createLinearGradient(0, 0, 0, H);
            gradient.addColorStop(0, 'rgba(255,255,255,.10)');
            gradient.addColorStop(0.5, 'rgba(255,255,255,0)');
            gradient.addColorStop(1, 'rgba(0,0,0,.10)');
            g.fillStyle = gradient;
            g.fillRect(0, 0, W, H);
            const floor = c.foot - 52;
            g.fillStyle = t.ink === '#fff' ? 'rgba(0,0,0,.26)' : '#d8cdbd';
            g.fillRect(0, floor, W, H - floor);
            g.fillStyle = t.ink === '#fff' ? 'rgba(255,255,255,.20)' : '#fff';
            g.fillRect(0, floor - 12, W, 12);
        },
        mount(g, image, x, y, w, h, t) {
            const f = Math.max(7, Math.min(16, w * 0.022)),
                p = f + Math.max(8, Math.min(34, w * 0.045));
            shadow(g, 34, 18, 'rgba(0,0,0,.36)');
            g.fillStyle = t.frame;
            g.fillRect(x, y, w, h);
            noShadow(g);
            g.fillStyle = '#fbfaf7';
            g.fillRect(x + f, y + f, w - 2 * f, h - 2 * f);
            cover(g, image, x + p, y + p, w - 2 * p, h - 2 * p);
            g.strokeStyle = 'rgba(0,0,0,.18)';
            g.lineWidth = 1.5;
            g.strokeRect(x + p, y + p, w - 2 * p, h - 2 * p);
        },
        along(g, W, H, t, c, y, h) {
            const gap = 46;
            let x = -c.i * W - 120;
            for (let k = 0; x < W; k++) {
                const image = c.flow[k % c.flow.length],
                    high = h * (0.72 + random(k + 11)() * 0.26),
                    w = (high - 70) * ratio(image) + 70;
                if (x + w > 0) this.mount(g, image, x, y + (h - high) / 2, w, high, t);
                x += w + gap;
            }
        },
    },
    big: {
        title: RUBIK, weight: 900, figures: RUBIK, figuresWeight: 900, scale: 1, gap: 16,
        colours(theme, p) {
            return {
                covers: { bg: p.pale, ink: p.deep, soft: 'rgba(255,255,255,.7)', accent: p.deep, onAccent: '#fff' },
                light: { bg: '#fff', ink: INK, soft: '#f3f5f9', accent: CORAL, onAccent: '#2a1015' },
                night: { bg: '#141925', ink: '#fff', soft: 'rgba(255,255,255,.12)', accent: CORAL, onAccent: '#2a1015' },
                coral: { bg: CORAL, ink: '#2a1015', soft: 'rgba(255,255,255,.34)', accent: '#2a1015', onAccent: '#fff' },
                winter: { bg: '#e3f0f6', ink: '#12304a', soft: 'rgba(255,255,255,.75)', accent: '#12304a', onAccent: '#fff' },
            }[theme];
        },
        ground(g, W, H, t) {
            g.fillStyle = t.bg;
            g.fillRect(0, 0, W, H);
        },
        mount(g, image, x, y, w, h) {
            cover(g, image, x, y, w, h);
        },
        along(g, W, H, t, c, y, h) {
            letters(g, c.facts.word, c.covers, { width: W, total: W * c.n, left: c.i * W, y, height: h, colour: t.accent, scale: c.scale });
        },
    },
};

// ---------- pages: draw(g, box, t, c); c.hit(kind, x, y, w, h) tells the editor what was drawn where
function heading(g, c, t, b, text, max = 104, lines = 2) {
    const L = c.L,
        f = block(g, text, b.w, max * L.scale, L.weight, lines, L.title, 44);
    g.fillStyle = t.ink;
    g.textAlign = 'left';
    g.font = font(L.weight, f.size, L.title);
    f.lines.forEach((l, i) => g.fillText(l, b.x - 2, b.y + f.size * 0.76 + i * f.lh * 0.94));
    const h = f.size * 0.8 + (f.lines.length - 1) * f.lh * 0.94;
    c.hit('text', b.x, b.y, b.w, h + 10);

    return b.y + h;
}

function small(g, c, t, text, x, y, w, s = 40, alpha = 0.86, lines = 2) {
    const hand = c.L.title === HAND,
        family = hand ? HAND : RUBIK,
        weight = hand ? 500 : 400,
        f = block(g, text, w, hand ? s * 1.35 : s, weight, lines, family, 22);
    g.fillStyle = t.ink;
    g.globalAlpha = alpha;
    g.textAlign = 'left';
    g.font = font(weight, f.size, family);
    f.lines.forEach((l, i) => g.fillText(l, x, y + f.size * 0.8 + i * f.lh));
    g.globalAlpha = 1;

    return y + f.lines.length * f.lh;
}

function grid(g, c, t, images, b, gap) {
    if (images.length === 1) {
        const [w, h] = contain(images[0], b.w, b.h),
            x = b.x + (b.w - w) / 2,
            y = b.y + (b.h - h) / 2;
        c.L.mount(g, images[0], x, y, w, h, t);
        c.hit('photo', x, y, w, h);

        return;
    }

    rows(images, b.w, b.h, gap).forEach(([i, x, y, w, h]) => {
        c.L.mount(g, images[i], b.x + x, b.y + y, w, h, t);
        c.hit('photo', b.x + x, b.y + y, w, h);
    });
}

/** One picture as big as it goes, its puzzle beside it when it is tall, else below */
function onePicture(g, b, t, c, title) {
    const y = heading(g, c, t, b, c.page.text ?? title) + 34,
        [image] = c.pictures();

    if (!image) {
        return;
    }

    const solve = c.solveOf(0),
        family = c.L.title,
        weight = family === SERIF ? 400 : 600,
        H = b.y + b.h - y,
        [w0, h0] = contain(image, b.w, H),
        beside = w0 < b.w * 0.62,
        about = solve ? [solve.brand, solve.pieces, c.show.times && solve.seconds ? fmt(solve.seconds) : null].filter(Boolean) : [],
        room = beside ? b.w - w0 - 44 : b.w,
        name = solve ? block(g, solve.puzzle, room, family === HAND ? 72 : 54, weight, beside ? 5 : 2, family, 28) : null,
        below = name && !beside ? name.lines.length * name.lh + 76 : 0,
        [w, h] = beside ? [w0, h0] : contain(image, b.w, H - below),
        x = beside || w > b.w * 0.9 || family !== HAND ? b.x : b.x + (b.w - w) / 2;
    c.L.mount(g, image, x, y, w, h, t);
    c.hit('photo', x, y, w, h);

    if (!name) {
        return;
    }

    const X = beside ? b.x + w + 44 : b.x;
    let Y = beside ? y + h - name.lines.length * name.lh - about.length * 46 - 10 : y + h + 30;
    g.fillStyle = t.ink;
    g.textAlign = 'left';
    g.font = font(weight, name.size, family);
    name.lines.forEach((l, i) => g.fillText(l, X, Y + name.size * 0.8 + i * name.lh));
    Y += name.lines.length * name.lh + 8;

    for (const line of beside ? about : [about.join(' · ')]) {
        small(g, c, t, line, X, Y, room, 36, 0.86, 1);
        Y += 46;
    }
}

function cell(g, c, t, stat, x, y, w, h, i, alone) {
    const L = c.L,
        hand = L.title === HAND,
        family = hand ? HAND : RUBIK,
        weight = hand ? 500 : 400,
        // The comma of a serif hangs low
        under = L.title === SERIF ? 30 : 18;
    const write = (ink, left, room) => {
        const z = fit(g, stat.value, room, Math.min(h * (hand ? 0.74 : 0.52), hand ? 210 : 190), L.figuresWeight, L.figures),
            label = block(g, stat.label, room, Math.min(hand ? 50 : 36, h * 0.16), weight, 2, family, 20),
            top = y + (h - (z * 0.72 + under + label.lines.length * label.lh)) / 2;
        g.fillStyle = ink;
        g.textAlign = 'left';
        g.font = font(L.figuresWeight, z, L.figures);
        g.fillText(stat.value, left - z * 0.02, top + z * 0.72);
        g.globalAlpha = 0.86;
        g.font = font(weight, label.size, family);
        label.lines.forEach((s, k) => g.fillText(s, left, top + z * 0.72 + under + label.size * 0.85 + k * label.lh));
        g.globalAlpha = 1;
    };

    if (hand) {
        turned(g, x + w / 2, y + h / 2, [-0.016, 0.013, 0.01, -0.012, 0.016, -0.01][i % 6], () => {
            g.translate(-x - w / 2, -y - h / 2);
            shadow(g, 22, 9, 'rgba(30,26,20,.24)');
            g.fillStyle = t.notes[i % 6];
            g.fillRect(x, y, w, h);
            noShadow(g);
            write('#2f3442', x + 34, w - 68);
        });
    } else if (c.look === 'gallery') {
        shadow(g, 22, 10, 'rgba(0,0,0,.26)');
        g.fillStyle = '#fff';
        g.fillRect(x, y, w, h);
        noShadow(g);
        g.strokeStyle = 'rgba(0,0,0,.1)';
        g.lineWidth = 1.5;
        g.strokeRect(x, y, w, h);
        write('#23262e', x + 36, w - 72);
    } else if (c.look === 'big') {
        const dark = (i + (i >> 1)) % 2 === 1,
            coloured = c.theme === 'covers' || c.theme === 'light',
            p = coloured && c.covers.length ? palette(c.covers[i % c.covers.length]) : NO_PICTURE,
            hue = p.hues[0];
        g.fillStyle = coloured ? (dark ? p.deep : hsl(hue.h, Math.min(82, Math.max(50, hue.s)), 80)) : dark ? t.accent : t.soft;
        g.fillRect(x, y, w, h);
        write(coloured ? (dark ? '#fff' : NAVY) : dark ? t.onAccent : t.ink, x + 32, w - 64);
    } else if (alone) {
        write(t.ink, x, w);
    } else {
        g.fillStyle = t.soft;
        rr(g, x, y, w, h, 28);
        g.fill();
        write(t.ink, x + 32, w - 64);
    }
}

const statsLine = (g, c, t, b, y, s) => {
    const line = c.stats().map((stat) => stat.line).join(' · ');

    if (!line) {
        return y;
    }

    const end = small(g, c, t, line, b.x, y, b.w, s) + 8;
    c.hit('stats', b.x, y, b.w, end - y);

    return end;
};

const PAGES = {
    cover: {
        pictures: 2, max: 3, stats: ['puzzles', 'pieces'], maxStats: 3,
        text: (f, look) => (look === 'big' ? f.stats.puzzles.line : f.month),
        draw(g, b, t, c) {
            const big = c.look === 'big';
            let y = heading(g, c, t, b, c.page.text ?? this.text(c.facts, c.look), 190, 1) + (big && !c.page.text ? 50 : 22);
            y = small(g, c, t, big ? c.facts.title : c.facts.words.inPuzzles, b.x, y, b.w, 54, 0.9) + 2;
            y = statsLine(g, c, t, b, y, 40);
            const images = c.pictures();
            if (images.length) grid(g, c, t, images, { x: b.x, y: y + 24, w: b.w, h: b.y + b.h - y - 24 }, 22);
        },
    },
    numbers: {
        stats: ['puzzles', 'pieces', 'hours', 'days'], maxStats: 6,
        text: (f) => f.words.numbers,
        draw(g, b, t, c) {
            const list = c.stats(),
                n = list.length,
                y = heading(g, c, t, b, c.page.text ?? this.text(c.facts), n > 4 ? 84 : 96, 1) + 34,
                H = b.y + b.h - y,
                two = n > 3,
                lines = two ? Math.ceil(n / 2) : n,
                gap = 22,
                high = Math.min(two ? 330 : 300, (H - gap * (lines - 1)) / lines),
                off = Math.max(0, H - lines * high - gap * (lines - 1)) / 2,
                half = (b.w - gap) / 2;
            list.forEach((stat, i) => {
                const wide = !two || (i === n - 1 && n % 2 === 1),
                    x = b.x + (two ? i % 2 : 0) * (half + gap),
                    top = y + off + (two ? Math.floor(i / 2) : i) * (high + gap),
                    w = wide ? b.w : half;
                c.hit('stats', x, top, w, high);
                cell(g, c, t, stat, x, top, w, high, i, !two);
            });
        },
    },
    moments: {
        text: (f) => f.words.moments,
        when: (f) => f.moments.length > 1,
        draw(g, b, t, c) {
            const y = heading(g, c, t, b, c.page.text ?? this.text(c.facts), 96, 1) + 34,
                // "My times" off: none of them, here too
                list = c.facts.moments.filter((moment) => c.show.times || !moment.time),
                gap = 18,
                H = b.y + b.h - y,
                high = Math.min(220, (H - gap * (list.length - 1)) / list.length),
                off = Math.max(0, (H - high * list.length - gap * (list.length - 1)) / 2),
                pictured = list.some((moment) => c.coverOfSolve(moment.solve));
            list.forEach((moment, i) => {
                const top = y + off + i * (high + gap),
                    image = c.coverOfSolve(moment.solve);
                if (image) c.L.mount(g, image, b.x, top, Math.min(high * 1.3, high * ratio(image) * 1.02), high, t, { plain: true });
                const X = b.x + (pictured ? high * 1.34 + 30 : 0),
                    w = b.x + b.w - X,
                    z = fit(g, moment.big, w, Math.min(82, high * 0.44) * (c.L.scale > 1 ? 1.25 : 1), c.L.figuresWeight, c.L.figures);
                g.fillStyle = t.ink;
                g.textAlign = 'left';
                g.font = font(c.L.figuresWeight, z, c.L.figures);
                g.fillText(moment.big, X, top + high * 0.48);
                small(g, c, t, moment.text, X, top + high * 0.48 + 14, w, Math.min(38, high * 0.18), 0.88);
            });
        },
    },
    favourite: {
        pictures: 1, max: 1,
        text: (f) => (f.solves.length === 1 ? f.words.mine : f.words.favourite),
        when: (f, lib) => lib.covers.length + lib.photos.length > 0,
        draw(g, b, t, c) {
            onePicture(g, b, t, c, this.text(c.facts));
        },
    },
    tough: {
        pictures: 1, max: 1,
        text: (f) => f.words.tough,
        when: (f, lib) => lib.covers.length > 2 && lib.tough !== null,
        draw(g, b, t, c) {
            onePicture(g, b, t, c, this.text(c.facts));
        },
    },
    photos: {
        pictures: 4, max: 9,
        text: () => '',
        when: (f, lib) => lib.covers.length + lib.photos.length > 0,
        draw(g, b, t, c) {
            const y = c.page.text ? heading(g, c, t, b, c.page.text, 84, 2) + 30 : b.y,
                images = c.pictures();
            if (images.length) grid(g, c, t, images, { x: b.x, y, w: b.w, h: b.y + b.h - y }, c.L.gap);
        },
    },
    wall: {
        stats: ['puzzles', 'pieces', 'hours'], maxStats: 3,
        text: (f) => f.title,
        when: (f, lib) => lib.covers.length > 0,
        draw(g, b, t, c) {
            const y = statsLine(g, c, t, b, heading(g, c, t, b, c.page.text ?? this.text(c.facts), 112, 1) + 20, 42) + 18,
                n = c.covers.length;
            rows(c.covers, b.w, b.y + b.h - y, c.look === 'gallery' ? (n > 40 ? 10 : 20) : n > 24 ? 8 : 14).forEach(([i, x, top, w, h]) => {
                c.L.mount(g, c.covers[i], b.x + x, y + top, w, h, t, { plain: n > 9, flat: true });
            });
        },
    },
    calendar: {
        text: (f) => f.title,
        when: (f) => new Set(f.solves.map((solve) => solve.day).filter(Boolean)).size > 1,
        draw(g, b, t, c) {
            const { offset, days, weekdays } = c.facts.calendar,
                gap = 10,
                w = (b.w - 6 * gap) / 7,
                weeks = Math.ceil((offset + days) / 7),
                paper = c.look === 'gallery' || c.look === 'scrap',
                radius = { clean: 14, big: 0 }[c.look] ?? 4,
                perDay = new Map();
            let y = heading(g, c, t, b, c.page.text ?? this.text(c.facts), 100, 1) + 34;
            c.facts.solves.forEach((solve, i) => {
                if (solve.day) perDay.set(solve.day, [...(perDay.get(solve.day) ?? []), i]);
            });
            g.fillStyle = t.ink;
            g.textAlign = 'center';
            g.font = font(500, 28);
            g.globalAlpha = 0.75;
            weekdays.forEach((letter, i) => g.fillText(letter, b.x + i * (w + gap) + w / 2, y + 24));
            g.globalAlpha = 1;
            y += 44;
            const h = Math.min(w * 1.3, (b.y + b.h - y - gap * (weeks - 1)) / weeks);
            for (let day = 1; day <= days; day++) {
                const k = offset + day - 1,
                    x = b.x + (k % 7) * (w + gap),
                    top = y + Math.floor(k / 7) * (h + gap),
                    solves = perDay.get(day) ?? [],
                    image = solves.map((i) => c.coverOfSolve(i)).find(Boolean);
                g.save();
                rr(g, x, top, w, h, radius);
                g.clip();
                if (image) cover(g, image, x, top, w, h);
                else {
                    g.globalAlpha = solves.length ? 1 : paper ? 0.12 : 1;
                    g.fillStyle = solves.length ? CORAL : paper ? t.ink : t.soft;
                    g.fillRect(x, top, w, h);
                }
                g.restore();
                g.textAlign = 'center';
                if (!image) {
                    g.fillStyle = solves.length ? '#2a1015' : t.ink;
                    g.globalAlpha = solves.length ? 1 : 0.6;
                    g.font = font(solves.length ? 600 : 400, 30);
                    g.fillText(String(day), x + w / 2, top + h / 2 + 10);
                    g.globalAlpha = 1;
                }
                if (solves.length > 1) {
                    g.fillStyle = image ? CORAL : '#fff';
                    g.beginPath();
                    g.arc(x + w - 24, top + h - 24, 21, 0, 7);
                    g.fill();
                    g.fillStyle = '#2a1015';
                    g.font = font(700, 25);
                    g.fillText(String(solves.length), x + w - 24, top + h - 15);
                }
            }
            g.textAlign = 'left';
        },
    },
    receipt: {
        draw(g, b, t, c) {
            const { receipt, solves, stats, title } = c.facts,
                w = Math.min(b.w, 820),
                x = b.x + (b.w - w) / 2,
                P = 48,
                head = 226,
                tail = 220,
                line = Math.min(66, Math.max(40, (b.h - head - tail) / Math.max(3, Math.min(solves.length, 13)))),
                fits = Math.max(1, Math.floor((b.h - head - tail) / line)),
                cut = solves.length > fits,
                n = cut ? fits - 1 : solves.length,
                h = head + tail + (cut ? fits : n) * line,
                y = b.y + (b.h - h) / 2,
                middle = x + w / 2,
                s = Math.min(34, line * 0.62);
            g.save();
            shadow(g, 50, 22, 'rgba(0,0,0,.32)');
            g.fillStyle = '#fffdf8';
            g.beginPath();
            g.moveTo(x, y);
            for (let i = 0; i <= 24; i++) g.lineTo(x + (w * i) / 24, y + (i % 2 ? 13 : 0));
            for (let i = 24; i >= 0; i--) g.lineTo(x + (w * i) / 24, y + h - (i % 2 ? 13 : 0));
            g.closePath();
            g.fill();
            g.restore();
            const ink = '#23262e';
            const centred = (text, top, big, weight = 400) => {
                g.fillStyle = ink;
                g.textAlign = 'center';
                g.font = font(weight, fit(g, text, w - 2 * P, big, weight, MONO, 16), MONO);
                g.fillText(text, middle, top);
            };
            const pair = (left, right, top, big, weight = 400) => {
                g.fillStyle = ink;
                g.textAlign = 'right';
                g.font = font(weight, big, MONO);
                g.fillText(right, x + w - P, top);
                const room = w - 2 * P - g.measureText(right).width - 24;
                g.textAlign = 'left';
                // A long name a little smaller, then cut: the lines of a receipt are of one size
                const size = fit(g, left, room, big, weight, MONO, big * 0.82);
                g.font = font(weight, size, MONO);
                let text = left;
                while (text.length > 2 && g.measureText(text).width > room) text = `${[...text].slice(0, text.endsWith('…') ? -2 : -1).join('').trimEnd()}…`;
                g.fillText(text, x + P, top);
            };
            const dashes = (top) => {
                g.setLineDash([12, 9]);
                g.strokeStyle = ink;
                g.lineWidth = 2;
                g.beginPath();
                g.moveTo(x + P, top);
                g.lineTo(x + w - P, top);
                g.stroke();
                g.setLineDash([]);
            };
            centred(receipt.title, y + 82, 52, 700);
            centred(title, y + 126, 31);
            if (c.show.name) centred(receipt.puzzler, y + 164, 31);
            dashes(y + 188);
            for (let i = 0; i < n; i++) {
                const solve = solves[i];
                pair(solve.puzzle, c.show.times && solve.seconds ? fmt(solve.seconds) : solve.pieces, y + head + i * line + s * 0.4, s);
            }
            if (cut) pair('…', `+ ${solves.length - n}`, y + head + n * line + s * 0.4, s);
            const d = y + h - tail + 4;
            dashes(d);
            pair(receipt.puzzles, stats.puzzles.value, d + 50, 36, 700);
            pair(receipt.pieces, stats.pieces.value, d + 94, 36, 700);
            centred(receipt.refunds, d + 148, 28);
            centred(receipt.thanks, d + 182, 28);
            g.textAlign = 'left';
        },
    },
    words: {
        text: (f) => f.words.next, long: true,
        draw(g, b, t, c) {
            const L = c.L,
                f = block(g, c.page.text ?? this.text(c.facts), b.w, 170 * (L.scale > 1 ? 1.25 : 1), L.weight, 6, L.title, 40),
                s = f.lines.length * f.lh > b.h ? (f.size * b.h) / (f.lines.length * f.lh) : f.size,
                high = s * 1.04,
                h = f.lines.length * high,
                y = b.y + Math.max(0, (b.h - h) / 2);
            g.fillStyle = t.ink;
            g.textAlign = 'left';
            g.font = font(L.weight, s, L.title);
            f.lines.forEach((l, i) => g.fillText(l, b.x - 2, y + s * 0.8 + i * high));
            c.hit('text', b.x, y, b.w, h);
        },
    },
};

// ---------- ready sets
const SETS = {
    letters: { look: 'big', theme: 'covers', flow: true, pages: (f) => (f.solves.length < 3 ? ['cover', 'favourite', 'receipt'] : ['cover', 'numbers', 'favourite', 'tough']) },
    story: { look: 'clean', theme: 'covers', flow: true, pages: (f) => (f.solves.length < 2 ? ['cover', 'favourite', 'words'] : ['cover', 'numbers', 'moments', 'favourite', 'words']) },
    album: { look: 'scrap', theme: 'light', flow: true, pages: (f) => (f.solves.length < 2 ? ['cover', 'favourite', 'words'] : ['cover', 'photos', 'favourite', 'numbers', 'words']) },
    show: { look: 'gallery', theme: 'night', flow: true, pages: (f) => (f.solves.length < 2 ? ['cover', 'favourite', 'words'] : ['cover', 'favourite', 'photos', 'numbers', 'words']) },
    one: { look: 'clean', theme: 'covers', flow: false, pages: (f) => [f.solves.length > 1 ? 'wall' : 'favourite'] },
};

const usable = (type, facts, lib) => !PAGES[type].when || PAGES[type].when(facts, lib);
const makePage = (type) => ({ type });
const makeSet = (key, facts, lib, format, show) => {
    const set = SETS[key],
        types = set.pages(facts).filter((type) => usable(type, facts, lib));

    return {
        key,
        look: set.look,
        theme: set.theme,
        flow: set.flow && (set.look === 'big' || facts.solves.length > 2),
        format,
        show: { ...show },
        // A month without pictures has no wall to show
        pages: (types.length ? types : ['numbers']).map(makePage),
    };
};
// "My times" off: these are not even offered
const TIMES = ['hours', 'fastest'];
const statsFor = (set, facts) => Object.keys(facts.stats).filter((key) => set.show.times || !TIMES.includes(key));
const statsOf = (set, page, facts) => {
    const offered = statsFor(set, facts),
        own = (page.type === 'cover' && set.look === 'big' ? ['pieces', 'hours'] : PAGES[page.type].stats) ?? [],
        chosen = (page.stats ?? own).filter((key) => offered.includes(key));

    // The page of numbers is never without one
    return chosen.length || page.type !== 'numbers' ? chosen : own.filter((key) => offered.includes(key));
};

/** The pictures of a page: the player's choice, else their own photos first and puzzles from a different place on each page */
function picturesOf(page, lib) {
    const { pictures = 0 } = PAGES[page.type],
        chosen = (page.pictures ?? []).filter((ref) => lib.picture(ref));

    // None of the chosen ones can be had: what the page would show by itself, never an empty one
    if (chosen.length) {
        return chosen;
    }

    // Its words say something about the puzzle: never any other
    if (page.type === 'tough' && lib.tough) {
        return [lib.tough];
    }

    const start = { favourite: 3, photos: 1 }[page.type] ?? 0,
        covers = lib.covers.map((_, k) => lib.covers[(k + start) % lib.covers.length]),
        // The favourite is not at the same time the one that fought back, while there is another
        others = page.type === 'favourite' && lib.tough ? covers.filter((ref) => !lib.samePuzzle(ref, lib.tough)) : covers;

    return (page.type === 'photos' || page.type === 'favourite' ? [...lib.photos, ...(others.length ? others : covers)] : covers).slice(0, pictures);
}

/** The refs of the pictures a set draws (or one page of it): drawn once very small, so it can never differ from the real thing */
function usedBy(set, facts, lib, only = null) {
    const canvas = document.createElement('canvas'),
        images = new Set();

    set.pages.forEach((page, i) => {
        if (only !== null && only !== i) return;
        used = images;
        try {
            renderPage(canvas, set, i, facts, lib, 0.05);
        } catch {
            // Told where the page itself is drawn
        } finally {
            used = null;
        }
    });

    const chosen = set.pages.flatMap((page) => page.pictures ?? []),
        // The colours come from the first
        first = set.theme === 'covers' ? lib.covers.slice(0, 1) : [];

    return [...new Set([...first, ...[...lib.covers, ...lib.photos, ...chosen].filter((ref) => images.has(lib.picture(ref)))])];
}

/** Whether a page shows its pictures big enough to need the large ones */
const showsBig = (page) => (PAGES[page.type].pictures ?? 0) > 0;

/**
 * Draws one page of a set. `lib`: covers and photos (lists of refs that can be had), tough (the ref of the slowest for its pieces, or null), samePuzzle(ref, ref), picture(ref, big), solve(ref) (index in
 * facts.solves), coverOfSolve(index) (a ref), colours (the picture the colours come from, or null).
 */
function renderPage(canvas, set, i, facts, lib, scale = 1) {
    const [W, H] = FORMATS[set.format],
        story = set.format === 'story',
        page = set.pages[i],
        L = LOOKS[set.look],
        width = Math.round(W * scale),
        height = Math.round(H * scale);
    if (canvas.width !== width) canvas.width = width;
    if (canvas.height !== height) canvas.height = height;
    const g = canvas.getContext('2d');
    g.setTransform(1, 0, 0, 1, 0, 0);
    g.clearRect(0, 0, width, height);
    g.scale(scale, scale);
    g.textBaseline = 'alphabetic';
    g.textAlign = 'left';
    g.globalAlpha = 1;
    noShadow(g);

    const hits = [],
        M = 72,
        // A story keeps its top and bottom free for the app's own buttons
        top = story ? 226 : 78,
        foot = H - (story ? 262 : 62),
        refs = picturesOf(page, lib),
        t = L.colours(set.theme, lib.colours ? palette(lib.colours) : NO_PICTURE),
        covers = lib.covers.map((ref) => lib.picture(ref)),
        c = {
            i, n: set.pages.length, page, facts, L, look: set.look, theme: set.theme, show: set.show, foot, covers, scale,
            flow: [...lib.photos.map((ref) => lib.picture(ref)), ...covers],
            hit: (kind, x, y, w, h) => hits.push({ kind, x, y, w, h }),
            pictures: () => refs.map((ref) => lib.picture(ref, scale > 0.3)),
            solveOf: (k) => facts.solves[lib.solve(refs[k])] ?? null,
            coverOfSolve: (index) => lib.picture(lib.coverOfSolve(index)),
            stats: () => statsOf(set, page, facts).map((key) => facts.stats[key]),
        };
    L.ground(g, W, H, t, c);

    const flows = set.flow && set.pages.length > 1 && (set.look === 'big' || c.flow.length > 0);
    let high = flows ? (story ? 430 : 370) : 0;
    if (high && L.strip) high = Math.max(190, L.strip(c, W, high).h);
    const bottom = foot - (set.look === 'gallery' ? 96 : 68),
        y = bottom - high;
    if (flows) L.along(g, W, H, t, c, y, high);
    PAGES[page.type].draw(g, { x: M, y: top, w: W - 2 * M, h: (flows ? y - 40 : bottom) - top }, t, c);

    signature(g, { d: facts, show: set.show }, M, foot, W - 2 * M, t.ink, 34, 0.92, { alone: 'center' });

    return { hits };
}

/** The colour button of a theme */
const groundOf = (look, theme, colours) => LOOKS[look].colours(theme, colours ? palette(colours) : NO_PICTURE).bg;

/**
 * The card on Home and the profile: the month's letters alone on a see-through ground. Its pictures come straight from the
 * image host: whatever canvas they touch can never be saved again, so none of them is the engine's shared one.
 */
function renderLetters(canvas, word, pictures, colour, width) {
    const W = 1080,
        H = 250,
        scale = Math.min(2, width / W);
    canvas.width = Math.round(W * scale);
    canvas.height = Math.round((H + 8) * scale);
    const g = canvas.getContext('2d');
    g.setTransform(scale, 0, 0, scale, 0, 0);
    letters(g, word, pictures, { width: W, height: H, colour, scale, aside: mk });
}

/** A grey stand-in of the right shape while a picture is on its way */
function placeholder(shape) {
    const canvas = mk(60 * Math.max(0.5, Math.min(2, shape || 1.4)), 60),
        g = canvas.getContext('2d');
    g.fillStyle = '#cfd6e1';
    g.fillRect(0, 0, canvas.width, canvas.height);

    return canvas;
}

export { FONTS, LOOKS, MAX_PAGES, PAGES, SETS, THEMES, groundOf, makePage, makeSet, picturesOf, placeholder, renderLetters, renderPage, showsBig, statsFor, statsOf, usable, usedBy };
