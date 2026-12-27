const CORAL = '#fe696a',
    INK = '#2b3445',
    NAVY = '#1c2333',
    // The page's own Rubik stops at bold - the editor's page declares the whole range of the same files. Japanese comes
    // from the phone: fonts with real bold weights first
    RUBIK = '"Rubik Picture", "Hiragino Sans", "Noto Sans JP", "Noto Sans CJK JP", "Yu Gothic", sans-serif',
    HAND = '"Caveat", "Hiragino Maru Gothic ProN", "Klee One", cursive',
    // High and narrow: a race number, a headline
    TALL = '"Bebas Neue Picture", "Hiragino Sans", "Noto Sans JP", "Noto Sans CJK JP", "Yu Gothic", sans-serif',
    // A book's letters (public/fonts/display/picture-serif-*): the same on every phone, Japanese from the phone
    SERIF = '"Picture Serif", "Hiragino Mincho ProN", "Noto Serif JP", "Yu Mincho", serif',
    TYPES = { modern: RUBIK, tall: TALL, serif: SERIF, hand: HAND };
// The letters the player chose for the picture being drawn (render) - back to Rubik as soon as it is drawn
let TYPE = RUBIK;
// The family of the time and of the puzzle's name. High letters are for these alone, small text in them cannot be read
const HEAD = 'head';
const FORMATS = { story: [1080, 1920], post: [1080, 1440], square: [1080, 1080] };
const SAFE = { story: [250, 280], post: [78, 78], square: [64, 64] };

// ---------- small helpers
// Without a family: the letters of this picture. Handwriting is small for its size, so it gets more of it
const font = (w, s, f) => {
    const chosen = f === HEAD ? TYPE : f || (TYPE === TALL ? RUBIK : TYPE);

    return `${w} ${(f && f !== HEAD) || TYPE !== HAND ? s : s * 1.18}px ${chosen}`;
};
const fmt = (s) => {
    const h = Math.floor(s / 3600),
        m = Math.floor((s % 3600) / 60),
        x = s % 60;
    return (h ? h + ':' + String(m).padStart(2, '0') : String(m)) + ':' + String(x).padStart(2, '0');
};
const mk = (w, h) => {
    const c = document.createElement('canvas');
    c.width = Math.max(1, Math.round(w));
    c.height = Math.max(1, Math.round(h));
    return c;
};
const rr = (g, x, y, w, h, r) => {
    g.beginPath();
    if (typeof g.roundRect === 'function') {
        g.roundRect(x, y, w, h, r);
        return;
    }
    // Safari before 16. No corner is larger than half a side, as there
    const c = Math.max(0, Math.min(r, w / 2, h / 2));
    g.moveTo(x + c, y);
    g.arcTo(x + w, y, x + w, y + h, c);
    g.arcTo(x + w, y + h, x, y + h, c);
    g.arcTo(x, y + h, x, y, c);
    g.arcTo(x, y, x + w, y, c);
    g.closePath();
};
function fit(g, text, max, size, weight, fam, min = 20) {
    while (size > min) {
        g.font = font(weight, size, fam);
        if (g.measureText(text).width <= max) break;
        size -= 2;
    }
    return size;
}
// Words stay whole; Japanese and Chinese have no spaces and may break anywhere - but a bracket stays with what it holds, and
// a closing mark never starts a line
const PARTS =
    /[「『（]*(?:[　-ヿ㐀-鿿＀-￯]|[^ 　-ヿ㐀-鿿＀-￯]+)[、。」』ー！）？]*| +/g;
function wrap(g, text, max, anywhere = false) {
    const out = [];
    let line = '';
    // A word longer than the line is parted only when nothing smaller is allowed any more
    const parts = (String(text).match(PARTS) || []).flatMap((part) => (anywhere && g.measureText(part).width > max ? [...part] : [part]));
    for (const part of parts) {
        if (line && part.trim() && g.measureText(line + part).width > max) {
            out.push(line);
            line = part;
        } else line += part;
    }
    if (line.trim()) out.push(line);
    return out.map((l) => l.trim().replace(/^· /, '').replace(/ ·$/, ''));
}
// a name is never cut: the size goes down until it fits the allowed lines
function block(g, text, max, size, weight, lines, fam = undefined, min = 30) {
    for (;;) {
        g.font = font(weight, size, fam);
        const l = wrap(g, text, max, size <= min);
        if ((l.length <= lines && l.every((x) => g.measureText(x).width <= max)) || size <= min)
            return { size, lines: l, lh: size * 1.14 };
        size -= 2;
    }
}
const hsl = (h, s, l, a = 1) => `hsla(${h},${s}%,${l}%,${a})`;
const size = (i) => [i.naturalWidth || i.width, i.naturalHeight || i.height];

function cover(g, img, x, y, w, h, view = {}) {
    const [iw, ih] = size(img),
        z = view.zoom || 1,
        s = Math.max(w / iw, h / ih) * z,
        dw = iw * s,
        dh = ih * s;
    const mx = (dw - w) / 2,
        my = (dh - h) / 2,
        dx = Math.max(-1, Math.min(1, view.x || 0)) * mx,
        dy = Math.max(-1, Math.min(1, view.y || 0)) * my;
    g.save();
    g.beginPath();
    g.rect(x, y, w, h);
    g.clip();
    g.imageSmoothingQuality = 'high';
    g.drawImage(img, x - mx + dx, y - my + dy, dw, dh);
    g.restore();
}
function contain(img, w, h) {
    const [iw, ih] = size(img),
        s = Math.min(w / iw, h / ih);
    return [iw * s, ih * s];
}
function shadow(g, blur, y, color) {
    g.shadowBlur = blur;
    g.shadowOffsetY = y;
    g.shadowColor = color;
}
const noShadow = (g) => {
    g.shadowBlur = 0;
    g.shadowOffsetY = 0;
    g.shadowColor = 'transparent';
};

// a soft enlarged copy without ctx.filter (Safari has none): shrink to a few pixels, then enlarge in steps
const blurCache = new WeakMap();
function blurred(img) {
    if (blurCache.has(img)) return blurCache.get(img);
    let c = mk(24, 32);
    cover(c.getContext('2d'), img, 0, 0, 24, 32);
    for (const [w, h] of [
        [60, 80],
        [150, 200],
        [360, 480],
    ]) {
        const n = mk(w, h),
            q = n.getContext('2d');
        q.imageSmoothingQuality = 'high';
        q.drawImage(c, 0, 0, w, h);
        c = n;
    }
    blurCache.set(img, c);
    return c;
}

// How much of a photo's foot is only the table, a part of its height and never more than a third. Snow, the sea and a night
// sky are as calm as a table, so calm is not enough: the table must also lie on both sides of the puzzle, and the puzzle must
// end above it in one straight edge. Whatever is not sure counts as the puzzle - then nothing is laid over the photo
const emptyCache = new WeakMap();
function emptyFoot(img) {
    if (emptyCache.has(img)) return emptyCache.get(img);
    const n = 192;
    // Halved step by step: in one step Safari leaves out most of the pixels, and the grain of a table looks rough
    // (None of them is emptied before the last one is read: Safari would draw it roughly again)
    const steps = [];
    let g;
    for (const side of [n * 4, n * 2, n]) {
        const c = mk(side, side);
        g = c.getContext('2d', { willReadFrequently: side === n });
        g.imageSmoothingQuality = 'high';
        g.drawImage(steps[steps.length - 1] ?? img, 0, 0, side, side);
        steps.push(c);
    }
    const part = tableUnder(g.getImageData(0, 0, n, n).data, n);
    steps.forEach((step) => {
        step.width = 0;
    });
    emptyCache.set(img, part);
    return part;
}
// `d` are the pixels of a photo drawn as a square of n x n. A table is seldom one colour: wood has its grain, also beside the
// puzzle, and the light changes across it. So each column is compared with the table below it, as finely as the grain allows
function tableUnder(d, n) {
    const soft = softened(d, n),
        at = (x, y) => (y * n + x) * 3,
        start = n - 2,
        stay = Math.round(n * 0.04),
        limit = Math.max(15, Math.min(34, grain(soft, n, Math.round(n * 0.9), start) * 3.2)),
        // Where every column leaves the table for good; a line of the grain is soon over
        ends = Array.from({ length: n }, (_, x) => {
            const table = [0, 1, 2].map((k) => (soft[at(x, start) + k] + soft[at(x, start - 3) + k] + soft[at(x, start - 6) + k]) / 3);
            let since = 0;
            for (let y = start - 1; y > n * 0.4; y--) {
                const i = at(x, y),
                    far = Math.max(...[0, 1, 2].map((k) => Math.abs(soft[i + k] - table[k])));
                since = far > limit ? since + 1 : 0;
                if (since >= stay) return y + stay - 1;
                if (far <= limit) for (let k = 0; k < 3; k++) table[k] += (soft[i + k] - table[k]) * 0.08;
            }
            return null;
        }),
        line = straightLine(ends, n);
    if (!line) return 0;
    const { first, last, slope, base } = line,
        lowest = Math.ceil(Math.max(base + slope * first, base + slope * last));
    // The table on both sides of the puzzle, and enough of it below
    if (first < n * 0.012 || n - 1 - last < n * 0.012 || n - lowest < n * 0.05) return 0;
    if ([first * 0.35, last + (n - 1 - last) * 0.65].some((x) => ends[Math.round(x)] !== null && ends[Math.round(x)] > lowest - n * 0.2)) return 0;
    if (cutBothWays(d, n, first, last, lowest + 4)) return 0;
    return Math.min(0.34, (n - 2 - lowestEdge(d, n, line, lowest)) / n);
}
const lightAt = (d, i) => 0.3 * d[i * 4] + 0.59 * d[i * 4 + 1] + 0.11 * d[i * 4 + 2];
// Every pixel with the two around it on each side: the noise of a camera goes, the edge of a puzzle stays
function softened(d, n) {
    const blur = (from, size, step, lineOf) => {
        const to = new Float32Array(n * n * 3);
        for (let a = 0; a < n; a++)
            for (let b = 0; b < n; b++)
                for (let k = 0; k < 3; k++) {
                    let [sum, of] = [0, 0];
                    for (let c = Math.max(0, b - 2); c <= Math.min(n - 1, b + 2); c++, of++) sum += from[(a * lineOf + c * step) * size + k];
                    to[(a * lineOf + b * step) * 3 + k] = sum / of;
                }
        return to;
    };
    return blur(blur(d, 4, 1, n), 3, n, 1);
}
// How much a column of the table itself goes up and down
function grain(soft, n, from, to) {
    let sum = 0;
    for (let x = 0; x < n; x++) {
        const column = Array.from({ length: to - from + 1 }, (_, i) => soft[((from + i) * n + x) * 3 + 1]),
            mean = column.reduce((a, b) => a + b) / column.length;
        sum += column.reduce((a, b) => a + (b - mean) ** 2, 0) / column.length;
    }
    return Math.sqrt(sum / n);
}
// The one line most columns end on: the lower edge of a puzzle, at least half the photo wide
function straightLine(ends, n) {
    const points = ends.map((y, x) => [x, y]).filter(([, y]) => y !== null);
    let best = null;
    for (let i = 0; i < points.length; i += 5)
        for (let j = points.length - 1; j > i && points[j][0] - points[i][0] >= n * 0.4; j -= 5) {
            const [[x1, y1], [x2, y2]] = [points[i], points[j]],
                slope = (y2 - y1) / (x2 - x1),
                base = y1 - slope * x1;
            if (Math.abs(slope) > 0.09) continue;
            const on = points.filter(([x, y]) => Math.abs(y - base - slope * x) <= 2);
            if (on.length > (best?.on.length ?? 0)) best = { slope, base, on };
        }
    if (!best) return null;
    const [first, last] = [best.on[0][0], best.on[best.on.length - 1][0]];
    return last - first >= n * 0.5 && best.on.length >= (last - first) * 0.8 ? { ...best, first, last } : null;
}
// The pieces of a puzzle are cut both ways, the grain of wood goes one way. A foot with both is a puzzle filling the photo;
// on a calm one a little grain across is allowed
function cutBothWays(d, n, first, last, from) {
    const rough = (line) => line.slice(1, -1).reduce((sum, v, i) => sum + Math.abs(v - (line[i] + line[i + 2]) / 2), 0) / (line.length - 2),
        rows = new Array(n - 1 - from).fill(0),
        columns = new Array(last - first + 1).fill(0);
    rows.forEach((_, y) => columns.forEach((__, x) => {
        const v = lightAt(d, (from + y) * n + first + x);
        rows[y] += v / columns.length;
        columns[x] += v / rows.length;
    }));
    const [less, more] = [rough(rows), rough(columns)].sort((a, b) => a - b);
    // In glaring white and in black the cuts cannot be seen, unless the grain of the table can
    const light = rows.reduce((sum, v) => sum + v, 0) / rows.length;
    if ((light < 40 || light > 236) && more < 0.22) return true;
    return less > 0.2 && less > more * 0.57 || less > 0.34 && (less > 0.55 || !calmFoot(d, n));
}
// The lowest fifth in squares of 4 x 4: no step between two of them
function calmFoot(d, n) {
    const m = n / 4,
        cell = (x, y, k) => {
            let sum = 0;
            for (let i = 0; i < 16; i++) sum += d[((y * 4 + (i >> 2)) * n + x * 4 + (i & 3)) * 4 + k] / 16;
            return sum;
        };
    for (let y = Math.ceil(m * 0.8); y < m; y++)
        for (let x = 1; x < m; x++)
            for (let k = 0; k < 3; k++) if (Math.max(Math.abs(cell(x, y, k) - cell(x - 1, y, k)), Math.abs(cell(x, y, k) - cell(x, y - 1, k))) > 12) return false;
    return true;
}
// A puzzle can end in the colour of its table, then the line found is inside it. Its true edge is as long as the puzzle and
// does not go on in the table beside it
function lowestEdge(d, n, { first, last, slope }, lowest) {
    const along = (y, from, to) => {
            let [sum, of] = [0, 0];
            for (let x = from; x <= to; x++, of++) sum += lightAt(d, Math.max(0, Math.min(n - 1, Math.round(y + slope * (x - (first + last) / 2)))) * n + x);
            return sum / of;
        },
        rows = Array.from({ length: Math.max(0, n - 6 - lowest) }, (_, i) => lowest + 3 + i),
        under = rows.map((y) => along(y, first + 3, last - 3)),
        beside = rows.map((y) => (along(y, 0, Math.max(1, first - 3)) + along(y, Math.min(n - 2, last + 3), n - 1)) / 2),
        step = (l, i) => Math.abs((l[i - 2] + l[i - 1] - l[i + 1] - l[i + 2]) / 2) + Math.abs(l[i] - (l[i - 2] + l[i + 2]) / 2);
    let end = lowest;
    // A line of the grain may lie a little higher or lower beside the puzzle
    const near = (i) => Math.max(...[-2, -1, 0, 1, 2].map((by) => step(beside, Math.max(2, Math.min(rows.length - 3, i + by)))));
    for (let i = 2; i < rows.length - 2; i++) if (step(under, i) - near(i) * 1.2 > 7) end = rows[i] + 2 + Math.ceil((Math.abs(slope) * (last - first)) / 2);
    return end;
}

