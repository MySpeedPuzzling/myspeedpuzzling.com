import { Controller } from '@hotwired/stimulus';

/**
 * "Turn the current picture" in "Suggest a change" (docs/features/puzzle-approvals.md): the buttons turn the preview by
 * a quarter and write the degrees into the form's hidden field - the server turns the stored picture itself. A form
 * that comes back refused still carries its degrees, so the preview starts from them.
 */
export default class extends Controller {
    static targets = ['picture', 'degrees', 'hint', 'turned'];

    connect() {
        this.show(Number.parseInt(this.degreesTarget.value, 10) || 0);
    }

    left() {
        this.show(this.degrees - 90);
    }

    right() {
        this.show(this.degrees + 90);
    }

    // `degrees` runs on past a full circle, so the preview never spins back; the form gets 90, 180, 270 or nothing
    show(degrees) {
        this.degrees = degrees;
        const turn = ((degrees % 360) + 360) % 360;

        this.pictureTarget.style.transform = degrees === 0 ? '' : `rotate(${degrees}deg)`;
        this.degreesTarget.value = turn === 0 ? '' : String(turn);
        this.hintTarget.hidden = turn !== 0;
        this.turnedTarget.hidden = turn === 0;
    }
}
