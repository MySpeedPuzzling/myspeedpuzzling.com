/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * The "Online timing" settings form (templates/online_rounds/settings.html.twig, docs/features/online-competitions/
 * join-link.md §3.1, D4): choosing how people take part shows or hides the camera's own settings (finish detection, live
 * video - the simple timer has none, the server forces them off anyway) and suggests the matching confirmation -
 * automatic without the camera, the organiser's review with it. Only a suggestion: the organiser may pick the other one
 * before saving. Nothing is saved here - the form posts as before.
 */
export default class extends Controller {
    static targets = ['cameraMode', 'cameraOnly', 'confirmation'];

    cameraModeChanged(event) {
        const mode = event.target.value;
        const withCamera = mode !== 'none';

        for (const element of this.cameraOnlyTargets) {
            element.hidden = !withCamera;
        }

        if (!this.hasConfirmationTarget) {
            return;
        }

        const suggested = withCamera ? 'review' : 'automatic';
        const radio = this.confirmationTarget.querySelector(`input[type="radio"][value="${suggested}"]`);

        if (radio !== null && !radio.disabled) {
            radio.checked = true;
        }
    }
}