// the picture's own colours
const palCache = new WeakMap();
// Of the editor's circles; a blend of two colours has none
const rgb = (colour) => {
    const hex = /^#(\w)(\w)(\w)$/.exec(colour)?.slice(1).map((x) => x + x) ?? /^#(\w\w)(\w\w)(\w\w)$/.exec(colour)?.slice(1);
    if (hex) return hex.map((x) => parseInt(x, 16));
    const [, h, s, l] = /^hsla?\(([\d.]+)[, ]+([\d.]+)%[, ]+([\d.]+)%/.exec(colour)?.map(Number) ?? [];
    if (h === undefined) return null;
    const part = (n) => {
        const k = (n + h / 30) % 12;

        return 2.55 * (l - s * Math.min(l / 100, 1 - l / 100) * Math.max(-1, Math.min(k - 3, 9 - k, 1)));
    };
    return [part(0), part(8), part(4)];
};
// Two dark colours need more between them to be told apart than two light ones
function looksSame(a, b) {
    const [x, y] = [rgb(a), rgb(b)];
    if (!x || !y) return a === b;
    return Math.hypot(...x.map((v, i) => v - y[i])) < (Math.max(...x, ...y) < 90 ? 26 : 6);
}
function palette(img) {
    if (palCache.has(img)) return palCache.get(img);
    const c = mk(36, 36),
        g = c.getContext('2d', { willReadFrequently: true });
    g.drawImage(img, 0, 0, 36, 36);
    const d = g.getImageData(0, 0, 36, 36).data,
        bins = Array.from({ length: 18 }, () => ({ w: 0, s: 0, l: 0, n: 0, hx: 0, hy: 0 }));
    let lum = 0;
    for (let i = 0; i < d.length; i += 4) {
        const r = d[i] / 255,
            gg = d[i + 1] / 255,
            b = d[i + 2] / 255,
            mx = Math.max(r, gg, b),
            mn = Math.min(r, gg, b),
            l = (mx + mn) / 2,
            df = mx - mn;
        lum += l;
        if (df < 0.08) continue;
        const s = df / (1 - Math.abs(2 * l - 1));
        let h = mx === r ? ((gg - b) / df) % 6 : mx === gg ? (b - r) / df + 2 : (r - gg) / df + 4;
        h = (h * 60 + 360) % 360;
        const k = bins[Math.floor(h / 20)],
            w = s * (1 - Math.abs(l - 0.5));
        k.w += w;
        k.s += s;
        k.l += l;
        k.n++;
        k.hx += Math.cos((h * Math.PI) / 180) * w;
        k.hy += Math.sin((h * Math.PI) / 180) * w;
    }
    const top = bins
        .filter((b) => b.n > 6)
        .sort((a, b) => b.w - a.w)
        .slice(0, 4)
        .map((b) => ({
            h: Math.round(((Math.atan2(b.hy, b.hx) * 180) / Math.PI + 360) % 360),
            s: Math.round((b.s / b.n) * 100),
        }));
    if (!top.length) top.push({ h: 220, s: 20 });
    const warm = (h) => h > 340 || h < 95,
        cool = bins
            .filter((b) => b.n > 14)
            .map((b) => ({
                h: Math.round(((Math.atan2(b.hy, b.hx) * 180) / Math.PI + 360) % 360),
                s: Math.round((b.s / b.n) * 100),
                w: b.w,
            }))
            .filter((b) => !warm(b.h))
            .sort((a, b) => b.w - a.w)[0] || { h: 222, s: 34 }; // dark grounds never brown or olive
    const a = top[0],
        apart = (h) => Math.abs(((h - a.h + 540) % 360) - 180),
        cs = Math.min(52, Math.max(30, cool.s));
    const p = {
        hues: top,
        // A puzzle of one colour: the one across from it
        second: top.find((x) => apart(x.h) > 40) || { h: (a.h + 180) % 360, s: a.s },
        lum: lum / 1296,
        deep: hsl(cool.h, cs, 18),
        mid: hsl(cool.h, cs, 40),
        pale: hsl(a.h, Math.min(70, Math.max(30, a.s)), 93),
        soft: hsl(a.h, Math.min(62, Math.max(26, a.s)), 85),
    };
    palCache.set(img, p);
    return p;
}

// ---------- the photo's own edits: straighten (4 corners), quarter turns, look
function straighten(img, q) {
    const [iw, ih] = size(img),
        P = q.map(([x, y]) => [x * iw, y * ih]),
        D = (a, b) => Math.hypot(a[0] - b[0], a[1] - b[1]);
    let w = Math.max(D(P[0], P[1]), D(P[3], P[2])),
        h = Math.max(D(P[0], P[3]), D(P[1], P[2]));
    // an angled shot squeezes the far side: restore the height with the ratio of the two widths
    const k = Math.max(D(P[0], P[1]), D(P[3], P[2])) / Math.min(D(P[0], P[1]), D(P[3], P[2]));
    h *= Math.min(1.5, Math.sqrt(k));
    // The box knows the shape - also of a puzzle that lies sideways in the photo. Far from both: not this box's picture
    if (q.ratio) {
        const off = (r) => Math.abs(Math.log(w / h / r)),
            r = off(q.ratio) <= off(1 / q.ratio) ? q.ratio : 1 / q.ratio;
        if (off(r) < 0.5) h = w / r;
    }
    const s = 1200 / Math.max(w, h);
    w = Math.round(w * s);
    h = Math.round(h * s);
    const [[x0, y0], [x1, y1], [x2, y2], [x3, y3]] = P,
        dx1 = x1 - x2,
        dx2 = x3 - x2,
        dx3 = x0 - x1 + x2 - x3,
        dy1 = y1 - y2,
        dy2 = y3 - y2,
        dy3 = y0 - y1 + y2 - y3,
        den = dx1 * dy2 - dx2 * dy1;
    const a13 = (dx3 * dy2 - dx2 * dy3) / den,
        a23 = (dx1 * dy3 - dx3 * dy1) / den,
        a = x1 - x0 + a13 * x1,
        b = x3 - x0 + a23 * x3,
        d = y1 - y0 + a13 * y1,
        e = y3 - y0 + a23 * y3;
    const src = mk(iw, ih),
        sg = src.getContext('2d', { willReadFrequently: true });
    sg.drawImage(img, 0, 0);
    const sd = sg.getImageData(0, 0, iw, ih).data;
    const out = mk(w, h),
        og = out.getContext('2d'),
        od = og.createImageData(w, h),
        o = od.data;
    for (let j = 0; j < h; j++)
        for (let i = 0; i < w; i++) {
            const u = (i + 0.5) / w,
                v = (j + 0.5) / h,
                z = a13 * u + a23 * v + 1,
                X = Math.max(0, Math.min(iw - 1.01, (a * u + b * v + x0) / z)),
                Y = Math.max(0, Math.min(ih - 1.01, (d * u + e * v + y0) / z));
            const xi = X | 0,
                yi = Y | 0,
                fx = X - xi,
                fy = Y - yi,
                p = (yi * iw + xi) * 4,
                r = p + iw * 4,
                n = (j * w + i) * 4;
            for (let c = 0; c < 3; c++)
                o[n + c] =
                    (sd[p + c] * (1 - fx) + sd[p + 4 + c] * fx) * (1 - fy) + (sd[r + c] * (1 - fx) + sd[r + 4 + c] * fx) * fy;
            o[n + 3] = 255;
        }
    og.putImageData(od, 0, 0);
    return out;
}
const LOOKS = {
    original: null,
    bright: { c: 1.06, s: 1.1, b: 16 },
    warm: { c: 1.04, s: 1.08, b: 6, r: 12, bl: -14 },
    vivid: { c: 1.16, s: 1.42, b: 2 },
    soft: { c: 0.84, s: 0.86, b: 26, r: 4 },
    mono: { c: 1.12, s: 0, b: 4 },
    // `tint`: the colours of the dark, middle and light parts, mixed in by `a`
    cool: { c: 1.06, s: 1.02, b: 6, r: -12, bl: 14 },
    retro: { c: 0.96, s: 0.6, b: 6, tint: [[58, 34, 26], [186, 134, 88], [255, 238, 204]], a: 0.58 },
};
// `side`: no larger than this, for a picture that stands beside others
function look(img, name, side = Infinity) {
    const k = LOOKS[name];
    if (!k) return img;
    const s = Math.min(1, side / Math.max(...size(img))),
        [w, h] = size(img).map((x) => Math.round(x * s)),
        c = mk(w, h),
        g = c.getContext('2d', { willReadFrequently: true });
    g.drawImage(img, 0, 0, w, h);
    const D = g.getImageData(0, 0, w, h),
        d = D.data;
    for (let i = 0; i < d.length; i += 4) {
        const l = 0.3 * d[i] + 0.59 * d[i + 1] + 0.11 * d[i + 2];
        for (let j = 0; j < 3; j++)
            d[i + j] = (l + (d[i + j] - l) * k.s - 128) * k.c + 128 + k.b + (j === 0 ? k.r || 0 : j === 2 ? k.bl || 0 : 0);
        if (k.tint) {
            const t = Math.max(0, Math.min(2, ((l - 128) * k.c + 128 + k.b) / 127.5)),
                from = k.tint[t < 1 ? 0 : 1],
                to = k.tint[t < 1 ? 1 : 2],
                part = t < 1 ? t : t - 1;
            for (let j = 0; j < 3; j++) d[i + j] += (from[j] + (to[j] - from[j]) * part - d[i + j]) * k.a;
        }
    }
    g.putImageData(D, 0, 0);
    return c;
}
function turn(img, n) {
    n = ((n % 4) + 4) % 4;
    if (!n) return img;
    const [w, h] = size(img),
        c = n % 2 ? mk(h, w) : mk(w, h),
        g = c.getContext('2d');
    g.translate(c.width / 2, c.height / 2);
    g.rotate((n * Math.PI) / 2);
    g.drawImage(img, -w / 2, -h / 2);
    return c;
}
// One canvas for what is drawn aside, again and again while a finger moves
let aside = null;
const scratch = (w, h) => {
    aside ??= mk(1, 1);
    aside.width = Math.round(w);
    aside.height = Math.round(h);
    return aside;
};
const prepared = new Map();
function prepare(img, e = {}) {
    const key = (img.dataset?.id || img.src || '') + JSON.stringify([e.quad, e.quad?.ratio, e.turn, e.look]);
    if (!prepared.has(key)) {
        if (prepared.size >= 4) prepared.clear(); // each is a whole picture in memory
        let c = e.quad ? straighten(img, e.quad) : img;
        prepared.set(key, look(turn(c, e.turn || 0), e.look));
    }
    return prepared.get(key);
}

// ---------- shared pieces of a card
let logo = null;
const setLogo = (i) => {
    logo = i;
};
const SITE = 'MySpeedPuzzling.com';
// `address` is the player's own ("/@anna") after the site's name - only ever beside their name (addressOf)
function brand(g, x, y, color, align = 'left', s = 1, address = '') {
    const L = 52 * s,
        w = brandWidth(g, s, address);
    let X = align === 'center' ? x - w / 2 : align === 'right' ? x - w : x;
    if (logo) g.drawImage(logo, X, y - L * 0.73, L, (L * size(logo)[1]) / size(logo)[0]);
    g.fillStyle = color;
    g.textAlign = 'left';
    X += L + 14 * s;
    g.font = font(500, 32 * s, RUBIK);
    g.fillText(SITE, X, y);
    if (!address) return;
    X += g.measureText(SITE).width;
    g.font = font(700, 32 * s, RUBIK);
    g.fillText(address, X, y);
}
const brandWidth = (g, s, address = '') => {
    g.font = font(500, 32 * s, RUBIK);
    const w = 66 * s + g.measureText(SITE).width;
    if (!address) return w;
    g.font = font(700, 32 * s, RUBIK);
    return w + g.measureText(address).width;
};
// As much of a text as a line takes, in the letters that are set
function shorten(g, text, max) {
    let t = text;
    while (t.length > 1 && g.measureText(t).width > max)
        t =
            [...t]
                .slice(0, t.endsWith('\u2026') ? -2 : -1)
                .join('')
                .trimEnd() + '\u2026';

    return t;
}
// Short facts in so many lines at most: smaller first, then the last ones stay out
function within(g, list, max, size, weight, rows, min, family, between = ' · ') {
    for (let said = list; said.length; said = said.slice(0, -1)) {
        const b = block(g, said.join(between), max, size, weight, rows, family, min);
        if (b.lines.length <= rows) return b;
        if (said.length === 1) return { ...b, lines: [...b.lines.slice(0, rows - 1), shorten(g, b.lines.slice(rows - 1).join(' '), max)] };
    }

    return null;
}
// The player's name beside the mark: a long one gets smaller, then shorter - it never runs into the mark
function signed(g, text, x, y, width, size, markScale, weight = 600, fam = undefined, min = 20, address = '') {
    const max = width - brandWidth(g, markScale, address) - 28;
    g.font = font(weight, fit(g, text, max, size, weight, fam, min), fam);
    const t = shorten(g, text, max);
    g.textAlign = 'left';
    g.fillText(t, x, y);
}
// The player's address goes with their name: switched off, the picture says nothing about who made it
const addressOf = (c) => (who(c.d, c.show) && c.d.address) || '';
// The foot of a picture: the player's name on the left, the mark on the right (alone: where `alone` says). The address is
// there while the whole name still fits beside it in a size that can be read
function signature(g, c, x, y, width, ink, size, s, o = {}) {
    const p = who(c.d, c.show),
        { weight = 600, fam, min = 20, markY = y, markInk = ink, alone = 'left' } = o;
    let address = addressOf(c);
    if (address) {
        const room = width - brandWidth(g, s, address) - 28;
        g.font = font(weight, Math.max(min, 26), fam);
        if (g.measureText(p).width > room) address = '';
    }
    g.fillStyle = ink;
    if (p) signed(g, p, x, y, width, size, s, weight, fam, min, address);
    brand(g, p ? x + width : alone === 'center' ? x + width / 2 : x, markY, markInk, p ? 'right' : alone, s, address);
}
// What the player chose to show, as short facts - the texts come ready from the server (ResultPictureFacts)
const FACTS = ['event', 'round', 'first', 'best', 'team', 'rank', 'ppm', 'prediction', 'date'];
function facts(d, show) {
    return FACTS.filter((k) => show[k] && d.facts[k]).map((k) => [
        k === 'team' || k === 'event' || k === 'round' ? d.facts[k] : d.facts[k].replace(/ /g, '\u00a0'),
        k,
    ]);
}
function pills(g, list, x, y, max, o = {}) {
    const H = o.h || 62,
        S = o.size || 31,
        pad = H * 0.86,
        gap = 14,
        rows = [];
    let cx = x,
        cy = y,
        high = 0;
    for (const [t] of list) {
        // One line, a little smaller if it has to be - then more lines: a whole team stays inside its pill
        let b = block(g, t, max - pad, S, 500, 1, undefined, Math.max(20, S * 0.8));
        if (b.lines.length > 1) b = block(g, t, max - pad, Math.max(20, S * 0.86), 500, 3, undefined, 20);
        const w = Math.max(...b.lines.map((line) => g.measureText(line).width)) + pad,
            h = H + (b.lines.length - 1) * b.lh;
        if (!rows.length || (cx + w > x + max + 1 && cx > x)) {
            if (rows.length) cy += high + gap;
            cx = x;
            high = 0;
            rows.push([]);
        }
        rows[rows.length - 1].push([b, cx, cy, w, h]);
        high = Math.max(high, h);
        cx += w + gap;
    }
    if (!o.measure)
        for (const r of rows) {
            const last = r[r.length - 1],
                off = o.align === 'center' ? (max - (last[1] + last[3] - x)) / 2 : 0;
            for (const [b, px, py, w, h] of r) {
                g.fillStyle = o.bg || 'rgba(255,255,255,.94)';
                rr(g, px + off, py, w, h, H / 2);
                g.fill();
                g.fillStyle = o.ink || INK;
                g.textAlign = 'center';
                g.font = font(500, b.size);
                b.lines.forEach((line, i) => g.fillText(line, px + off + w / 2, py + H / 2 + b.size * 0.35 + i * b.lh));
                g.textAlign = 'left';
            }
        }
    return list.length ? cy + high - y : 0;
}
const metaText = (d, show) => [show.pieces && d.piecesLine, show.brand && d.brand].filter(Boolean).join('   ');
const mainText = (d, show) => (show.time && d.seconds ? fmt(d.seconds) : show.time && d.unfinished ? d.unfinished : d.words.done);
const who = (d, show) => (show.name ? d.player : '');

// ---------- RESULT STYLES: draw(g, W, H, ctx) - ctx: {d, show, pic, art, view, tone, caption, fmt}
const RS = {};

const softGround = (g, W, H, img) => {
    g.drawImage(blurred(img), -40, -40, W + 80, H + 80);
    g.fillStyle = 'rgba(12,16,28,.52)';
    g.fillRect(0, 0, W, H);
};
// The soft ground comes over a photo from `from` on and covers it at `to`
function melt(g, W, H, img, from, to) {
    const part = mk(W / 4, H / 4),
        q = part.getContext('2d'),
        gr = q.createLinearGradient(0, from, 0, to);
    q.scale(part.width / W, part.height / H);
    softGround(q, W, H, img);
    gr.addColorStop(0, 'rgba(0,0,0,0)');
    gr.addColorStop(0.7, 'rgba(0,0,0,.94)');
    gr.addColorStop(1, '#000');
    q.globalCompositeOperation = 'destination-in';
    q.fillStyle = gr;
    q.fillRect(0, 0, W, H);
    g.drawImage(part, 0, 0, W, H);
    part.width = 0;
}

// 1 Full picture
RS.full = {
    types: true,
    whole: true,
    draw(g, W, H, c) {
        const [sT, sB] = SAFE[c.fmt],
            M = 72,
            whole = c.whole ?? true;
        if (whole) softGround(g, W, H, c.pic);
        const [pw, ph] = size(c.pic),
            framed = (x, y, w, h) => {
                g.save();
                shadow(g, 60, 24, 'rgba(0,0,0,.45)');
                g.fillStyle = '#000';
                rr(g, x, y, w, h, 18);
                g.fill();
                noShadow(g);
                rr(g, x, y, w, h, 18);
                g.clip();
                cover(g, c.pic, x, y, w, h, c.view);
                g.restore();
            };
        let L = textBlock(g, W, H, c, M, sB),
            wide = false,
            under = 0;
        const m = 40,
            [w, h] = contain(c.pic, W - 2 * m - 36 - 300, H - 2 * m);
        // An upright photo stands beside the writing in a square, in a post when it is larger there and the writing is not small
        if (whole && pw / ph < 1.15 && c.fmt !== 'story') {
            const x = m + w + 36,
                side = column(g, c, x, W - m - x, H - 2 * m, { time: 190, least: h }),
                y = (H - side.tall) / 2,
                above = Math.max(0, L.top - 44 - 64);
            if (c.fmt === 'square' || h > 1.5 * above || (side.k >= 0.8 && h > 1.08 * contain(c.pic, W - 2 * 56, above)[1])) {
                framed(m, y + (side.tall - h) / 2, w, h);
                side.draw(y, '#fff');
                return;
            }
        }
        if (whole && c.fmt === 'story') {
            // As wide as the page when only the empty table of it comes to lie under the writing
            const h = (W * ph) / pw,
                table = h * emptyFoot(c.pic),
                ends = h - table;
            for (const size of [208, 180, 156]) {
                const text = textBlock(g, W, H, c, M, sB, { size });
                if (ends > text.top) continue;
                [L, wide] = [text, true];
                const y = Math.max(0, Math.min(sT + 40, text.top - 44 - h, (text.top - h) / 2));
                cover(g, c.pic, 0, y, W, h, c.view);
                under = y + ends;
                // The table melts into the ground: no edge of the photo under the words
                if (y + h > text.top) melt(g, W, H, c.pic, under, Math.min(H, y + h));
                break;
            }
        }
        if (whole && !wide) {
            const top = c.fmt === 'story' ? 130 : 64,
                room = L.top - 44 - top,
                [w, h] = contain(c.pic, W - 2 * 56, room);
            framed((W - w) / 2, top + (room - h) / 2, w, h);
            // White words on the soft copy of a snowy picture
            const gr = g.createLinearGradient(0, L.top - 44, 0, H);
            gr.addColorStop(0, 'rgba(10,14,24,0)');
            gr.addColorStop(0.25, 'rgba(10,14,24,.32)');
            gr.addColorStop(1, 'rgba(10,14,24,.4)');
            g.fillStyle = gr;
            g.fillRect(0, L.top - 44, W, H - L.top + 44);
        } else if (!whole) cover(g, c.pic, 0, 0, W, H, c.view);
        if (!whole || wide) {
            // The shade begins under the puzzle
            const a = Math.max(L.top - 220, Math.min(under, L.top - 60)),
                gr = g.createLinearGradient(0, a, 0, H);
            gr.addColorStop(0, 'rgba(10,14,24,0)');
            gr.addColorStop(0.3, 'rgba(10,14,24,.56)');
            gr.addColorStop(1, 'rgba(10,14,24,.88)');
            g.fillStyle = gr;
            g.fillRect(0, a, W, H - a);
        }
        L.draw('#fff');
    },
};
// `time: false` leaves the time out (a style that shows it its own way), `pill` are the colours of the facts, `least` is
// how high the text may reach: with much to tell it gets smaller, the picture keeps its place
function textBlock(g, W, H, c, M, sB, o = {}) {
    const least = o.least ?? (c.fmt === 'story' ? SAFE.story[0] : 64) + H * 0.3;
    let k = 1,
        text = textOf(g, W, H, c, M, sB, o, k);
    while (text.top < least && k > 0.5) {
        k -= 0.05;
        text = textOf(g, W, H, c, M, sB, o, k);
    }

    return text;
}
function textOf(g, W, H, c, M, sB, o, k) {
    const max = W - 2 * M,
        sq = c.fmt === 'square',
        foot = H - sB - (c.fmt === 'story' ? 20 : 6),
        list = facts(c.d, c.show),
        pill = { h: 62, size: 31, ...o.pill };
    pill.h = Math.max(44, pill.h * k);
    pill.size = Math.max(22, pill.size * k);
    const ph = pills(g, list, M, 0, max, { ...pill, measure: true });
    let y = foot - 82;
    const cap = c.caption ? block(g, c.caption, max, 40 * Math.max(0.7, k), 400, 2, undefined, 24) : null;
    const capY = y;
    if (cap) y -= cap.lines.length * cap.lh + 18;
    const pY = y - ph;
    if (ph) y = pY - 34;
    const T = mainText(c.d, c.show),
        ts = o.time === false ? 0 : fit(g, T, max, (o.size || (sq ? 168 : 208)) * k, 700, HEAD);
    const tY = y;
    if (ts) y -= ts * 0.74 + 34;
    const mt = metaText(c.d, c.show),
        mY = y;
    if (mt) y -= 60;
    const nm = c.show.puzzle ? block(g, c.d.puzzle, max, (sq ? 52 : 62) * k, 600, 2, HEAD) : null;
    const nY = y;
    if (nm) y -= nm.lines.length * nm.lh;
    return {
        top: y,
        draw(ink) {
            g.fillStyle = ink;
            g.textAlign = 'left';
            g.textBaseline = 'alphabetic';
            if (nm) {
                g.font = font(600, nm.size, HEAD);
                nm.lines.forEach((l, i) => g.fillText(l, M, nY - (nm.lines.length - 1 - i) * nm.lh));
            }
            if (mt) {
                g.globalAlpha = 0.88;
                g.font = font(400, fit(g, mt, max, 38, 400));
                g.fillText(mt, M, mY);
                g.globalAlpha = 1;
            }
            if (ts) {
                g.font = font(700, ts, HEAD);
                g.fillText(T, M - ts * 0.03, tY);
            }
            if (ph) pills(g, list, M, pY, max, pill);
            g.fillStyle = ink;
            if (cap) {
                g.font = font(400, cap.size);
                cap.lines.forEach((l, i) => g.fillText(l, M, capY - (cap.lines.length - 1 - i) * cap.lh));
            }
            signature(g, c, M, foot, W - 2 * M, ink, 36, 0.96);
        },
    };
}

// The writing in a column beside an upright picture, spread between its top and its bottom. `time` is the most the time may
// measure, `above` what already stands over the column, `least` how high it is at least. The caller says where it begins
function column(g, c, x, width, most, o = {}) {
    const said = facts(c.d, c.show),
        about = [c.show.pieces && c.d.piecesLine, c.show.brand && c.d.brand].filter(Boolean),
        p = who(c.d, c.show),
        above = o.above || 0,
        markH = p ? 92 : 40,
        room = most - above - markH,
        T = mainText(c.d, c.show),
        ts = o.time ? fit(g, T, width, o.time, 800, HEAD) : 0,
        space = () => parts.reduce((sum, part, i) => sum + (part.close ? 8 : i || above ? 26 : 0), 26);
    let parts,
        k = 1;
    for (;;) {
        parts = [];
        if (ts) parts.push({ b: { size: ts, lines: [T], lh: ts * 0.76 }, weight: 800, family: HEAD, rise: 0.74 });
        if (c.show.puzzle) parts.push({ b: block(g, c.d.puzzle, width, 48 * k, 600, 4, HEAD, 26), weight: 600, family: HEAD });
        if (about.length) parts.push({ b: block(g, about.join(' · '), width, 32 * k, 400, 2, undefined, 22), weight: 400, close: c.show.puzzle });
        if (c.caption) parts.push({ b: block(g, c.caption, width, 34 * k, 400, 3, undefined, 22), weight: 400 });
        // Short facts each in its pill, much to tell as plain lines
        const h = Math.max(44, 54 * k),
            asPills = said.length ? pills(g, said, x, 0, width, { measure: true, h, size: h / 2 }) : 0;
        if (said.length) {
            if (asPills < 324) parts.push({ high: asPills, h });
            else parts.push({ b: block(g, said.map(([text]) => text).join(' · '), width, 32 * k, 500, 9, undefined, 20), weight: 500 });
        }
        parts.forEach((part) => {
            part.high ??= part.b.lines.length * part.b.lh;
        });
        // The characters of some scripts are higher than figures: the first line never goes over the top
        if (parts[0]?.b) {
            const { b, weight, family, rise = 0.8 } = parts[0];
            g.font = font(weight, b.size, family);
            parts[0].rise = Math.max(rise, g.measureText(b.lines[0]).actualBoundingBoxAscent / b.size);
            parts[0].high += (parts[0].rise - rise) * b.size;
        }
        if (parts.reduce((sum, part) => sum + part.high, space()) <= room || k < 0.5) break;
        k -= 0.05;
    }
    const text = parts.reduce((sum, part) => sum + part.high, 0),
        tall = Math.min(most, Math.max(o.least || 0, above + markH + text + space())),
        close = parts.filter((part) => part.close).length,
        // The first of them begins at the top itself when nothing stands over it
        loose = parts.length - close + (above ? 1 : 0),
        gap = Math.max(8, (tall - above - markH - text - close * 8) / Math.max(1, loose));
    return {
        tall,
        k,
        draw(top, ink, pill) {
            let y = top + above;
            g.textAlign = 'left';
            parts.forEach((part, i) => {
                y += part.close ? 8 : i || above ? gap : 0;
                g.fillStyle = ink;
                if (part.b) {
                    g.font = font(part.weight, part.b.size, part.family);
                    part.b.lines.forEach((line, n) => g.fillText(shorten(g, line, width), x, y + part.b.size * (part.rise || 0.8) + n * part.b.lh));
                } else pills(g, said, x, y, width, { ...pill, h: part.h, size: part.h / 2 });
                y += part.high;
            });
            g.fillStyle = ink;
            if (p) {
                g.font = font(600, fit(g, p, width, 36, 600, undefined, 24));
                g.fillText(shorten(g, p, width), x, top + tall - 62);
            }
            // On a line of its own: the address while the letters stay large enough to be read
            const address = width / brandWidth(g, 1, addressOf(c)) < 0.66 ? '' : addressOf(c);
            brand(g, x, top + tall - 8, ink, 'left', Math.min(0.9, width / brandWidth(g, 1, address)), address);
        },
    };
}

// 2 Gallery poster
RS.poster = {
    types: true,
    tones: true,
    draw(g, W, H, c) {
        const [sT, sB] = SAFE[c.fmt],
            M = 84,
            max = W - 2 * M,
            t = tone(c, 'pale'),
            T = mainText(c.d, c.show),
            sq = c.fmt === 'square';
        g.fillStyle = t.bg;
        g.fillRect(0, 0, W, H);
        const foot = H - (c.fmt === 'story' ? sB + 10 : 70),
            list = facts(c.d, c.show).map((f) => f[0]),
            hasName = c.show.puzzle,
            ts = fit(g, T, hasName ? max * 0.53 : max, sq ? 132 : 170, 700, HEAD);
        g.font = font(700, ts, HEAD);
        const tw = g.measureText(T).width,
            X = M + tw + 52,
            bw = W - M - X;
        const n = hasName ? block(g, c.d.puzzle, bw, 44, 600, 3, HEAD, 24) : null,
            mt = [c.show.brand && c.d.brand, c.show.pieces && c.d.piecesLine].filter(Boolean),
            rh = n ? n.lines.length * n.lh + mt.length * 42 + 4 : 0,
            colH = Math.max(ts * 0.74, rh);
        const cap = c.caption ? block(g, c.caption, max, 38, 400, 2) : null,
            ft = (hasName ? list : [...mt, ...list]).join(' · '),
            fl = ft ? block(g, ft, max, 34, 400, 2) : null;
        let y = foot - 76;
        const fY = y;
        if (fl) y -= fl.lines.length * fl.lh + 16;
        const cY = y;
        if (cap) y -= cap.lines.length * cap.lh + 16;
        const cTop = y - colH,
            ruleY = cTop - 42,
            top = c.fmt === 'story' ? sT - 40 : 70,
            [w, h] = contain(c.pic, max, ruleY - 56 - top),
            x = (W - w) / 2,
            py = top + (ruleY - 56 - top - h) / 2;
        g.save();
        shadow(g, 54, 26, 'rgba(20,24,36,.30)');
        g.fillStyle = '#fff';
        g.fillRect(x - 14, py - 14, w + 28, h + 28);
        g.restore();
        cover(g, c.pic, x, py, w, h, c.view);
        g.fillStyle = t.ink;
        g.globalAlpha = 0.9;
        g.fillRect(M, ruleY, max, 3);
        g.globalAlpha = 1;
        g.textAlign = 'left';
        g.font = font(700, ts, HEAD);
        g.fillText(T, M - ts * 0.03, cTop + ts * 0.74);
        if (n) {
            let ny = cTop + n.size * 0.74;
            g.font = font(600, n.size, HEAD);
            n.lines.forEach((l, i) => g.fillText(l, X, ny + i * n.lh));
            ny += (n.lines.length - 1) * n.lh + 48;
            g.globalAlpha = 0.8;
            for (const m of mt) {
                g.font = font(400, fit(g, m, bw, 33, 400));
                g.fillText(m, X, ny);
                ny += 42;
            }
            g.globalAlpha = 1;
        }
        if (cap) {
            g.font = font(400, cap.size);
            cap.lines.forEach((l, i) => g.fillText(l, M, cY - (cap.lines.length - 1 - i) * cap.lh));
        }
        if (fl) {
            g.globalAlpha = 0.84;
            g.font = font(400, fl.size);
            fl.lines.forEach((l, i) => g.fillText(l, M, fY - (fl.lines.length - 1 - i) * fl.lh));
            g.globalAlpha = 1;
        }
        signature(g, c, M, foot, W - 2 * M, t.ink, 34, 0.92);
    },
};
function tone(c, def) {
    const p = palette(c.art || c.pic),
        k = c.tone && c.tone !== 'auto' ? c.tone : def;
    return {
        pale: { bg: p.pale, ink: p.deep },
        deep: { bg: p.deep, ink: '#fff' },
        mid: { bg: p.mid, ink: '#fff' },
        white: { bg: '#fff', ink: INK },
        night: { bg: NAVY, ink: '#fff' },
        coral: { bg: CORAL, ink: '#2a1015' },
        // Another colour of the puzzle than its strongest one, and warm paper
        second: { bg: hsl(p.second.h, Math.min(64, Math.max(34, p.second.s)), 80), ink: p.deep },
        sand: { bg: '#f5eedf', ink: '#2a251d' },
    }[k];
}

// How light the top of the picture is, where the digits of Big time are. One answer per picture, whatever is typed or
// moved: the ground must not change under the player's finger
const topCache = new WeakMap();
function topLight(img) {
    if (topCache.has(img)) return topCache.get(img);
    const c = mk(40, 44),
        g = c.getContext('2d', { willReadFrequently: true });
    cover(g, img, 0, 0, 40, 44);
    const d = g.getImageData(0, 0, 40, 10).data;
    let sum = 0;
    for (let k = 0; k < d.length; k += 4) sum += 0.3 * d[k] + 0.59 * d[k + 1] + 0.11 * d[k + 2];
    const light = sum / (d.length / 4) / 255;
    topCache.set(img, light);
    return light;
}

// 3 Big time: the picture inside the digits, and whole under them
RS.digits = {
    tones: true,
    needsTime: true,
    draw(g, W, H, c) {
        const [sT, sB] = SAFE[c.fmt],
            M = 64,
            max = W - 2 * M;
        const head = c.fmt === 'story' ? sT - 30 : 64,
            foot = H - (c.fmt === 'story' ? sB + 4 : 70),
            list = facts(c.d, c.show),
            ft = [metaText(c.d, c.show).replace('   ', ' · '), ...list.map((f) => f[0])].filter(Boolean).join(' · '),
            fl = ft ? block(g, ft, max, 34, 400, 2) : null,
            nm = c.show.puzzle ? block(g, c.d.puzzle, max, 54, 600, 2) : null,
            cap = c.caption ? block(g, c.caption, max, 38, 400, 2) : null;
        let y = foot - 80;
        const fY = y;
        if (fl) y -= fl.lines.length * fl.lh + 12;
        const cY = y;
        if (cap) y -= cap.lines.length * cap.lh + 10;
        const nY = y;
        if (nm) y -= nm.lines.length * nm.lh + 8;
        const [iw, ih] = size(c.pic),
            // An upright picture has no room between the digits and the writing of a square: the writing stands beside it
            beside = c.fmt === 'square' && iw / ih < 1.15,
            room = (beside ? H - 56 : y - 40) - head;
        // Always one line, hours too - never the seconds bigger than the hours
        const text = mainText(c.d, c.show);
        g.font = font(900, 400);
        const m = g.measureText(text),
            k = max / (m.actualBoundingBoxLeft + m.actualBoundingBoxRight),
            full = (m.actualBoundingBoxAscent + m.actualBoundingBoxDescent) * k,
            // A short room flattens the digits a little instead of cutting them: most of it is the picture's
            sy = Math.min(1, (room * (beside ? 0.24 : 0.4)) / full),
            th = full * sy,
            gap = 34,
            // The picture itself stands whole under the digits it fills, the two together in the middle of their room
            under = room - th - gap,
            [pw, ph] = contain(c.pic, beside ? max - 330 - 40 : max, under),
            spare = beside ? 0 : under - ph,
            top = head + spare * 0.4,
            o = scratch(W, H),
            q = o.getContext('2d');
        const digits = (how) => {
            q.save();
            q.translate(M + m.actualBoundingBoxLeft * k, top + m.actualBoundingBoxAscent * k * sy);
            q.scale(1, sy);
            q.font = font(900, 400 * k);
            q.textAlign = 'left';
            q[how](text, 0, 0);
            q.restore();
        };
        digits('fillText');
        q.globalCompositeOperation = 'source-in';
        // Filled with the upper part of the picture, large and half soft: its colours, nothing the eye has to sort out
        cover(q, c.pic, 0, top, W, room, { zoom: 1.2, y: 1 });
        const soft = mk(W / 45, room / 45);
        cover(soft.getContext('2d'), c.pic, 0, 0, soft.width, soft.height, { zoom: 1.2, y: 1 });
        q.globalAlpha = 0.75;
        q.globalCompositeOperation = 'source-atop';
        q.imageSmoothingQuality = 'high';
        q.drawImage(soft, 0, top, W, room);
        const t = tone(c, topLight(c.pic) > 0.5 ? 'deep' : 'pale');
        g.fillStyle = t.bg;
        g.fillRect(0, 0, W, H);
        // A thin edge: the digits hold together also where the picture is as dark or light as the ground
        q.globalCompositeOperation = 'source-over';
        q.globalAlpha = 0.9;
        q.strokeStyle = t.ink;
        q.lineWidth = 5;
        q.lineJoin = 'round';
        digits('strokeText');
        q.globalAlpha = 1;
        g.drawImage(o, 0, 0);
        const px = beside ? M : (W - pw) / 2,
            py = top + th + gap + spare * 0.1;
        g.save();
        rr(g, px, py, pw, ph, 24);
        g.clip();
        cover(g, c.pic, px, py, pw, ph, c.view);
        g.restore();
        if (beside) {
            const x = M + pw + 40,
                side = column(g, c, x, W - M - x, under, { least: ph });
            side.draw(py + Math.max(0, (ph - side.tall) / 2), t.ink, { bg: t.ink === '#fff' ? 'rgba(255,255,255,.16)' : '#fff', ink: t.ink });
            return;
        }
        g.fillStyle = t.ink;
        g.textAlign = 'left';
        if (nm) {
            g.font = font(600, nm.size);
            nm.lines.forEach((l, i) => g.fillText(l, M, nY - (nm.lines.length - 1 - i) * nm.lh));
        }
        if (cap) {
            g.font = font(400, cap.size);
            cap.lines.forEach((l, i) => g.fillText(l, M, cY - (cap.lines.length - 1 - i) * cap.lh));
        }
        if (fl) {
            g.globalAlpha = 0.84;
            g.font = font(400, fl.size);
            fl.lines.forEach((l, i) => g.fillText(l, M, fY - (fl.lines.length - 1 - i) * fl.lh));
            g.globalAlpha = 1;
        }
        signature(g, c, M, foot, W - 2 * M, t.ink, 36, 0.96);
    },
};

// 4 Instant photo
RS.instant = {
    tones: true,
    draw(g, W, H, c) {
        const [sT, sB] = SAFE[c.fmt],
            t = tone(c, 'mid'),
            st = c.fmt === 'story';
        g.fillStyle = t.bg;
        g.fillRect(0, 0, W, H);
        const gr = g.createRadialGradient(W / 2, H * 0.4, 60, W / 2, H * 0.45, H * 0.75);
        gr.addColorStop(0, 'rgba(255,255,255,.22)');
        gr.addColorStop(1, 'rgba(0,0,0,.16)');
        g.fillStyle = gr;
        g.fillRect(0, 0, W, H);
        const most = st ? 860 : c.fmt === 'post' ? 800 : 700,
            pad = most * 0.05,
            T = mainText(c.d, c.show),
            big = c.caption || (c.show.puzzle ? c.d.puzzle : T),
            sub = [big !== T && T, c.show.pieces && c.d.piecesLine, ...facts(c.d, c.show).map((f) => f[0])].filter(Boolean),
            hand = st ? 66 : 54,
            // The card with its tilt ends above the line with the name
            most2 = (st ? H - sT - sB - 70 : H - 156) - 34;
        let room = st ? 1030 : c.fmt === 'post' ? 860 : 600,
            ppw,
            phh,
            pw,
            b,
            s2,
            named,
            capH;
        for (let i = 0; i < 4; i++) {
            // The photo keeps its own shape, the card goes by it - never narrower than its writing needs
            [ppw, phh] = contain(c.pic, most - 2 * pad, room);
            pw = Math.max(ppw, most * (st ? 0.7 : 0.62));
            b = block(g, big, pw - 12, (st ? 138 : 112) * (c.fmt === 'square' ? 0.64 : 0.8), 700, 2, HAND, 40);
            named = b.size * 0.98 + (b.lines.length - 1) * b.size * 0.86;
            s2 = within(g, sub, pw - 12, hand, 500, 3, 34, HAND, ', ');
            capH = Math.max(st ? 250 : c.fmt === 'post' ? 220 : 170, named + (s2 ? s2.size * (0.5 + s2.lines.length * 0.96) : 0) + pad * 0.7);
            if (pad + phh + capH <= most2) break;
            room = most2 - pad - capH;
        }
        const side = (pw - ppw) / 2,
            fw = pw + 2 * pad,
            fh = pad + phh + capH,
            cy = st ? sT + (H - sT - sB - 70) / 2 : H / 2 - 34;
        if (c.second) {
            g.save();
            g.translate(W / 2 + 60, cy - 30);
            g.rotate(0.075);
            shadow(g, 50, 20, 'rgba(0,0,0,.28)');
            g.fillStyle = '#fdfcf9';
            g.fillRect(-fw / 2, -fh / 2, fw, fh);
            noShadow(g);
            cover(g, c.second, -fw / 2 + pad + side, -fh / 2 + pad, ppw, phh);
            g.restore();
        }
        g.save();
        g.translate(W / 2 - (c.second ? 20 : 0), cy + (c.second ? 20 : 0));
        g.rotate(-0.032);
        shadow(g, 60, 28, 'rgba(0,0,0,.34)');
        g.fillStyle = '#fdfcf9';
        g.fillRect(-fw / 2, -fh / 2, fw, fh);
        noShadow(g);
        cover(g, c.pic, -fw / 2 + pad + side, -fh / 2 + pad, ppw, phh, c.view);
        g.strokeStyle = 'rgba(0,0,0,.10)';
        g.lineWidth = 2;
        g.strokeRect(-fw / 2 + pad + side, -fh / 2 + pad, ppw, phh);
        const X = -fw / 2 + pad + 6,
            y0 = -fh / 2 + pad + phh;
        g.fillStyle = '#28303f';
        g.textAlign = 'left';
        g.font = font(700, b.size, HAND);
        b.lines.forEach((l, i) => g.fillText(l, X, y0 + b.size * 0.98 + i * b.size * 0.86));
        if (s2) {
            g.fillStyle = '#5a6375';
            g.font = font(500, s2.size, HAND);
            s2.lines.forEach((l, i) => g.fillText(l, X, y0 + named + s2.size * 1.12 + i * s2.size * 0.96));
        }
        g.restore();
        signature(g, c, 72, H - (st ? sB + 4 : 52), W - 144, t.ink, 34, 0.94, { alone: 'center' });
    },
};

// 5 Puzzle box
RS.box = {
    types: true,
    tones: true,
    draw(g, W, H, c) {
        const [sT, sB] = SAFE[c.fmt],
            st = c.fmt === 'story',
            pal = palette(c.art || c.pic),
            t = tone(c, 'deep');
        g.fillStyle = pal.soft;
        g.fillRect(0, 0, W, H);
        const gr = g.createLinearGradient(0, 0, 0, H);
        gr.addColorStop(0, 'rgba(255,255,255,.35)');
        gr.addColorStop(1, 'rgba(0,0,0,.14)');
        g.fillStyle = gr;
        g.fillRect(0, 0, W, H);
        const y0 = st ? sT - 30 : 54,
            h0 = (st ? H - sB - 74 : H - 124) - y0,
            P = 44,
            ft =
                c.caption ||
                facts(c.d, c.show)
                    .map((f) => f[0])
                    .join(' · ');
        const n = c.d.pieces,
            mt = [c.show.brand && c.d.brand, who(c.d, c.show) && c.d.solvedBy].filter(Boolean),
            T = mainText(c.d, c.show),
            w = W - 140,
            // The seal with the time lies on the band, beside the words and never on the puzzle
            R = st ? 128 : 112,
            words = w - 2 * P - 2 * R - 16;
        // One line while it stays readable, else more of them and the band is higher for it
        let fl = block(g, ft, words, 32, 500, 1, undefined, 26);
        if (fl.lines.length > 1) fl = block(g, ft, words, 28, 500, 3, undefined, 20);
        const ns = fit(g, n, w * 0.24, st ? 150 : 124, 800);
        g.font = font(800, ns);
        const left = P + (c.show.pieces ? Math.max(g.measureText(n).width, 130) + 40 : 0),
            bw = P + words - left,
            name = c.show.puzzle ? block(g, c.d.puzzle, bw, 46, 600, 4, HEAD, 26) : null,
            // Its band is as high as what stands in it, the picture above it is whole
            under = ft ? fl.lines.length * fl.lh + 16 : 0,
            tall = Math.max(c.show.pieces ? 124 + ns * 0.74 : 0, 60 + (name ? name.size * 0.74 + (name.lines.length - 1) * name.lh + 48 : 0) + mt.length * 42 - 30),
            band = Math.max(2 * R + 54, tall + under + 34),
            lid = contain(c.pic, w, h0 - band);
        const x = (W - w) / 2,
            h = lid[1] + band,
            y = y0 + (h0 - h) / 2;
        g.save();
        shadow(g, 70, 36, 'rgba(10,14,24,.42)');
        g.fillStyle = t.bg;
        rr(g, x, y, w, h, 10);
        g.fill();
        g.restore();
        g.save();
        rr(g, x, y, w, h, 10);
        g.clip();
        if (lid[0] < w - 1) {
            // A lid wider than the picture: plain, in a colour of the puzzle
            g.fillStyle = pal.mid;
            g.fillRect(x, y, w, lid[1]);
        }
        cover(g, c.pic, x + (w - lid[0]) / 2, y, lid[0], lid[1], c.view);
        g.fillStyle = t.bg;
        g.fillRect(x, y + h - band, w, band);
        g.fillStyle = CORAL;
        g.fillRect(x, y + h - band, w, 10);
        const e = g.createLinearGradient(x, 0, x + w, 0);
        e.addColorStop(0, 'rgba(255,255,255,.28)');
        e.addColorStop(0.012, 'rgba(255,255,255,0)');
        e.addColorStop(0.985, 'rgba(0,0,0,0)');
        e.addColorStop(1, 'rgba(0,0,0,.25)');
        g.fillStyle = e;
        g.fillRect(x, y, w, h);
        g.restore();
        const by = y + h - band;
        g.fillStyle = t.ink;
        g.textAlign = 'left';
        if (c.show.pieces) {
            g.font = font(800, ns);
            g.fillText(n, x + P - 4, by + 62 + ns * 0.74);
            g.font = font(500, 34);
            g.globalAlpha = 0.85;
            g.fillText(c.d.piecesWord, x + P, by + 62 + ns * 0.74 + 50);
            g.globalAlpha = 1;
        }
        const X = x + left;
        let ny = by + 60;
        if (name) {
            const b = name;
            g.font = font(600, b.size, HEAD);
            ny += b.size * 0.74;
            b.lines.forEach((l, i) => g.fillText(l, X, ny + i * b.lh));
            ny += (b.lines.length - 1) * b.lh + 48;
        }
        g.globalAlpha = 0.85;
        for (const m of mt) {
            g.font = font(400, fit(g, m, bw, 32, 400));
            g.fillText(shorten(g, m, bw), X, ny);
            ny += 42;
        }
        g.globalAlpha = 1;
        if (ft) {
            g.font = font(500, fl.size);
            fl.lines.forEach((l, i) => g.fillText(l, x + P, y + h - 34 - (fl.lines.length - 1 - i) * fl.lh));
        }
        const sx = x + w - P - R + 10,
            sy = by + 10 + (band - 10) / 2;
        g.save();
        g.translate(sx, sy);
        g.rotate(0.12);
        shadow(g, 34, 14, 'rgba(0,0,0,.35)');
        g.fillStyle = CORAL;
        g.beginPath();
        g.arc(0, 0, R, 0, 7);
        g.fill();
        noShadow(g);
        g.strokeStyle = 'rgba(255,255,255,.85)';
        g.lineWidth = 4;
        g.beginPath();
        g.arc(0, 0, R - 14, 0, 7);
        g.stroke();
        g.fillStyle = '#2a1015';
        g.textAlign = 'center';
        const z = fit(g, T, R * 1.62, 82, 800, HEAD);
        g.font = font(800, z, HEAD);
        const timed = c.show.time && c.d.seconds;
        g.fillText(T, 0, z * (timed ? 0.42 : 0.36));
        if (timed) {
            g.font = font(600, fit(g, c.d.stampTop, R * 1.3, 30, 600, undefined, 18));
            g.fillText(c.d.stampTop, 0, -z * 0.62);
        }
        g.restore();
        brand(g, W / 2, H - (st ? sB - 4 : 38), pal.deep, 'center', 0.9, addressOf(c));
    },
};

// 6 Box and mine
RS.both = {
    types: true,
    needsPhoto: true,
    draw(g, W, H, c) {
        const st = c.fmt === 'story',
            [sT, sB] = SAFE[c.fmt],
            M = 72,
            L = textBlock(g, W, H, c, M, sB);
        g.fillStyle = tone(c, 'deep').bg;
        g.fillRect(0, 0, W, H);
        const top = st ? sT - 40 : 64,
            bot = L.top - 50,
            gap = 26,
            pics = [
                [c.art, c.d.words.box],
                [c.pic, c.d.words.mine],
            ],
            [a1, b1] = size(c.art),
            [a2, b2] = size(c.pic);
        const r1 = a1 / b1,
            r2 = a2 / b2,
            hh = Math.min(bot - top, (W - 2 * M - gap) / (r1 + r2)),
            h2 = (bot - top - gap) / 2,
            stacked = pics.map(([im]) => contain(im, W - 2 * M, h2)),
            // Beside each other or one above the other, whichever shows them larger
            side = (r1 + r2) * hh * hh >= stacked.reduce((sum, [w, h]) => sum + w * h, 0);
        if (side) {
            let x = (W - ((r1 + r2) * hh + gap)) / 2;
            const y = top + (bot - top - hh) / 2;
            pics.forEach(([im, cap], i) => {
                const w = hh * (i ? r2 : r1);
                g.save();
                shadow(g, 40, 18, 'rgba(0,0,0,.4)');
                g.fillStyle = '#000';
                rr(g, x, y, w, hh, 14);
                g.fill();
                noShadow(g);
                rr(g, x, y, w, hh, 14);
                g.clip();
                cover(g, im, x, y, w, hh, i ? c.view : {});
                g.restore();
                lab(g, cap, x + 16, y + 16);
                x += w + gap;
            });
        } else {
            pics.forEach(([im, cap], i) => {
                const [w, h] = stacked[i],
                    x = (W - w) / 2,
                    y = top + i * (h2 + gap) + (h2 - h) / 2;
                g.save();
                rr(g, x, y, w, h, 14);
                g.clip();
                cover(g, im, x, y, w, h, i ? c.view : {});
                g.restore();
                lab(g, cap, x + 16, y + 16);
            });
        }
        L.draw('#fff');
    },
};
function lab(g, t, x, y) {
    g.font = font(600, 28);
    const w = g.measureText(t).width + 36;
    g.fillStyle = 'rgba(255,255,255,.94)';
    rr(g, x, y, w, 50, 25);
    g.fill();
    g.fillStyle = INK;
    g.textAlign = 'left';
    g.fillText(t, x + 18, y + 35);
}

// 7 Getting faster
RS.faster = {
    types: true,
    tones: true,
    needsHistory: true,
    draw(g, W, H, c) {
        const st = c.fmt === 'story',
            [sT, sB] = SAFE[c.fmt],
            M = 76,
            max = W - 2 * M,
            t = tone(c, 'deep'),
            hi = c.d.history;
        g.fillStyle = t.bg;
        g.fillRect(0, 0, W, H);
        const foot = H - (st ? sB + 4 : 66),
            top = st ? sT - 40 : 64,
            ph = st ? 560 : c.fmt === 'post' ? 400 : 250,
            [w, h] = contain(c.pic, max * (st ? 1 : 0.6), ph);
        g.save();
        rr(g, M, top, w, h, 16);
        g.clip();
        cover(g, c.pic, M, top, w, h, c.view);
        g.restore();
        const side = w < max * 0.62,
            X = side ? M + w + 44 : M;
        let y = side ? top + 8 : top + h + 30;
        const bw = side ? W - M - X : max;
        g.fillStyle = t.ink;
        g.textAlign = 'left';
        if (c.show.puzzle) {
            const b = block(g, c.d.puzzle, bw, side ? 50 : 54, 600, 3, HEAD, 30);
            g.font = font(600, b.size, HEAD);
            b.lines.forEach((l, i) => g.fillText(l, X, y + b.size * 0.8 + i * b.lh));
            y += b.lines.length * b.lh + 12;
        }
        const mt = metaText(c.d, c.show);
        if (mt) {
            const ml = block(g, mt.replace('   ', ', '), bw, 34, 400, 2);
            g.globalAlpha = 0.82;
            g.font = font(400, ml.size);
            ml.lines.forEach((l, i) => g.fillText(l, X, y + 34 + i * 42));
            g.globalAlpha = 1;
            y += ml.lines.length * 42 + 10;
        }
        const list = facts(c.d, c.show);
        const big = c.d.historyTitle,
            bs = fit(g, big, max, st ? 132 : 104, 700, HEAD);
        if (list.length && side) {
            // As many as fit: the bars under them are what this picture is about
            const room = foot - 76 - hi.length * 62 - 110 - bs * 0.78 - (st ? 60 : 40) - y - 18,
                o = { size: 27, h: 54 };
            while (list.length && pills(g, list, X, 0, bw, { ...o, measure: true }) > room) {
                if (o.size > 22) Object.assign(o, { size: 22, h: 46 });
                else list.pop();
            }
            if (list.length) y += 18 + pills(g, list, X, y + 18, bw, o);
        }
        const by = (side ? Math.max(top + h, y) : y) + (st ? 60 : 40);
        g.font = font(700, bs, HEAD);
        g.fillStyle = t.ink;
        g.fillText(big, M - 4, by + bs * 0.78);
        g.font = font(400, fit(g, c.caption || c.d.historyLine, max, 36, 400));
        g.globalAlpha = 0.85;
        g.fillText(c.caption || c.d.historyLine, M, by + bs * 0.78 + 56);
        g.globalAlpha = 1;
        const a = by + bs * 0.78 + 110,
            bh = (foot - 76 - a) / hi.length,
            mx = Math.max(...hi.map((x) => x.seconds));
        hi.forEach((e, i) => {
            const last = i === hi.length - 1,
                yy = a + i * bh,
                hh = Math.min(bh * 0.72, 96),
                full = max * (0.28 + (0.72 * e.seconds) / mx);
            g.fillStyle = last ? CORAL : t.ink === '#fff' ? 'rgba(255,255,255,.2)' : 'rgba(20,24,36,.16)';
            rr(g, M, yy, full, hh, 14);
            g.fill();
            g.fillStyle = last ? '#2a1015' : t.ink;
            g.font = font(last ? 700 : 500, Math.min(44, hh * 0.56));
            g.textAlign = 'right';
            g.fillText(fmt(e.seconds), M + full - 22, yy + hh * 0.68);
            g.textAlign = 'left';
            g.font = font(400, Math.min(32, hh * 0.44));
            g.fillText(e.label, M + 24, yy + hh * 0.66);
        });
        signature(g, c, M, foot, W - 2 * M, t.ink, 34, 0.94);
    },
};

// ---------- OVERLAYS: what people paste over their photo today, drawn properly. make(c) -> {w, h, draw(g)}; the same thing is the transparent sticker
const mg = mk(8, 8).getContext('2d');
const OT = {
    white: { bg: '#fff', ink: INK, pill: '#ffecec' },
    night: { bg: 'rgba(24,31,48,.86)', ink: '#fff', pill: 'rgba(255,255,255,.17)' },
    coral: { bg: CORAL, ink: '#2a1015', pill: 'rgba(255,255,255,.45)' },
};
const otone = (c) => {
    const p = palette(c.art || c.pic);

    if (c.tone === 'pale') return { bg: p.pale, ink: p.deep, pill: '#fff' };
    if (c.tone === 'mid') return { bg: p.mid, ink: '#fff', pill: 'rgba(255,255,255,.2)' };

    return OT[c.tone] || OT.white;
};
const lines = (g, b, x, y, w, fam) => {
    g.font = font(w, b.size, fam);
    b.lines.forEach((l, i) => g.fillText(l, x, y + b.size * 0.8 + i * b.lh));
    return y + b.lines.length * b.lh;
};
const foot2 = (g, c, x, w, y, ink) => signature(g, c, x, y, w, ink, 32, 0.88, { min: 24 });
const OV = {
    card: {
        tones: true,
        types: true,
        whole: true,
        base: { story: 0.85, post: 0.62, square: 0.54 },
        make(c) {
            const g = mg,
                w = 860,
                P = 54,
                iw = w - 2 * P,
                t = otone(c),
                T = mainText(c.d, c.show),
                list = facts(c.d, c.show),
                ts = fit(g, T, iw, 176, 800, HEAD),
                nm = c.show.puzzle && block(g, c.d.puzzle, iw, 48, 600, 2, HEAD),
                mt = metaText(c.d, c.show),
                ph = pills(g, list, 0, 0, iw, { measure: true, h: 56, size: 29 }),
                cap = c.caption && block(g, c.caption, iw, 36, 400, 2);
            const h =
                P +
                ts * 0.74 +
                26 +
                (nm ? nm.lines.length * nm.lh + 2 : 0) +
                (mt ? 48 : 0) +
                (cap ? cap.lines.length * cap.lh + 12 : 0) +
                (ph ? ph + 24 : 0) +
                92;
            return {
                w,
                h,
                draw(g) {
                    g.save();
                    shadow(g, 46, 16, 'rgba(0,0,0,.30)');
                    g.fillStyle = t.bg;
                    rr(g, 0, 0, w, h, 44);
                    g.fill();
                    g.restore();
                    g.fillStyle = t.ink;
                    g.textAlign = 'left';
                    let y = P + ts * 0.74;
                    g.font = font(800, ts, HEAD);
                    g.fillText(T, P - ts * 0.03, y);
                    y += 26;
                    if (nm) y = lines(g, nm, P, y + 4, 600, HEAD) - 2;
                    if (mt) {
                        g.globalAlpha = 0.78;
                        g.font = font(400, fit(g, mt, iw, 34, 400));
                        g.fillText(mt, P, y + 36);
                        g.globalAlpha = 1;
                        y += 48;
                    }
                    if (cap) y = lines(g, cap, P, y + 10, 400) + 2;
                    if (ph) {
                        pills(g, list, P, y + 14, iw, { bg: t.pill, ink: t.ink, h: 56, size: 29 });
                        y += ph + 24;
                    }
                    foot2(g, c, P, iw, h - 40, t.ink);
                },
            };
        },
    },
    box: {
        tones: true,
        types: true,
        whole: true,
        base: { story: 0.85, post: 0.66, square: 0.58 },
        make(c) {
            const g = mg,
                w = 940,
                P = 34,
                t = otone(c),
                [aw, ah] = contain(c.art, 330, 264),
                X = P + aw + 36,
                iw = w - X - P - 6,
                T = mainText(c.d, c.show),
                ts = fit(g, T, iw, 128, 800, HEAD),
                nm = c.show.puzzle && block(g, c.d.puzzle, iw, 40, 600, 3, HEAD, 26),
                mt = metaText(c.d, c.show),
                list = facts(c.d, c.show).map((f) => f[0]),
                cap = [c.caption, ...list].filter(Boolean).join(' · '),
                cl = cap && block(g, cap, w - 2 * P - 12, 31, 500, 2),
                th = ts * 0.74 + 22 + (nm ? nm.lines.length * nm.lh : 0) + (mt ? 44 : 0),
                top = Math.max(ah, th),
                h = P + top + (cl ? cl.lines.length * cl.lh + 22 : 0) + 86;
            return {
                w,
                h,
                draw(g) {
                    g.save();
                    shadow(g, 46, 16, 'rgba(0,0,0,.30)');
                    g.fillStyle = t.bg;
                    rr(g, 0, 0, w, h, 40);
                    g.fill();
                    g.restore();
                    g.save();
                    rr(g, P, P + (top - ah) / 2, aw, ah, 16);
                    g.clip();
                    cover(g, c.art, P, P + (top - ah) / 2, aw, ah);
                    g.restore();
                    let y = P + (top - th) / 2 + ts * 0.74;
                    g.fillStyle = t.ink;
                    g.textAlign = 'left';
                    g.font = font(800, ts, HEAD);
                    g.fillText(T, X - ts * 0.03, y);
                    y += 22;
                    if (nm) y = lines(g, nm, X, y + 2, 600, HEAD);
                    if (mt) {
                        g.globalAlpha = 0.78;
                        const z = fit(g, mt, iw, 31, 400);
                        g.font = font(400, z);
                        g.fillText(mt, X, y + 32);
                        g.globalAlpha = 1;
                    }
                    if (cl) lines(g, cl, P + 6, P + top + 20, 500);
                    foot2(g, c, P + 6, w - 2 * P - 12, h - 34, t.ink);
                },
            };
        },
    },
    clear: {
        tones: false,
        types: true,
        whole: true,
        base: { story: 0.82, post: 0.62, square: 0.54 },
        make(c) {
            const g = mg,
                w = 880,
                T = mainText(c.d, c.show),
                ts = fit(g, T, w, 216, 800, HEAD),
                nm = c.show.puzzle && block(g, c.d.puzzle, w, 56, 600, 2, HEAD),
                f = [
                    metaText(c.d, c.show).replace('   ', ', ').replace(/ /g, '\u00a0'),
                    ...facts(c.d, c.show).map((x) => x[0]),
                ].filter(Boolean),
                fl = f.length ? block(g, f.join(' · '), w, 36, 500, 3) : null,
                cap = c.caption && block(g, c.caption, w, 40, 500, 2),
                h =
                    ts * 0.74 +
                    24 +
                    (nm ? nm.lines.length * nm.lh + 4 : 0) +
                    (fl ? fl.lines.length * fl.lh + 8 : 0) +
                    (cap ? cap.lines.length * cap.lh + 8 : 0) +
                    66;
            return {
                w,
                h,
                clear: true,
                draw(g, ink = '#fff') {
                    g.save();
                    const sh = ink === '#fff' ? 'rgba(0,0,0,.62)' : 'rgba(255,255,255,.75)';
                    shadow(g, 22, 3, sh);
                    g.fillStyle = ink;
                    g.textAlign = 'left';
                    let y = 0;
                    if (nm) y = lines(g, nm, 0, 0, 600, HEAD) + 12;
                    y += ts * 0.74;
                    g.font = font(800, ts, HEAD);
                    g.fillText(T, -ts * 0.03, y);
                    y += 18;
                    if (fl) y = lines(g, fl, 0, y + 6, 500) + 4;
                    if (cap) y = lines(g, cap, 0, y + 4, 500) + 4;
                    foot2(g, c, 0, w, h - 8, ink);
                    g.restore();
                },
            };
        },
    },
    stamp: {
        tones: true,
        auto: CORAL,
        types: true,
        whole: true,
        base: { story: 0.46, post: 0.38, square: 0.34 },
        make(c) {
            const R = 250,
                w = R * 2,
                t = c.tone && c.tone !== 'auto' ? otone(c) : OT.coral;
            return {
                w,
                h: w,
                draw(g) {
                    const T = mainText(c.d, c.show);
                    g.save();
                    g.translate(R, R);
                    shadow(g, 40, 14, 'rgba(0,0,0,.34)');
                    g.fillStyle = t.bg;
                    g.beginPath();
                    for (let i = 0; i <= 96; i++) {
                        const a = (i / 96) * Math.PI * 2,
                            r = R - 6 + Math.cos(a * 24) * 6;
                        g.lineTo(Math.cos(a) * r, Math.sin(a) * r);
                    }
                    g.closePath();
                    g.fill();
                    noShadow(g);
                    g.strokeStyle = t.ink;
                    g.globalAlpha = 0.55;
                    g.lineWidth = 3;
                    g.beginPath();
                    g.arc(0, 0, R - 66, 0, 7);
                    g.stroke();
                    g.globalAlpha = 1;
                    g.fillStyle = t.ink;
                    g.textAlign = 'center';
                    const r = R - 48;
                    const long = (txt, sz) => {
                        g.font = font(600, sz);
                        return [...txt].reduce((a, ch) => a + g.measureText(ch).width + 1.5, 0);
                    };
                    const arc = (txt, top, sz) => {
                        const tot = long(txt, sz);
                        let a = (top ? -Math.PI / 2 : Math.PI / 2) + ((top ? -1 : 1) * tot) / r / 2;
                        for (const ch of txt) {
                            const q = (g.measureText(ch).width + 1.5) / r;
                            a += ((top ? 1 : -1) * q) / 2;
                            g.save();
                            g.rotate(a + (top ? Math.PI / 2 : -Math.PI / 2));
                            g.fillText(ch, 0, top ? -r + sz * 0.3 : r + sz * 0.42 - 2);
                            g.restore();
                            a += ((top ? 1 : -1) * q) / 2;
                        }
                    };
                    const nm = c.show.puzzle ? c.d.puzzle : c.show.name ? c.d.player : '';
                    let left = 2 * Math.PI * r - 70; // round the edge, with a gap on both sides
                    if (nm) {
                        g.font = font(600, 34);
                        const tw = g.measureText(nm).width;
                        let sz = Math.min(34, (34 * (R * 3.3)) / Math.max(tw, 1));
                        // A very long one never runs into the site's name
                        while (sz > 8 && long(nm, sz) > left - long(SITE, 30)) sz -= 0.5;
                        left -= long(nm, sz);
                        arc(nm, true, sz);
                    }
                    const site = SITE + addressOf(c);
                    arc(long(site, 30) <= left ? site : SITE, false, 30);
                    const z = fit(g, T, (R - 80) * 1.86, 116, 800, HEAD);
                    g.font = font(800, z, HEAD);
                    g.fillText(T, 0, z * 0.36);
                    g.font = font(500, 32);
                    if (c.show.pieces) g.fillText(c.d.piecesLine, 0, -z * 0.36 - 24);
                    const list = facts(c.d, c.show),
                        // A competition's name is too long for a stamp
                        f = list.find(([, k]) => k !== 'event' && k !== 'round') ?? list.find(([, k]) => k === 'round') ?? list[0];
                    const s = c.caption || (f && f[0]);
                    if (s) {
                        // Two lines at most, the rest of a long text has no place on a stamp
                        const room = (R - 90) * 1.5;
                        let b = block(g, s, room, 32, 600, 1, undefined, 24);
                        if (b.lines.length > 1) b = block(g, s, room, 26, 600, 2, undefined, 20);
                        const said = b.lines.length > 2 ? [b.lines[0], shorten(g, b.lines.slice(1).join(' '), room)] : b.lines;
                        said.forEach((line, i) => g.fillText(line, 0, z * 0.36 + 46 + (said.length > 1 ? 0 : 6) + i * b.size * 1.06));
                    }
                    g.restore();
                },
            };
        },
    },
    note: {
        tones: false,
        rot: -0.035,
        whole: true,
        base: { story: 0.68, post: 0.52, square: 0.46 },
        make(c) {
            const g = mg,
                w = 760,
                P = 54,
                iw = w - 2 * P,
                T = mainText(c.d, c.show),
                big = c.caption || T,
                hs = block(g, big, iw, c.caption ? 92 : 190, 700, 2, HAND, 44),
                f = [
                    c.caption && T,
                    c.show.pieces && c.d.piecesLine,
                    c.show.brand && c.d.brand,
                    ...facts(c.d, c.show).map((x) => x[0]),
                ].filter(Boolean),
                nm = c.show.puzzle && block(g, c.d.puzzle, iw, 68, 700, 2, HAND, 36),
                fl = within(g, f, iw, 54, 500, 4, 34, HAND, ', '),
                h =
                    62 +
                    hs.lines.length * hs.size * 0.84 +
                    (nm ? nm.lines.length * nm.size * 0.95 + 6 : 0) +
                    (fl ? fl.lines.length * fl.size * 0.98 + 10 : 0) +
                    92;
            return {
                w,
                h,
                draw(g) {
                    g.save();
                    shadow(g, 40, 16, 'rgba(0,0,0,.32)');
                    g.fillStyle = '#fffdf6';
                    g.fillRect(0, 0, w, h);
                    g.restore();
                    g.fillStyle = 'rgba(254,105,106,.62)';
                    g.save();
                    g.translate(w / 2, 4);
                    g.rotate(0.03);
                    g.fillRect(-105, -30, 210, 60);
                    g.restore();
                    g.fillStyle = '#28303f';
                    g.textAlign = 'left';
                    let y = 62;
                    g.font = font(700, hs.size, HAND);
                    hs.lines.forEach((l, i) => g.fillText(l, P, y + hs.size * 0.72 + i * hs.size * 0.84));
                    y += hs.lines.length * hs.size * 0.84;
                    if (nm) {
                        g.font = font(700, nm.size, HAND);
                        nm.lines.forEach((l, i) => g.fillText(l, P, y + nm.size * 0.78 + i * nm.size * 0.95));
                        y += nm.lines.length * nm.size * 0.95 + 6;
                    }
                    if (fl) {
                        g.fillStyle = '#5a6375';
                        g.font = font(500, fl.size, HAND);
                        fl.lines.forEach((l, i) => g.fillText(l, P, y + fl.size * 0.78 + i * fl.size * 0.98));
                    }
                    signature(g, c, P, h - 36, w - 2 * P, '#28303f', 46, 0.8, { weight: 700, fam: HAND, markY: h - 38, markInk: INK });
                },
            };
        },
    },
};
// the photo under an overlay: filled, or whole on a soft copy of itself
// Whether the photo starts whole on its ground instead of filling the picture
function startsWhole(picture, fmt, style) {
    const [W, H] = FORMATS[fmt],
        [iw, ih] = size(picture),
        r = iw / ih;

    return RS[style]?.whole === true || Math.min(W / H / r, r / (W / H)) < 0.62;
}
function photoGround(g, W, H, c) {
    const [iw, ih] = size(c.pic),
        r = iw / ih,
        whole = c.whole ?? startsWhole(c.pic, c.fmt, c.style);
    if (!whole) {
        cover(g, c.pic, 0, 0, W, H, c.view);
        return;
    }
    g.imageSmoothingQuality = 'high';
    g.drawImage(blurred(c.pic), -W * 0.18, -H * 0.18, W * 1.36, H * 1.36);
    g.fillStyle = 'rgba(12,16,28,.34)';
    g.fillRect(0, 0, W, H);
    const [w, h] = contain(c.pic, W, H);
    let x = (W - w) / 2,
        y = r > W / H ? Math.max(c.fmt === 'story' ? SAFE.story[0] + 40 : 0, (H - h) * (c.fmt === 'story' ? 0.36 : 0.0)) : 0;
    // The photo makes room for a large label: it goes up or to the side as far as that keeps the puzzle free
    if (c.room) {
        x = Math.max(0, Math.min(x, W - w - c.room[0] - 30));
        y = Math.max(0, Math.min(y, H - SAFE[c.fmt][1] * 0.8 - h - c.room[1] - 20));
    }
    cover(g, c.pic, x, y, w, h, c.view);
}
// the calmest place: little detail under it, away from the middle where the puzzle usually lies
const placeCache = new Map();
function calm(W, H, c, bw, bh) {
    const key = [
        c.pic.dataset?.id || c.picKey,
        c.fmt,
        Math.round(bw),
        Math.round(bh),
        c.view?.x,
        c.view?.y,
        c.view?.zoom,
        c.whole ?? RS[c.style]?.whole,
        c.corners,
        c.picKey,
    ].join();
    if (placeCache.has(key)) return placeCache.get(key);
    const gw = 54,
        gh = Math.round((54 * H) / W),
        cv = mk(gw, gh),
        q = cv.getContext('2d', { willReadFrequently: true });
    q.scale(gw / W, gh / H);
    photoGround(q, W, H, c);
    const d = q.getImageData(0, 0, gw, gh).data,
        L = new Float32Array(gw * gh),
        E = new Float64Array((gw + 1) * (gh + 1)),
        M = new Float64Array((gw + 1) * (gh + 1));
    for (let i = 0; i < L.length; i++) L[i] = 0.3 * d[i * 4] + 0.59 * d[i * 4 + 1] + 0.11 * d[i * 4 + 2];
    const sat = (i) => Math.max(d[i * 4], d[i * 4 + 1], d[i * 4 + 2]) - Math.min(d[i * 4], d[i * 4 + 1], d[i * 4 + 2]);
    for (let y = 0; y < gh; y++)
        for (let x = 0; x < gw; x++) {
            const i = y * gw + x,
                e =
                    Math.abs(L[i] - L[y * gw + Math.min(gw - 1, x + 1)]) +
                    Math.abs(L[i] - L[Math.min(gh - 1, y + 1) * gw + x]) +
                    sat(i) * 0.32,
                k = y * (gw + 1) + x;
            E[k + gw + 2] = e + E[k + 1] + E[k + gw + 1] - E[k];
            M[k + gw + 2] = L[i] + M[k + 1] + M[k + gw + 1] - M[k];
        }
    const sum = (A, x, y, w, h) =>
            A[(y + h) * (gw + 1) + x + w] - A[y * (gw + 1) + x + w] - A[(y + h) * (gw + 1) + x] + A[y * (gw + 1) + x],
        [sT, sB] = SAFE[c.fmt],
        w = Math.min(gw - 2, Math.round((bw / W) * gw)),
        h = Math.min(gh - 2, Math.round((bh / H) * gh)),
        m = Math.round(gw * 0.055),
        y0 = Math.round(((sT * 0.8) / H) * gh),
        y1 = Math.round(((H - sB * 0.8) / H) * gh) - h;
    let best = null;
    const right = Math.max(m, gw - m - w),
        low = Math.max(1, y1),
        high = Math.min(y0, low);
    for (let y = high; y <= low; y++)
        for (let x = m; x <= right; x++) {
            // A large label takes the corner with the most room, whole out of the middle
            if (c.corners && ((x !== m && x !== right) || (y !== high && y !== low))) continue;
            const cx = (x + w / 2) / gw - 0.5,
                cy = (y + h / 2) / gh - 0.46,
                v =
                    sum(E, x, y, w, h) / (w * h) +
                    26 * Math.exp(-((cx * cx) / 0.08 + (cy * cy) / 0.05)) -
                    5 * (y / gh) +
                    9 * Math.abs(cx);
            if (!best || v < best.v) best = { v, x, y };
        }
    const r = { x: (best.x + w / 2) / gw, y: (best.y + h / 2) / gh, dark: sum(M, best.x, best.y, w, h) / (w * h) < 150 };
    placeCache.set(key, r);
    return r;
}
// A label as a style: over the photo, in a calm place of it, and alone as the see-through sticker
function addLabel(k, label) {
    OV[k] = label;
    RS['on_' + k] = {
        tones: label.tones,
        types: label.types,
        auto: label.auto,
        whole: label.whole,
        overlay: k,
        draw(g, W, H, c) {
            const o = label.make(c),
                u = c.ov || {},
                // As large as in a story when the whole photo leaves the room for it, else it keeps off the puzzle
                [w, h] = contain(c.pic, W, H),
                free = (c.whole ?? startsWhole(c.pic, c.fmt, c.style)) ? Math.max((H - SAFE[c.fmt][1] * 0.8 - 44 - h * (1 - emptyFoot(c.pic))) / o.h, (W - w - 100) / o.w) : Infinity,
                base = Math.max(W * label.base[c.fmt], Math.min(W * label.base.story * (c.fmt === 'story' ? 1 : 0.86), free * o.w)),
                // With much to tell a label is narrower: it never covers more than half of the picture's height
                s = Math.min(base / o.w, (H * 0.5) / o.h) * (u.s || 1);
            if (label.corners?.includes(c.fmt)) c = { ...c, corners: true };
            if (label.whole) c = { ...c, room: [o.w * (s / (u.s || 1)), o.h * (s / (u.s || 1))] };
            photoGround(g, W, H, c);
            // Instagram gets the label as a sticker of its own
            if (c.withoutLabel) return null;
            const a = u.x == null ? calm(W, H, c, o.w * s, o.h * s) : u,
                rot = u.rot ?? label.rot ?? 0;
            if (o.clear && c.shade !== false) {
                const gr = g.createRadialGradient(0, 0, 0, 0, 0, 1);
                gr.addColorStop(0, 'rgba(10,14,24,.42)');
                gr.addColorStop(0.55, 'rgba(10,14,24,.26)');
                gr.addColorStop(1, 'rgba(10,14,24,0)');
                g.save();
                g.translate(a.x * W, a.y * H);
                g.scale(o.w * s * 0.95, o.h * s * 1.05);
                g.fillStyle = gr;
                g.fillRect(-1, -1, 2, 2);
                g.restore();
            }
            g.save();
            g.translate(a.x * W, a.y * H);
            g.rotate(rot);
            g.scale(s, s);
            g.translate(-o.w / 2, -o.h / 2);
            o.draw(g);
            g.restore();
            return { x: a.x, y: a.y, w: o.w * s, h: o.h * s, rot, s: u.s || 1 };
        },
    };
}
for (const k in OV) addLabel(k, OV[k]);
function sticker(c, k, width = 1080) {
    TYPE = (OV[k].types && TYPES[c.type]) || RUBIK;
    try {
        return drawSticker(c, k, width);
    } finally {
        TYPE = RUBIK;
    }
}
function drawSticker(c, k, width) {
    const o = OV[k].make(c),
        pad = 60,
        rot = OV[k].rot || 0,
        s = width / (o.w + 2 * pad),
        cv = mk(width, (o.h + 2 * pad) * s),
        g = cv.getContext('2d');
    g.scale(s, s);
    g.translate(pad + o.w / 2, pad + o.h / 2);
    g.rotate(rot);
    g.translate(-o.w / 2, -o.h / 2);
    o.draw(g);
    return cv;
}

// 8 All my numbers: for everybody who screenshots the whole result page today
RS.all = {
    types: true,
    tones: true,
    draw(g, W, H, c) {
        const st = c.fmt === 'story',
            [sT, sB] = SAFE[c.fmt],
            M = 60,
            max = W - 2 * M,
            t = tone(c, 'pale'),
            light = t.ink !== '#fff',
            tile = light ? '#fff' : 'rgba(255,255,255,.12)',
            d = c.d,
            s = c.show,
            sq = c.fmt === 'square';
        g.fillStyle = t.bg;
        g.fillRect(0, 0, W, H);
        const tiles = FACTS.filter((k) => s[k] && d.tiles[k]).map((k) => d.tiles[k]),
            // With more than six of them three in a row, else they are too flat to read
            cols = tiles.length > 6 ? 3 : 2,
            rowsN = Math.ceil(tiles.length / cols);
        const top = st ? sT - 70 : 54,
            foot = H - (st ? sB - 30 : 54),
            T = mainText(d, s),
            hist0 = s.time && d.history?.length > 1,
            hh = st
                ? Math.max(360, foot - 74 - top - 300 - rowsN * (tiles.length > 4 ? 150 : 190) - (hist0 ? 320 : 0) - (c.caption ? 90 : 0))
                : sq
                  ? 300
                  : 360,
            [pw, ph] = contain(c.pic, st ? max : max * 0.46, hh),
            px = st ? (W - pw) / 2 : M,
            X = st ? M : M + pw + 44,
            iw = W - M - X;
        g.save();
        shadow(g, 40, 16, 'rgba(20,24,36,.28)');
        g.fillStyle = '#fff';
        rr(g, px, top, pw, ph, 18);
        g.fill();
        g.restore();
        g.save();
        rr(g, px, top, pw, ph, 18);
        g.clip();
        cover(g, c.pic, px, top, pw, ph, c.view);
        g.restore();
        const ts = fit(g, T, st ? iw * 0.62 : iw, st ? 176 : 170, 800, HEAD),
            mt = [s.brand && d.brand, s.pieces && d.piecesLine, s.date && d.facts.date].filter(Boolean);
        let y, th;
        g.fillStyle = t.ink;
        g.textAlign = 'left';
        if (st) {
            g.font = font(800, ts, HEAD);
            const tw = g.measureText(T).width,
                nx = M + tw + 40,
                nw = W - M - nx,
                nm = s.puzzle && block(g, d.puzzle, nw, 46, 600, 3, HEAD, 26),
                col = (nm ? nm.lines.length * nm.lh : 0) + mt.length * 40;
            th = Math.max(ts * 0.74, col);
            y = top + ph + 44;
            g.font = font(800, ts, HEAD);
            g.fillText(T, M - ts * 0.03, y + ts * 0.74 + (th - ts * 0.74) / 2);
            let yy = y + (th - col) / 2;
            if (nm) yy = lines(g, nm, nx, yy, 600, HEAD);
            g.globalAlpha = 0.8;
            for (const m of mt) {
                g.font = font(400, fit(g, m, nw, 32, 400));
                g.fillText(shorten(g, m, nw), nx, yy + 32);
                yy += 40;
            }
            g.globalAlpha = 1;
            th += ph + 44;
        } else {
            const nm = s.puzzle && block(g, d.puzzle, iw, 50, 600, 4, HEAD, 28);
            th = ts * 0.74 + 26 + (nm ? nm.lines.length * nm.lh + 6 : 0) + mt.length * 44;
            y = top + Math.max(0, (ph - th) / 2);
            g.font = font(800, ts, HEAD);
            g.fillText(T, X - ts * 0.03, y + ts * 0.74);
            y += ts * 0.74 + 26;
            if (nm) y = lines(g, nm, X, y, 600, HEAD) + 6;
            g.globalAlpha = 0.8;
            for (const m of mt) {
                g.font = font(400, fit(g, m, iw, 34, 400));
                g.fillText(shorten(g, m, iw), X, y + 34);
                y += 44;
            }
            g.globalAlpha = 1;
        }
        y = top + Math.max(ph, th) + 34;
        const cap = c.caption && block(g, c.caption, max, 44, 500, 2);
        let bot = foot - 74;
        if (cap) {
            bot -= cap.lines.length * cap.lh + 20;
            g.fillStyle = t.ink;
            lines(g, cap, M, bot + 18, 500);
        }
        const gap = 20,
            earlier = s.time && d.history?.length > 1 ? d.history : null,
            // The bars only where the tiles keep a height to be read in
            hist = earlier && (bot - y) * 0.58 - gap * rowsN >= rowsN * 92 ? earlier : null,
            hH = hist ? Math.min(330, (bot - y) * 0.42) : 0,
            thh = Math.min(230, (bot - y - (hist ? hH + gap : 0) - gap * (rowsN - 1)) / rowsN);
        let free = bot - y - rowsN * thh - gap * (rowsN - 1) - (hist ? hH + gap : 0);
        y += Math.max(0, free * 0.35);
        tiles.forEach(([a, b], i) => {
            const row = Math.floor(i / cols),
                beside = Math.min(cols, tiles.length - row * cols),
                w = (max - gap * (beside - 1)) / beside,
                x = M + (i % cols) * (w + gap),
                yy = y + row * (thh + gap);
            g.save();
            if (light) shadow(g, 24, 8, 'rgba(20,24,36,.10)');
            g.fillStyle = tile;
            rr(g, x, yy, w, thh, 28);
            g.fill();
            g.restore();
            let z = fit(g, a, w - 64, Math.min(86, thh * 0.42), 700),
                bl = within(g, [b], w - 64, Math.max(20, Math.min(32, thh * 0.18)), 400, 2, 16);
            const high = () => z * 0.74 + 16 + bl.lines.length * bl.lh;
            while (high() > thh - 12 && bl.size > 14) {
                z = Math.max(24, z * 0.94);
                bl = within(g, [b], w - 64, bl.size - 1, 400, 2, bl.size - 1);
            }
            const y0 = yy + (thh - high()) / 2;
            g.fillStyle = t.ink;
            g.textAlign = 'left';
            g.font = font(700, z);
            g.fillText(a, x + 32, y0 + z * 0.74);
            g.globalAlpha = 0.8;
            lines(g, bl, x + 32, y0 + z * 0.74 + 16, 400);
            g.globalAlpha = 1;
        });
        if (hist) {
            const yy = y + rowsN * (thh + gap),
                n = hist.length,
                hi = hist.slice(-6),
                mx = Math.max(...hi.map((h) => h.seconds)),
                mn = Math.min(...hi.map((h) => h.seconds)),
                cw = (max - 64) / hi.length;
            g.save();
            if (light) shadow(g, 24, 8, 'rgba(20,24,36,.10)');
            g.fillStyle = tile;
            rr(g, M, yy, max, hH, 28);
            g.fill();
            g.restore();
            hi.forEach((h, i) => {
                const l = i === hi.length - 1,
                    bh = (hH - 128) * (0.35 + (0.65 * (h.seconds - mn * 0.9)) / (mx - mn * 0.9)),
                    x = M + 32 + i * cw;
                g.fillStyle = l ? CORAL : light ? '#dfe4ec' : 'rgba(255,255,255,.25)';
                rr(g, x + 10, yy + hH - 56 - bh, cw - 20, bh, 12);
                g.fill();
                g.fillStyle = t.ink;
                g.textAlign = 'center';
                g.font = font(l ? 700 : 500, 32);
                g.fillText(fmt(h.seconds), x + cw / 2, yy + hH - 56 - bh - 14);
                g.font = font(400, 27);
                g.globalAlpha = 0.75;
                g.fillText(h.label, x + cw / 2, yy + hH - 20);
                g.globalAlpha = 1;
            });
            g.textAlign = 'left';
        }
        signature(g, c, M, foot, W - 2 * M, t.ink, 36, 0.96);
    },
};

function render(canvas, o, scale = 1) {
    const [W, H] = FORMATS[o.fmt];
    if (canvas.width !== Math.round(W * scale)) canvas.width = Math.round(W * scale);
    if (canvas.height !== Math.round(H * scale)) canvas.height = Math.round(H * scale);
    const g = canvas.getContext('2d');
    g.setTransform(1, 0, 0, 1, 0, 0);
    g.clearRect(0, 0, canvas.width, canvas.height);
    g.scale(scale, scale);
    g.textBaseline = 'alphabetic';
    g.textAlign = 'left';
    noShadow(g);
    TYPE = (RS[o.style].types && TYPES[o.type]) || RUBIK;
    try {
        return RS[o.style].draw(g, W, H, o);
    } finally {
        TYPE = RUBIK;
    }
}
// Before the first drawing: a canvas never swaps a font in by itself. Only the parts of a font the texts need are fetched
const fonts = (text, more = []) =>
    Promise.race([
        Promise.all(
            ['400 40px "Rubik Picture"', '700 40px "Caveat"', ...more].map((f) =>
                document.fonts.load(f, `${text} 0123456789:.,#`).catch(() => 0),
            ),
        ),
        // A font that does not come: drawn with another one rather than never
        new Promise((resolve) => {
            setTimeout(resolve, FONT_WAIT);
        }),
    ]);
const FONT_WAIT = 4000;
// Big enough for every size of the picture, small enough for the memory a phone gives a page
const MAX_SIDE = 1600;
// A picture that does not come must not keep the editor waiting
const MAX_WAIT = 12000;
const load = (src, side = MAX_SIDE) =>
    new Promise((ok, no) => {
        const i = new Image(),
            late = setTimeout(() => no(new DOMException('The picture did not come', 'TimeoutError')), MAX_WAIT);
        i.onload = () => {
            clearTimeout(late);
            const [w, h] = size(i),
                k = Math.min(1, side / Math.max(w, h)),
                c = mk(w * k, h * k),
                g = c.getContext('2d');
            if (!w || !h || !g) return no(new Error('The picture has no size'));
            g.imageSmoothingQuality = 'high';
            g.drawImage(i, 0, 0, c.width, c.height);
            c.dataset.id = src;
            ok(c);
        };
        i.onerror = () => {
            clearTimeout(late);
            no(new Error('The picture could not be loaded'));
        };
        i.src = src;
    });

// The page is left: nothing of its pictures stays in memory
const forget = () => {
    prepared.clear();
    placeCache.clear();
    if (aside) aside.width = 0;
};

export { FORMATS, RS as STYLES, TYPES, size, startsWhole, sticker, render, prepare, look, looksSame, palette, fonts, load, setLogo, forget, fmt };
// For the month's carousel (carousel.js), which draws with the same hand
export { CORAL, INK, RUBIK, HAND, font, mk, rr, fit, block, hsl, cover, contain, shadow, noShadow, scratch, signature };
// For the styles of styles.js
export { addressOf, brand, column, emptyFoot, HEAD, NAVY, SAFE, SERIF, TALL, OT, addLabel, brandWidth, facts, foot2, mainText, metaText, mg, pills, shorten, textBlock, tone, who, within, FACTS };
