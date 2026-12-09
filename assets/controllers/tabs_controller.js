import { Controller } from '@hotwired/stimulus';
import { pageScrollY, scrollPageTo } from '../page_scroller.js';
import { Tab } from 'bootstrap';

export default class extends Controller {
    connect() {
        // Wait for the DOM content to fully load, ensuring accurate positioning.
        setTimeout(() => {
            this.showTabFromURLHash();
            this.adjustScrollPosition();
            this.handleHashChange();
        }, 100);
    }

    showTabFromURLHash() {
        const hash = window.location.hash;
        if (hash) {
            const tabElement = this.element.querySelector(`.nav-link[href="${hash}"]`);
            if (tabElement) {
                new Tab(tabElement).show();
            }
        }
    }

    // Stimulus action referenced from templates
    showTab(event) {
        event.preventDefault();
        const tabElement = event.currentTarget;
        if (tabElement) {
            new Tab(tabElement).show();
        }
    }

    adjustScrollPosition() {
        const hash = window.location.hash;
        if (hash) {
            const targetElement = document.querySelector(hash);
            if (targetElement) {
                const navHeight = document.querySelector('.nav').offsetHeight; // Adjust this selector as needed
                // Where it stands in the page (offsetTop would move with the phone web's scroller - page_scroller.js)
                const offsetPosition = targetElement.getBoundingClientRect().top + pageScrollY() - navHeight - 60; // Additional spacing above the target

                scrollPageTo({
                    top: offsetPosition,
                    behavior: 'smooth' // Smooth scroll is optional
                });
            }
        }
    }

    handleHashChange() {
        window.addEventListener('hashchange', () => {
            this.showTabFromURLHash();
            this.adjustScrollPosition();
        }, false);
    }
}
