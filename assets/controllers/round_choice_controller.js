/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { chooseTranslation } from '../translation_choice.js';

const PLACE_KEY = 'round-choice-place';

/**
 * "Choose your rounds" (templates/choose_registration_rounds.html.twig): the places above the rounds, what the button will do in words
 * ("1 place · 2 waitlists · You give up: Evening 2"), the question about what is paid - asked only while it is being given
 * back - a quiet note on two ticked rounds with the same start, and the organiser's own questions that come with a round.
 * Without JavaScript every round, the question and an enabled button are there and the server decides.
 */
export default class extends Controller {
    static targets = ['row', 'box', 'chips', 'month', 'monthCount', 'monthTicked', 'summary', 'submit', 'paid', 'ends', 'division', 'question', 'questions', 'questionAdded', 'team', 'teamAdded', 'teamEnd'];
    static values = { texts: Object, paidAhead: Boolean };

    connect() {
        this.hint = this.summaryTarget.textContent;
        this.save = this.hasSubmitTarget ? this.submitTarget.textContent : '';

        if (this.hasChipsTarget) {
            this.chipsTarget.hidden = false;
            this.showPlaceOfBefore();
        }

        this.update();
    }

    update() {
        const boxes = this.boxTargets.filter(box => !box.disabled);
        // `name`: theirs on a name of the organiser's list they let go of - registering takes it along or gives it back
        const added = boxes.filter(box => box.checked && box.dataset.had !== 'true');
        // A whole pair or team is one of these, not one place, and says itself whether it waits
        const waitlists = added.filter(box => box.dataset.full === 'true' && !box.dataset.team).length;
        const back = boxes.filter(box => !box.checked && box.dataset.had !== 'false');
        const own = added.filter(box => box.dataset.full !== 'true' && !box.dataset.team).length;
        const words = [
            own > 0 ? this.count('places', own) : null,
            ...added.filter(box => box.dataset.team).map(box => box.dataset.team),
            waitlists > 0 ? this.count('waitlists', waitlists) : null,
            back.length > 0 ? this.withRounds('giveUp', back) : null,
        ].filter(Boolean);

        this.summaryTarget.textContent = words.length > 0 ? this.sentence(words.join(' · ')) : this.hint;

        // The form without an account has more to fill in, and its button waits for the bot check
        if (this.hasSubmitTarget) {
            this.submitTarget.disabled = words.length === 0;
        }

        if (this.hasDivisionTarget) {
            this.divisionTarget.required = this.divisionTarget.dataset.required === 'true' && added.length > 0;
        }

        this.askAboutTeams(back);
        this.askAboutPaid(back);
        this.sayItEnds(back);
        this.noteSameTimes();
        this.countPerMonth();
        this.askWhatComesWithTheRounds();
    }

    // What was typed stays in a question that goes with its round, and is there again with it. The server reads only the asked ones
    askWhatComesWithTheRounds() {
        const ticked = this.boxTargets.filter(box => box.checked).map(box => box.value);
        let added = 0;

        for (const question of this.questionTargets) {
            const asked = question.dataset.rounds.split(' ').some(round => ticked.includes(round));

            added += asked && question.hidden ? 1 : 0;
            question.hidden = !asked;
        }

        if (this.hasQuestionsTarget) {
            this.questionsTarget.hidden = [...this.questionsTarget.querySelectorAll('[data-registration-question]')].every(question => question.hidden);
        }

        for (const team of this.teamTargets) {
            const asked = ticked.includes(team.dataset.rounds);

            if (asked && team.hidden && this.hasTeamAddedTarget) {
                this.teamAddedTarget.textContent = team.dataset.added;
            }

            team.hidden = !asked;
        }

        // For who does not see it come below the rounds
        if (added > 0 && this.hasQuestionAddedTarget) {
            this.questionAddedTarget.textContent = this.count('questionsAdded', added);
        }
    }

    // Said on the header, so a folded month does not hide what is ticked in it
    countPerMonth() {
        this.monthTickedTargets.forEach((label, index) => {
            const ticked = this.boxTargets.filter(box => box.checked && this.monthTargets[index].contains(box)).length;

            label.hidden = ticked === 0;
            label.querySelector('span').textContent = this.textsValue.ticked.replace('%count%', ticked);
        });
    }

