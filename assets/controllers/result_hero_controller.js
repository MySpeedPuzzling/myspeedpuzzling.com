import { Controller } from '@hotwired/stimulus';
import { prefersReducedMotion } from '../reduced_motion.js';

const STORAGE_KEY = 'msp-result-landed';
const REMEMBER = 40;
const PICTURE_WAIT_MS = 1200;
const LANDING_MS = 1300;

/**
 * The top of the result page (templates/result_page/_hero.html.twig, docs/features/result-page.md): right after a save
 * the last piece drops into the puzzle's picture - once per result, only over the box picture, only when the picture is
 * there in time. Everything is decoration: the time, the words and Share are in the page before this runs, and a
 * picture that fails leaves a soft colour in its place.
 */
export default class extends Controller {
    static targets = ['picture', 'image', 'copy'];

    static values = {
        celebrate: Boolean,
        timeId: String,
    };

    connect() {
        this.connected = true;

        if (!this.hasImageTarget) {
            return;
        }

        if (this.imageTarget.complete && this.imageTarget.naturalWidth === 0) {
            this.withoutPicture();

            return;
        }

        if (this.celebrateValue && !prefersReducedMotion() && this.firstTime()) {
            this.land();
        }
    }

    disconnect() {
        this.connected = false;
        clearTimeout(this.waiting);
        clearTimeout(this.landing);
        this.tidy();
    }

    withoutPicture() {
        this.pictureTarget.classList.add('is-empty');
        this.imageTarget.hidden = true;
        this.element.classList.add('is-plain');
    }

    async land() {
        const late = new Promise((resolve) => {
            this.waiting = setTimeout(() => resolve(false), PICTURE_WAIT_MS);
        });
        const ready = this.imageTarget.decode().then(() => true, () => false);

        if (!(await Promise.race([ready, late])) || !this.connected) {
            return;
        }

        const pieces = this.cutPiece();

        if (pieces === null) {
            return;
        }

        this.pictureTarget.append(...pieces);
        this.element.classList.add('is-landing');
        this.landing = setTimeout(() => this.tidy(), LANDING_MS);
    }

    tidy() {
        this.element.classList.remove('is-landing');
        this.element.querySelectorAll('.rp-piece').forEach((piece) => piece.remove());
    }

    /**
     * The hole and the piece as two small canvases over the picture, the piece cut out of what the picture shows there
     */
    cutPiece() {
        const image = this.imageTarget;
        // object-fit: contain - the picture inside the element, as the stylesheet shows it
        const scale = Math.min(image.clientWidth / image.naturalWidth, image.clientHeight / image.naturalHeight);
        const width = image.naturalWidth * scale;
        const height = image.naturalHeight * scale;
        const x = image.offsetLeft + (image.clientWidth - width) / 2;
        const y = image.offsetTop + (image.clientHeight - height) / 2;
        // A whole portrait picture is narrow on a phone (about 110 px): the piece stays big enough to be seen falling
        const side = Math.max(34, Math.round(Math.min(width, 520) * .2));

        if (width < side * 2.7 || height < side * 1.8) {
            return null;
        }

        const margin = Math.round(side * .3);
        const size = side + 2 * margin;
        const left = Math.round(x + width * .62 - size / 2);
        const top = Math.round(y + height * .38 - size / 2);
        const ratio = Math.min(2, window.devicePixelRatio || 1);
        const path = piecePath(margin, side);
        const layer = (className) => {
            const canvas = document.createElement('canvas');
            canvas.className = className;
            canvas.setAttribute('aria-hidden', 'true');
            canvas.width = canvas.height = size * ratio;
            Object.assign(canvas.style, { left: `${left}px`, top: `${top}px`, width: `${size}px`, height: `${size}px` });
            const context = canvas.getContext('2d');
            context?.scale(ratio, ratio);

            return [canvas, context];
        };

        const [hole, holeContext] = layer('rp-piece rp-piece--hole');
        const [piece, pieceContext] = layer('rp-piece');

        if (!holeContext || !pieceContext) {
            return null;
        }

        holeContext.fillStyle = 'rgba(43, 52, 69, .5)';
        holeContext.fill(path);

        pieceContext.save();
        pieceContext.clip(path);
        pieceContext.drawImage(image, x - left, y - top, width, height);
        pieceContext.restore();
        pieceContext.strokeStyle = 'rgba(255, 255, 255, .7)';
        pieceContext.stroke(path);

        return [hole, piece];
    }

    /** Once per result: a reload or Back shows the finished picture. Without storage it may play again - harmless */
    firstTime() {
        try {
            const seen = JSON.parse(window.localStorage.getItem(STORAGE_KEY) ?? '[]');

            if (seen.includes(this.timeIdValue)) {
                return false;
            }

            window.localStorage.setItem(STORAGE_KEY, JSON.stringify([this.timeIdValue, ...seen].slice(0, REMEMBER)));
        } catch {
            // Private browsing
        }

        return true;
    }
}

/** One piece of the site's approved grid: knobs top and bottom outwards and right, a notch on the left */
function piecePath(offset, side) {
    const p = (x, y) => [offset + x * side / 100, offset + y * side / 100];
    const path = new Path2D();
    const line = (x, y) => path.lineTo(...p(x, y));
    const curve = (...points) => path.bezierCurveTo(...p(points[0], points[1]), ...p(points[2], points[3]), ...p(points[4], points[5]));

    path.moveTo(...p(0, 0));
    line(38, 0);
    curve(28, -26, 72, -26, 62, 0);
    line(100, 0);
    line(100, 38);
    curve(126, 28, 126, 72, 100, 62);
    line(100, 100);
    line(62, 100);
    curve(72, 74, 28, 74, 38, 100);
    line(0, 100);
    line(0, 62);
    curve(26, 72, 26, 28, 0, 38);
    path.closePath();

    return path;
}
