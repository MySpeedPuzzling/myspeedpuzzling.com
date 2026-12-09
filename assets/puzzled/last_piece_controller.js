import { Controller } from '@hotwired/stimulus';

/**
 * Puzzled 2026: the last piece (templates/puzzled/slides/_last_piece.html.twig). The player drags the piece into the
 * hole of the board - or taps it, or presses Enter/Space on it (it is a button) - it snaps in, pieces burst out and the
 * personality is revealed; then the waiting slide resolves (`puzzled:resolved`). Next on the unplaced piece
 * (`puzzled:resolve` from the story) places it the same way - nobody loses the reveal by skipping.
 *
 * The board is a `cols × rows` grid of 100-unit cells (puzzled_grid_lines); the hole is cell (col, row) and the piece's
 * SVG shows that cell with 35 units around it (viewBox 170 wide), so the scale that fits it into the hole is known.
 */
export default class extends Controller {
    static targets = ['piece', 'board', 'hole', 'personality'];

    static values = {
        cols: { type: Number, default: 4 },
        col: { type: Number, default: 2 },
        row: { type: Number, default: 1 },
    };

    connect() {
        this.solved = false;
        this.drag = null;
        this.justDragged = false;
        this.reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        this.timers = [];
        this.holeFill = this.hasHoleTarget ? this.holeTarget.getAttribute('fill') : null;
    }

    disconnect() {
        this.timers.forEach((timer) => clearTimeout(timer));
    }

    // Watch again (`puzzled:reset` from the story): the piece back beside the board, the hole open, ready to place again
    reset() {
        this.timers.forEach((timer) => clearTimeout(timer));
        this.timers = [];
        this.solved = false;
        this.drag = null;
        delete this.element.dataset.resolving;
        this.element.classList.remove('pz-solved');
        this.element.querySelectorAll('.pz-conf').forEach((piece) => piece.remove());

        const piece = this.pieceTarget;
        piece.classList.remove('pz-snap', 'pz-drag');
        piece.style.transform = '';

        if (this.hasHoleTarget) {
            if (this.holeFill === null) {
                this.holeTarget.removeAttribute('fill');
            } else {
                this.holeTarget.setAttribute('fill', this.holeFill);
            }
        }
    }

    holeBox() {
        const rect = this.boardTarget.getBoundingClientRect();
        const unit = rect.width / (this.colsValue * 100);

        return {
            x: rect.left + (this.colValue * 100 - 35) * unit,
            y: rect.top + (this.rowValue * 100 - 35) * unit,
            w: 170 * unit,
            cx: rect.left + (this.colValue * 100 + 50) * unit,
            cy: rect.top + (this.rowValue * 100 + 50) * unit,
        };
    }

    grab(event) {
        if (this.solved) {
            return;
        }

        event.stopPropagation();
        this.drag = { x: event.clientX, y: event.clientY, moved: false };
        this.pieceTarget.setPointerCapture(event.pointerId);
        this.pieceTarget.classList.add('pz-drag');
    }

    move(event) {
        if (!this.drag) {
            return;
        }

        const dx = event.clientX - this.drag.x;
        const dy = event.clientY - this.drag.y;

        if (Math.abs(dx) + Math.abs(dy) > 4) {
            this.drag.moved = true;
        }

        this.pieceTarget.style.transform = `translate(${dx}px, ${dy}px) rotate(${dx / 12}deg)`;
    }

    drop(event) {
        event.stopPropagation();

        if (!this.drag) {
            return;
        }

        const piece = this.pieceTarget;
        const moved = this.drag.moved;
        this.drag = null;
        piece.classList.remove('pz-drag');

        if (!moved) {
            // A tap: the click that follows places it
            return;
        }

        this.justDragged = true;
        setTimeout(() => {
            this.justDragged = false;
        }, 0);

        const rect = piece.getBoundingClientRect();
        const hole = this.holeBox();
        const distance = Math.hypot(rect.left + rect.width / 2 - hole.cx, rect.top + rect.height / 2 - hole.cy);

        if (distance < hole.w * 0.45) {
            this.place();

            return;
        }

        piece.animate([{ transform: piece.style.transform }, { transform: 'none' }], { duration: 350, easing: 'cubic-bezier(.2,1.4,.4,1)' });
        piece.style.transform = '';
    }

    cancel() {
        if (!this.drag) {
            return;
        }

        this.drag = null;
        this.pieceTarget.classList.remove('pz-drag');
        this.pieceTarget.style.transform = '';
    }

    // Tap, Enter or Space on the piece (a button)
    tap(event) {
        event.stopPropagation();

        if (this.justDragged) {
            return;
        }

        this.place();
    }

    // The story's Next on the unplaced piece
    reveal() {
        this.place();
    }

    place() {
        if (this.solved) {
            return;
        }

        this.solved = true;
        this.element.dataset.resolving = '1';
        const piece = this.pieceTarget;
        const slide = this.element;
        const hole = this.holeBox();
        const slideRect = slide.getBoundingClientRect();
        const width = piece.offsetWidth;
        const left = slideRect.left + piece.offsetLeft;
        const top = slideRect.top + piece.offsetTop;
        const scale = hole.w / width;
        const dx = hole.x - left - width * (1 - scale) / 2;
        const dy = hole.y - top - width * (1 - scale) / 2;

        piece.classList.add('pz-snap');
        piece.style.transform = `translate(${dx}px, ${dy}px) scale(${scale})`;

        this.timers.push(setTimeout(() => {
            if (this.hasHoleTarget) {
                this.holeTarget.setAttribute('fill', 'none');
            }

            this.burst(hole.cx - slideRect.left, hole.cy - slideRect.top);

            this.timers.push(setTimeout(() => {
                const focusWasOnPiece = document.activeElement === piece;
                slide.classList.add('pz-solved');

                if (focusWasOnPiece && this.hasPersonalityTarget) {
                    this.personalityTarget.focus({ preventScroll: true });
                }

                slide.dispatchEvent(new CustomEvent('puzzled:resolved', { bubbles: true }));
            }, this.reduce ? 0 : 500));
        }, this.reduce ? 0 : 330));
    }

    burst(x, y) {
        if (this.reduce) {
            return;
        }

        const colours = ['#ffc857', '#fe696a', '#ffffff', '#42d697', '#8f6bff'];

        for (let k = 0; k < 30; k++) {
            const piece = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
            piece.setAttribute('viewBox', '0 0 100 100');
            piece.setAttribute('class', 'pz-conf');
            piece.setAttribute('aria-hidden', 'true');
            const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
            use.setAttribute('href', '#pz-pc');
            use.setAttribute('fill', colours[k % colours.length]);
            piece.appendChild(use);
            piece.style.left = x + 'px';
            piece.style.top = y + 'px';
            this.element.appendChild(piece);

            const angle = Math.random() * Math.PI * 2;
            const distance = 60 + Math.random() * 140;
            piece.animate([
                { transform: 'translate(-50%, -50%) scale(.4)', opacity: 1 },
                {
                    transform: `translate(calc(-50% + ${Math.cos(angle) * distance}px), calc(-50% + ${Math.sin(angle) * distance + 60}px)) rotate(${Math.random() * 540}deg) scale(1)`,
                    opacity: 0,
                },
            ], { duration: 1100 + Math.random() * 500, easing: 'cubic-bezier(.2,.8,.4,1)', fill: 'forwards' }).onfinish = () => piece.remove();
        }
    }
}