    // What the page of a registration without an account says about giving back the last round: the bar tells it, the red
    // button is the yes. Without JavaScript the box is ticked by hand
    sayItEnds(back) {
        if (!this.hasEndsTarget) {
            return;
        }

        const ends = back.length > 0 && !this.boxTargets.some(box => box.checked);

        this.endsTarget.hidden = true;
        this.endsTarget.querySelector('input').checked = ends;
        this.submitTarget.textContent = ends ? this.textsValue.ends.button : this.save;
        this.submitTarget.classList.toggle('btn-primary', !ends);
        this.submitTarget.classList.toggle('btn-delete', ends);
        this.submitTarget.parentElement.classList.toggle('rr-bar--ends', ends);

        if (ends) {
            this.summaryTarget.textContent = this.textsValue.ends.text;
        }
    }

    sentence(words) {
        return this.textsValue.adds ? this.textsValue.adds.replace('%rounds%', () => words) : words;
    }

    // Whoever looks after a pair or team and gives its round back says what becomes of it
    askAboutTeams(back) {
        for (const question of this.teamEndTargets) {
            question.hidden = !back.some(box => box.value === question.dataset.round);
        }
    }

    // Somebody else looks after it from then on: its payment stays with it
    staysWithATeam(box) {
        const question = this.teamEndTargets.find(target => target.dataset.round === box.value);
        const chosen = question?.querySelector('input[type="radio"]:checked');

        return chosen !== undefined && chosen !== null && chosen.value !== 'all';
    }

    // A paid round being given back; or everything, by somebody whose payment waits for a round
    askAboutPaid(back) {
        if (!this.hasPaidTarget) {
            return;
        }

        const paid = back.filter(box => box.dataset.paid === 'true' && !this.staysWithATeam(box));
        const endsPaid = this.paidAheadValue && back.length > 0 && !this.boxTargets.some(box => box.checked);
        const asks = paid.length > 0 || endsPaid;
        const box = this.paidTarget.querySelector('input');

        this.paidTarget.hidden = !asks;
        box.required = asks;

        if (asks) {
            const question = endsPaid ? this.textsValue.paidAhead : this.withRounds('paidRounds', paid);
            const label = this.paidTarget.querySelector('label');

            // A yes is to the rounds it was said about
            if (label.textContent !== question) {
                label.textContent = question;
                box.checked = false;
            }
        }
    }

    noteSameTimes() {
        const ticked = this.boxTargets.filter(box => box.checked && box.dataset.start);

        for (const row of this.rowTargets) {
            const box = row.querySelector('input[type="checkbox"]');
            const others = ticked.includes(box) ? ticked.filter(other => other !== box && other.dataset.start === box.dataset.start) : [];
            const note = row.querySelector('[data-round-note]');

            note.hidden = others.length === 0;
            note.textContent = others.length > 0 ? this.withRounds('sameTime', others) : '';
        }
    }

    place(event) {
        const { place } = event.currentTarget.dataset;

        this.showPlace(place);

        try {
            sessionStorage.setItem(PLACE_KEY, place);
        } catch {
            // No storage: a refused form comes back with every place
        }
    }

    // A refused form comes back as a new page: the place chosen before is chosen again. Any other visit starts with every place
    showPlaceOfBefore() {
        let place = null;

        try {
            place = sessionStorage.getItem(PLACE_KEY);
            sessionStorage.removeItem(PLACE_KEY);
        } catch {
            return;
        }

        const isThere = [...this.chipsTarget.querySelectorAll('button')].some(chip => chip.dataset.place === place);

        if (place && isThere && 'refused' in this.chipsTarget.dataset) {
            this.showPlace(place);

            // Refused once more: still the same place
            sessionStorage.setItem(PLACE_KEY, place);
        }
    }

    showPlace(place) {
        for (const chip of this.chipsTarget.querySelectorAll('button')) {
            chip.setAttribute('aria-pressed', chip.dataset.place === place ? 'true' : 'false');
        }

        // What is sent is never hidden: a ticked round of another place, and one of theirs also while it is being given up
        for (const row of this.rowTargets) {
            const box = row.querySelector('input[type="checkbox"]');
            row.hidden = place !== '' && row.dataset.place !== place && !box.checked && box.dataset.had === 'false';
        }

        this.monthTargets.forEach((month, index) => {
            const shown = this.rowTargets.filter(row => month.contains(row) && !row.hidden).length;
            month.hidden = shown === 0;
            this.monthCountTargets[index].textContent = this.count('rounds', shown);

            // A long one waits to be opened, as on the page as it came
            if (place !== '' && shown <= this.textsValue.mostUnfolded) {
                month.open = true;
            }
        });
    }

    count(text, count) {
        const { message, locale } = this.textsValue[text];

        return chooseTranslation(message, count, locale);
    }

    withRounds(text, boxes) {
        return this.textsValue[text].replace('%rounds%', () => boxes.map(box => box.dataset.name).join(', '));
    }
}
