/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * Switches that do nothing without another one (docs/features/organizer-pages.md "The toolkit"): switching a `needing` one
 * on switches the `needed` one on too, switching the needed one off switches them all off. One sees it happen; without
 * JavaScript the save is refused at the field.
 */
export default class extends Controller {
    static targets = ['needed', 'needing'];

    sync({ target }) {
        if (target === this.neededTarget && !target.checked) {
            this.needingTargets.forEach(other => { other.checked = false; });
        } else if (target.checked && this.needingTargets.includes(target)) {
            this.neededTarget.checked = true;
        }
    }
}
