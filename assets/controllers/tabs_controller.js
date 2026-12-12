import { Controller } from '@hotwired/stimulus';
import { Tab } from 'bootstrap';
import { scrollBehavior } from '../reduced_motion.js';

export default class extends Controller {
    connect() {
        // Wait for the DOM content to fully load, ensuring accurate positioning.
        this.startTimer = setTimeout(() => {
            this.showTabFromURLHash();
            this.adjustScrollPosition();
            this.handleHashChange();
        }, 100);
    }

    disconnect() {
        clearTimeout(this.startTimer);

        // The window outlives the page: a listener left there kept this controller - and with it the whole page that
        // went - for the document's life (in the apps one document per tab - left_page_release.js)
        if (this.onHashChange) {
            window.removeEventListener('hashchange', this.onHashChange, false);
            this.onHashChange = null;
        }
    }

    showTabFromURLHash() {
        const hash = window.location.hash;
        if (hash) {
            const tabElement = this.element.querySelector(`.nav-link[href="${hash}"]`);
            if (tabElement) {
                Tab.getOrCreateInstance(tabElement).show();
            }
        }
    }

    // Stimulus action referenced from templates
    showTab(event) {
        event.preventDefault();
        const tabElement = event.currentTarget;
        if (tabElement) {
            Tab.getOrCreateInstance(tabElement).show();
        }
    }

    adjustScrollPosition() {
        const hash = window.location.hash;
        if (hash) {
            const targetElement = document.querySelector(hash);
            if (targetElement) {
                const navHeight = document.querySelector('.nav').offsetHeight; // Adjust this selector as needed
                const offsetPosition = targetElement.offsetTop - navHeight - 60; // Additional spacing above the target

                window.scrollTo({
                    top: offsetPosition,
                    behavior: scrollBehavior() // Smooth scroll is optional
                });
            }
        }
    }

    handleHashChange() {
        if (this.onHashChange) {
            return;
        }

        this.onHashChange = () => {
            this.showTabFromURLHash();
            this.adjustScrollPosition();
        };
        window.addEventListener('hashchange', this.onHashChange, false);
    }
}
