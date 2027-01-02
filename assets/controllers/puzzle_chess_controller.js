/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { hideRing, showRing } from '../button_ring.js';
import { giveFocus } from '../give_focus.js';
import { haptic } from '../haptics.js';
import { rememberSave } from '../native_visit_limit.js';
import { ScreenWakeLock } from '../online/wake_lock.js';
import { isShownTo, leftOf, limitsOf, newGame, standingOf, withEntry } from '../puzzle_chess/game.js';
import { forgetGame, keepGame, KEY, readGame } from '../puzzle_chess/kept_game.js';
import { askForCopy } from '../puzzle_chess/offline_copy.js';
import { isTooOld, sendGame } from '../puzzle_chess/send_game.js';
import { readClocks, Stretch } from '../puzzle_chess/stretch.js';
import { faces, limitText, nameOf } from '../puzzle_chess/words.js';
import { prefersReducedMotion } from '../reduced_motion.js';
import { uuidv7 } from '../uuid_v7.js';

// Nobody plays that long: the phone was put away with the clock running
const PUT_AWAY_MS = 12 * 3600 * 1000;
// What has just appeared under a finger is not what the finger was after
const NOT_MEANT_MS = 500;
const TOSS_MS = 900;
const SEATS_KEY = 'puzzle-chess-seats';
const PLAYS = 'plays-puzzle-chess';
const storage = () => window.localStorage;
// Somebody's own side: nobody else can say "that was me"
const hasAccount = ({ people }) => people.some(({ playerId }) => Boolean(playerId));

/**
 * Puzzle chess on one phone (docs/features/puzzle-chess.md): who plays, then the whole screen in two halves, each a button with its
 * own clock. The game is a list of entries (puzzle_chess/game.js), kept on the phone in the same breath as the tap; what the halves
 * say is worked out from it (puzzle_chess/words.js). The server is asked for nothing but to keep a finished game (`isWaiting`).
 */
export default class extends Controller {
    static targets = ['setup', 'name', 'notPlaying', 'limitSummary', 'limitGroup', 'limitOwner', 'different', 'broken', 'game', 'half', 'tap', 'words', 'face', 'shownName', 'big', 'line', 'small', 'goOn', 'on', 'tossed', 'seats', 'window', 'asked', 'goBack', 'again', 'said', 'wholeScreen', 'save', 'who', 'play', 'playOver'];
    static values = { texts: Object, player: Object, copy: String, save: String, saved: String };

    connect() {
        this.game = null;
        this.standing = null;
        this.stretch = null;
        this.begins = null;
        this.isTossed = false;
        this.touched = new Set();
        this.shown = {};
        this.stage = null;
        this.stageSince = -Infinity;
        this.wakeLock = new ScreenWakeLock().attach();
        this.wide = window.matchMedia('(orientation: landscape)');
        this.keys = window.matchMedia('(hover: hover) and (pointer: fine)');
        this.seats = this.readSeats();
        this.draw = () => {
            this.frame = requestAnimationFrame(this.draw);
            this.tick();
        };
        this.onVisibility = () => this.visibilityChanged();
        this.onKey = (event) => this.pressedKey(event);
        this.onKeyUp = (event) => event.key === ' ' && this.isSpaceTaken && event.preventDefault();
        this.onStored = (event) => (event.key === KEY || event.key === null) && this.open();
        this.onTurned = () => {
            if (this.game === null) {
                return;
            }

            this.arrange();
            this.wordsTargets.forEach((words, side) => this.fit(side));
            this.placeWindow();
        };
        this.onDown = () => { this.downSince = this.stageSince; };
        this.onWholeScreen = () => this.wholeScreenChanged();
        this.onOnline = () => this.game?.isWaiting && this.sendAgain();
        document.addEventListener('visibilitychange', this.onVisibility);
        document.addEventListener('keydown', this.onKey);
        document.addEventListener('keyup', this.onKeyUp);
        document.addEventListener('pointerdown', this.onDown, true);
        document.addEventListener('fullscreenchange', this.onWholeScreen);
        window.addEventListener('storage', this.onStored);
        window.addEventListener('online', this.onOnline);
        this.wide.addEventListener('change', this.onTurned);
        window.addEventListener('resize', this.onTurned);
        this.wholeScreenTarget.hidden = document.fullscreenEnabled !== true;
        this.limitChanged();
        this.open();

        // "Save" was tapped before: back from the sign-in, or there was no signal then
        if (this.game?.isWaiting && this.saveValue !== '') {
            this.keepOnServer();
        }

        if (this.copyValue !== '') {
            askForCopy(navigator.serviceWorker, this.copyValue);
        }
    }

    disconnect() {
        cancelAnimationFrame(this.frame);
        clearTimeout(this.tossing);
        document.removeEventListener('visibilitychange', this.onVisibility);
        document.removeEventListener('keydown', this.onKey);
        document.removeEventListener('keyup', this.onKeyUp);
        document.removeEventListener('pointerdown', this.onDown, true);
        document.removeEventListener('fullscreenchange', this.onWholeScreen);
        window.removeEventListener('storage', this.onStored);
        window.removeEventListener('online', this.onOnline);
        this.wide.removeEventListener('change', this.onTurned);
        window.removeEventListener('resize', this.onTurned);
        this.wakeLock.release();
        this.wakeLock.detach();
        this.coverPage(false);
    }

    /** What this phone keeps: straight into the game, or who plays */
    open() {
        const now = readClocks();
        const { game: found, isBroken } = readGame(storage);
        const game = found !== null && this.isOver(found) && isTooOld(found, now.date) ? null : found;

        if (found !== game) {
            forgetGame(storage);
        }

        const isMine = game !== null && isShownTo(game, this.playerValue.id ?? null);
        this.brokenTarget.hidden = !isBroken;
        this.playAsks(game?.isWaiting === true && !isMine);
        this.begins = null;
        this.isTossed = false;
        this.take(isMine ? game : null, now);

        if (this.game !== null) {
            this.fillIn(this.game);

            if (this.standing.state === 'running') {
                this.stretch = new Stretch(now, now.date - this.game.entries[this.game.entries.length - 1].atMs);
            }
        }

        this.show();
        this.tick(now);
    }

    isOver(game) {
        return ['finished', 'out'].includes(standingOf({ limits: limitsOf(game), entries: game.entries }).state);
    }

    take(game, now) {
        clearTimeout(this.tossing);
        this.tossing = null;
        this.gameTarget.classList.remove('is-tossing');
        this.game = game;
        this.standing = game === null ? null : standingOf({ limits: limitsOf(game), entries: game.entries });
        this.stretch = this.standing?.state === 'running' ? new Stretch(now) : null;
    }

    /** One more entry, kept before the screen changes over. False: not allowed now, nothing is written */
    add(entry, now) {
        const game = withEntry(this.game, entry, now.date);

        if (game === null) {
            return false;
        }

        keepGame(storage, game);
        this.take(game, now);
        this.paint(now);

        return true;
    }

    // Who plays

    play(event) {
        event.preventDefault();

        // Enter in a name goes the way of the button that is there
        if (this.hasPlayOverTarget && !this.playOverTarget.hidden) {
            this.playOverTarget.click();
        } else {
            this.begin();
        }
    }

    /** Somebody else's game waits here and they are not signed in now, but there is room for one: the button asks (assets/question.js) */
    playAsks(isAsked) {
        if (this.hasPlayOverTarget) {
            this.playTarget.hidden = isAsked;
            this.playOverTarget.hidden = !isAsked;
        }
    }

    begin() {
        const picked = this.nameTargets.map((field) => field.dataset.playerId ?? null);
        const { id: me, name: myName } = this.playerValue;
        const people = this.nameTargets.map((field, side) => {
            const name = field.value.trim();
            // On the blue side, or on the other one while somebody else was picked for blue
            const isMe = me && name === myName && picked[side] === null && !picked.includes(me) && (side === 0 || picked[0] !== null);

            return name === '' ? [] : [{ playerId: isMe ? me : picked[side], name }];
        });
        const minutes = this.minutes();
        const sides = people.map((onSide, side) => ({ people: onSide, limitMs: minutes[side] === null ? null : minutes[side] * 60 * 1000 }));
        document.activeElement?.blur();
        this.start(sides, null);
    }

    start(sides, begins) {
        this.playAsks(false);
        const game = newGame(uuidv7(), sides, this.playerValue.id ?? null);
        keepGame(storage, game);
        this.brokenTarget.hidden = true;
        this.begins = begins;
        this.isTossed = false;
        this.take(game, readClocks());
        this.show();
        giveFocus(this.tapTargets[0]);
    }

    fillIn({ sides }) {
        this.nameTargets.forEach((field, side) => {
            field.value = nameOf(sides[side], '');
            delete field.dataset.playerId;

            if (this.playerValue.id && sides[side].people.length === 1 && sides[side].people[0].playerId) {
                field.dataset.playerId = sides[side].people[0].playerId;
            }
        });
        const minutes = sides.map(({ limitMs }) => (limitMs === null ? '' : String(limitMs / 60000)));
        this.limitGroupTargets.forEach((group, side) => group.querySelectorAll('input').forEach((input) => { input.checked = input.value === minutes[side]; }));
        this.isDifferent = minutes[0] !== minutes[1];
        this.limitChanged();
        this.whoPlays();
    }

    minutes() {
        const chosen = this.limitGroupTargets.map((group) => Number(group.querySelector('input:checked')?.value) || null);

        return this.isDifferent ? chosen : [chosen[0], chosen[0]];
    }

    /** An account belongs to the name that was tapped (puzzle_chess_people_controller.js), not to one typed over it */
    nameTyped({ currentTarget }) {
        delete currentTarget.dataset.playerId;
        this.limitChanged();
        this.whoPlays();
    }

    /** Two accounts and neither is the reader's: the server keeps no such game (`not_theirs`). Said before it is played, nobody is stopped */
    whoPlays() {
        if (this.hasNotPlayingTarget) {
            const picked = this.nameTargets.map((field) => field.dataset.playerId ?? null);
            this.notPlayingTarget.textContent = picked.includes(null) || picked.includes(this.playerValue.id) ? '' : this.textsValue.not_playing;
        }
    }

    limitChanged() {
        const names = this.nameTargets.map((field, side) => field.value.trim() || this.textsValue.colours[side]);
        this.limitSummaryTarget.textContent = limitText(this.minutes(), names, this.textsValue);
        this.limitOwnerTargets.forEach((owner, side) => {
            owner.textContent = this.isDifferent ? names[side] : this.textsValue.limit_title;
            owner.classList.toggle('visually-hidden', !this.isDifferent);
        });
        this.limitGroupTargets[1].hidden = !this.isDifferent;
        this.differentTarget.textContent = this.isDifferent ? this.textsValue.limit_same : this.textsValue.limit_different;
    }

    changeDifferent() {
        this.isDifferent = !this.isDifferent;

        if (this.isDifferent) {
            const { value } = this.limitGroupTargets[0].querySelector('input:checked');
            this.limitGroupTargets[1].querySelectorAll('input').forEach((input) => { input.checked = input.value === value; });
        }

        this.limitChanged();
    }

    deleteBroken() {
        forgetGame(storage);
        this.brokenTarget.hidden = true;
    }

    // The halves: a tap counts when the finger touches, a click is for keys and screen readers

    touch(event) {
        const now = readClocks();

        if (event.button !== 0) {
            return;
        }

        const side = this.tapTargets.indexOf(event.currentTarget);
        this.touched.add(side);
        this.tap(side, now);
    }

    press(event) {
        const now = readClocks();
        const side = this.tapTargets.indexOf(event.currentTarget);

        if (event.detail === 0 || !this.touched.delete(side)) {
            this.tap(side, now);
        }
    }

    noMenu(event) {
        event.preventDefault();
    }

    /** The half that waits does nothing: a second tap is harmless */
    tap(side, now) {
        if (this.standing === null || this.tossing) {
            return;
        }

        // After a reload the iPhone turns the screen off again until the first tap
        if (this.wakeLock.wanted) {
            this.wakeLock.request();
        }

        if (this.standing.state === 'ready') {
            if (this.begins === null) {
                this.begins = side;
                haptic('selection');
                this.paint(now);
            } else if (side !== this.begins && this.add({ type: 'start', side: this.begins }, now)) {
                haptic('light');
            }
        } else if (this.standing.state === 'running' && side === this.standing.turn && this.endStretch({ type: 'turn', side }, now)) {
            haptic('light');
        }
    }

    /** A tap at zero or later is no tap any more: the time was up. One after half a day only finds the game where it stood */
    endStretch(entry, now) {
        const tookMs = this.stretch.length(now);

        if (tookMs > PUT_AWAY_MS) {
            this.add({ type: 'pause', tookMs: 0 }, now);

            return false;
        }

        const left = leftOf(this.standing, this.standing.turn);

        return tookMs >= left ? !this.add({ type: 'out', tookMs: left }, now) : this.add({ ...entry, tookMs }, now);
    }

    toss() {
        if (this.standing?.state !== 'ready' || this.tossing) {
            return;
        }

        const land = () => {
            this.tossing = null;
            this.gameTarget.classList.remove('is-tossing');
            this.begins = Math.random() < .5 ? 0 : 1;
            this.isTossed = true;
            haptic('success');
            this.paint();
        };

        if (prefersReducedMotion()) {
            land();
        } else {
            this.gameTarget.classList.add('is-tossing');
            this.tossing = setTimeout(land, TOSS_MS);
        }
    }

    // The middle

    /** The clocks stand from the moment the finger touched, however long it stayed there */
    touchPause() {
        this.pausedAt = { now: readClocks(), step: this.game.entries.length };
    }

    pause() {
        const touched = this.pausedAt;
        this.pausedAt = null;

        if (this.standing?.state !== 'running') {
            return;
        }

        const now = touched?.step === this.game.entries.length ? touched.now : readClocks();

        if (this.endStretch({ type: 'pause' }, now)) {
            haptic('light');
        }
    }

    /** The apps' own Back: a running game is stopped first, from there it leaves the page */
    back({ detail }) {
        if (this.standing?.state === 'running') {
            this.pause();
        } else {
            detail.leave();
        }
    }

    go(event) {
        if (this.isMeant(event)) {
            this.add({ type: 'go' }, readClocks());
        }
    }

    finish(event) {
        if (this.isMeant(event) && this.add({ type: 'finish' }, readClocks())) {
            haptic('success');
        }
    }

    takeBack(event) {
        if (this.isMeant(event)) {
            this.add({ type: 'back', of: this.standing.lastTurn }, readClocks());
            haptic('light');
        }
    }

    goOnWithoutLimit(event) {
        if (this.isMeant(event)) {
            // It is not over, so there is nothing to save
            this.wait(false);
            this.add({ type: 'nolimit' }, readClocks());
        }
    }

    askToDrop(event) {
        if (this.isMeant(event)) {
            this.showFace('asked');
        }
    }

    keepPlaying() {
        this.showFace('stopped');
    }

    /** Kept nowhere: an ended game, one nobody has begun and one that was closed */
    close(event) {
        if (!this.isMeant(event) || this.isAskedFirst('close')) {
            return;
        }

        forgetGame(storage);
        this.take(null, readClocks());

        if (document.fullscreenElement !== null && document.fullscreenElement !== undefined) {
            document.exitFullscreen();
        }

        this.show();
        giveFocus(this.playTarget);
    }

    playAgain(event) {
        if (this.isMeant(event) && !this.isAskedFirst('playAgain')) {
            this.start(this.game.sides, 1 - this.game.entries[0].side);
        }
    }

    // A finished game that is to be kept: it waits on the phone (`isWaiting`) until the server has said yes

    save(event) {
        if (this.isMeant(event) && !this.isSending) {
            this.wait(true);
            this.keepOnServer();
        }
    }

    /** What is still missing, one after the other: an account, whose side it was, the server */
    keepOnServer() {
        if (this.saveValue === '') {
            // The copy without a signal knows nobody
            this.openWindow('later');
        } else if (!this.playerValue.id) {
            this.openWindow('guest');
        } else if (this.game.sides.some(({ people }) => people.some(({ playerId }) => playerId === this.playerValue.id)) || this.game.sides.every(hasAccount)) {
            // Two other accounts: the server says that it is not theirs to keep
            this.send();
        } else {
            this.whoTargets.forEach((name, side) => {
                name.textContent = nameOf(this.game.sides[side], this.textsValue.colours[side]);
                name.closest('button').hidden = hasAccount(this.game.sides[side]);
            });
            this.openWindow('who');
        }
    }

    chooseWho(event) {
        if (!this.isMeant(event)) {
            return;
        }

        const mine = Number(event.currentTarget.dataset.side);
        const sides = this.game.sides.map((side, index) => (index !== mine ? side : {
            ...side,
            people: [{ name: this.playerValue.name, ...side.people[0], playerId: this.playerValue.id }, ...side.people.slice(1)],
        }));
        this.game = { ...this.game, sides };
        keepGame(storage, this.game);
        this.closeWindow();
        this.send();
    }

    async send() {
        if (this.isSending) {
            return;
        }

        this.isSending = true;
        this.saveTarget.disabled = true;
        showRing(this.saveTarget);
        const { id } = this.game;
        const { state } = await sendGame((...request) => window.fetch(...request), this.saveValue, this.game);
        this.isSending = false;
        this.saveTarget.disabled = false;
        hideRing(this.saveTarget);

        if (state === 'kept' && readGame(storage).game?.id === id) {
            forgetGame(storage);
        }

        // Thrown away since, or the page is gone
        if (this.game?.id !== id || !this.element.isConnected) {
            return;
        }

        if (state === 'kept') {
            rememberSave();
            window.Turbo.visit(this.savedValue.replace('__GAME__', id));
        } else if (state === 'refused') {
            this.wait(false);
            this.openWindow('refused');
        } else {
            // The page believes somebody is signed in and the server does not: only a new page knows
            this.isPageOld = state === 'signIn';
            this.openWindow('later');
        }
    }

    sendAgain() {
        this.closeWindow();

        if (this.isPageOld || this.saveValue === '') {
            window.location.reload();
        } else {
            this.keepOnServer();
        }
    }

    wait(isWaiting) {
        if (this.game.isWaiting !== isWaiting) {
            this.game = { ...this.game, isWaiting };
            keepGame(storage, this.game);
        }
    }

    notNow() {
        this.wait(false);
        this.closeWindow();
    }

    /**
     * There is room for one game on the phone: closing it and the next one both throw away the one that waits. The × also asks about
     * a finished game nobody has decided about; "Play again" stands beside "Save", who taps it has seen both
     */
    isAskedFirst(next) {
        const isUndecided = next === 'close' && this.game !== null && this.game.isWaiting === undefined && this.isOver(this.game);

        if (!this.game?.isWaiting && !isUndecided) {
            return false;
        }

        this.next = next;
        this.openWindow('waits');

        return true;
    }

    /** What waits goes on waiting, what was not asked for yet is saved now */
    keepIt(event) {
        if (!this.isMeant(event)) {
            return;
        }

        this.closeWindow();

        if (!this.game.isWaiting) {
            this.wait(true);
            this.keepOnServer();
        }
    }

    throwAway(event) {
        if (this.isMeant(event)) {
            this.wait(false);
            this.closeWindow();
            this[this.next](event);
        }
    }

    changeSeats() {
        this.seats = this.seating() === 'opposite' ? 'beside' : 'opposite';

        try {
            storage().setItem(SEATS_KEY, this.seats);
        } catch {
            // Only for this game then
        }

        this.arrange();
    }

    /** A finger that was down before this was there, or right after, was after something else */
    isMeant(event) {
        const isByHand = event.detail !== 0;

        return !isByHand || (this.downSince === this.stageSince && performance.now() - this.stageSince > NOT_MEANT_MS);
    }

    // Keys

    pressedKey(event) {
        if (this.game === null || event.repeat || event.altKey || event.ctrlKey || event.metaKey) {
            return;
        }

        const now = readClocks();
        const { state, turn } = this.standing;
        const isOnOtherButton = event.target.closest?.('button') && !this.tapTargets.includes(event.target.closest('button'));
        this.isSpaceTaken = event.key === ' ' && (state === 'running' || (state === 'ready' && this.begins !== null && !isOnOtherButton));

        if (this.isSpaceTaken) {
            event.preventDefault();
            this.tap(state === 'running' ? turn : 1 - this.begins, now);
        } else if (event.key === 'Escape') {
            if (state === 'running') {
                event.preventDefault();
                this.pause();
            } else if (state === 'paused') {
                this.showFace('stopped');
            } else if (!this.windowTarget.hidden) {
                event.preventDefault();
                this.closeWindow();
            }
        }
    }

    toggleWholeScreen() {
        if (document.fullscreenElement) {
            this.isLeavingWholeScreen = true;
            document.exitFullscreen();
        } else {
            this.gameTarget.requestFullscreen().catch(() => {});
        }
    }

    /** The browser keeps the Escape that leaves the whole screen for itself: it stops the clocks all the same */
    wholeScreenChanged() {
        const isWhole = document.fullscreenElement === this.gameTarget;
        this.wholeScreenTarget.textContent = isWhole ? this.textsValue.whole_screen_off : this.textsValue.whole_screen;

        if (!isWhole && !this.isLeavingWholeScreen) {
            this.pause();
        }

        this.isLeavingWholeScreen = false;
    }

    // The clock

    visibilityChanged() {
        if (document.visibilityState === 'hidden') {
            this.stretch?.slept();
        } else {
            this.tick();
        }
    }

    tick(now = readClocks()) {
        if (this.standing?.state !== 'running') {
            return;
        }

        this.stretch.awake(now);
        const going = this.stretch.length(now);
        const left = leftOf(this.standing, this.standing.turn);

        if (going > PUT_AWAY_MS) {
            // The clocks stand where they stood at the last tap
            this.add({ type: 'pause', tookMs: 0 }, now);
        } else if (going >= left) {
            this.add({ type: 'out', tookMs: left }, now);
            haptic('warning');
        } else {
            this.paint(now);
        }
    }

    // The screen

    show() {
        const isPlaying = this.game !== null;
        this.gameTarget.hidden = !isPlaying;
        this.setupTarget.hidden = isPlaying;
        this.element.classList.remove('is-opening');
        this.coverPage(isPlaying);
        this.shown = {};
        this.stage = null;

        if (isPlaying) {
            this.measureLetters();
            this.arrange();
            this.paint();
        } else {
            this.runs(false);
        }
    }

    paint(now = readClocks()) {
        const names = this.game.sides.map((side, index) => nameOf(side, this.textsValue.colours[index]));
        const { stage, halves } = faces(this.standing, this.stretch?.length(now) ?? 0, {
            names, begins: this.begins, isTossed: this.isTossed, hasKeys: this.keys.matches, texts: this.textsValue,
        });

        const fits = [];

        halves.forEach((half, side) => {
            this.put(`name${side}`, names[side], (name) => { this.shownNameTargets[side].textContent = name; });
            this.put(`lit${side}`, half.isLit, (isLit) => this.halfTargets[side].classList.toggle('is-lit', isLit));
            this.put(`time${side}`, half.isTime, (isTime) => this.bigTargets[side].classList.toggle('is-time', isTime));
            this.put(`big${side}`, half.big, (big) => {
                this.bigTargets[side].textContent = big;
                this.bigTargets[side].style.setProperty('--signs', String(big.length));
            });
            this.put(`line${side}`, half.line, (line) => { this.lineTargets[side].textContent = line; });
            this.put(`small${side}`, half.small, (small) => {
                this.smallTargets[side].textContent = small;
                this.smallTargets[side].hidden = small === '';
            });
            this.put(`fit${side}`, [names[side], half.line, half.small, half.isTime, half.mayGoOn, half.big.length].join(), () => { fits.push(side); });
            this.put(`goOn${side}`, half.mayGoOn, (mayGoOn) => { this.goOnTargets[side].hidden = !mayGoOn; });
            this.put(`tap${side}`, half.label === null, (rests) => {
                this.tapTargets[side].setAttribute('aria-disabled', String(rests));
                this.tapTargets[side].hidden = rests && !['running', 'begun', 'tossed'].includes(stage);
            });
            this.put(`label${side}`, half.label ?? `${names[side]}. ${half.line}`, (label) => this.tapTargets[side].setAttribute('aria-label', label));
        });

        if (stage !== this.stage) {
            this.stageChanged(stage, names);
        }

        fits.forEach((side) => this.fit(side));

        this.put('window', stage === 'paused' ? `${this.standing.turn} ${this.standing.lastTurn}` : null, (isThere) => this.showWindow(isThere !== null));

        // A new side on turn, also without a new stage
        this.put('said', [stage, this.standing.turn, this.begins].join(), () => {
            this.saidTarget.textContent = this.sayWhat(stage, names, halves);
        });
    }

    /**
     * Large letters, a long name, a low phone: the words get smaller, down to `--smallest`, until all of them are to be read.
     * Not enough: the pieces and seconds go
     */
    fit(side) {
        const small = this.smallTargets[side];
        small.hidden = small.textContent === '';

        if (!this.shrink(this.wordsTargets[side]) && !small.hidden) {
            small.hidden = true;
            this.shrink(this.wordsTargets[side]);
        }
    }

    shrink(words) {
        for (let size = 1; size > .35; size -= .1) {
            words.style.setProperty('--fit', size.toFixed(1));

            if (words.scrollHeight <= words.clientHeight + 1) {
                return true;
            }
        }

        return false;
    }

    put(key, value, change) {
        if (this.shown[key] !== value) {
            this.shown[key] = value;
            change(value);
        }
    }

    stageChanged(stage, names) {
        this.stage = stage;
        this.stageSince = performance.now();
        this.gameTarget.dataset.stage = stage;
        this.onTargets.forEach((part) => { part.hidden = !part.dataset.on.split(' ').includes(stage); });
        this.runs(stage === 'running');

        if (stage === 'tossed') {
            this.tossedTarget.textContent = this.textsValue.tossed[this.begins].replaceAll('%name%', names[this.begins]);
        }

    }

    /** "Take back" leaves the window open, it may turn to the other one then */
    showWindow(isThere) {
        const wasThere = !this.windowTarget.hidden;

        if (isThere) {
            this.goBackTarget.hidden = this.standing.lastTurn === null;
            this.openWindow('stopped', this.standing.turn === 1);
        } else {
            this.coverGame(false);
        }

        if (wasThere && !isThere) {
            giveFocus(this.standing.state === 'running' ? this.tapTargets[this.standing.turn] : this.againTarget);
        }
    }

    /** After the end it stands as the strip's buttons do: for who sits below */
    openWindow(face, isTurned = false) {
        this.coverGame(true);
        this.stageSince = performance.now();
        this.windowTarget.classList.toggle('is-turned', isTurned);
        this.showFace(face);
        this.placeWindow();
        giveFocus(this.windowTarget);
    }

    closeWindow() {
        if (!this.windowTarget.hidden) {
            this.coverGame(false);
            giveFocus(this.saveTarget);
        }
    }

    coverGame(isCovered) {
        this.windowTarget.hidden = !isCovered;
        this.element.querySelectorAll('[data-behind-window]').forEach((part) => { part.inert = isCovered; });
    }

    /** Under both times where there is room for it, else in the middle; the question stays where the window was */
    placeWindow() {
        const { classList } = this.windowTarget;
        classList.add('is-low');
        const top = this.windowTarget.getBoundingClientRect().top;
        classList.toggle('is-low', this.bigTargets.every((time) => time.getBoundingClientRect().bottom <= top));
    }

    showFace(name) {
        this.faceTargets.forEach((face) => { face.hidden = face.dataset.face !== name; });
        this.windowTarget.setAttribute('aria-labelledby', `puzzle-chess-window-${name}`);
        // With very large letters the button that asks is reached by scrolling, and the question began out of sight
        this.windowTarget.scrollTop = 0;
    }

    sayWhat(stage, names, halves) {
        if (stage === 'running') {
            return this.textsValue.their_turn.replaceAll('%name%', names[this.standing.turn]);
        }

        if (stage === 'finished' || stage === 'out') {
            return halves.find(({ isLit }) => isLit)?.line ?? '';
        }

        return stage === 'tossed' ? this.tossedTarget.textContent : '';
    }

    /** While a clock runs: every picture is drawn, the screen stays on, and the apps' Back stops the clocks first */
    runs(isRunning) {
        cancelAnimationFrame(this.frame);

        if (isRunning) {
            this.wakeLock.request();
            this.frame = requestAnimationFrame(this.draw);
        } else if (this.wakeLock.wanted) {
            this.wakeLock.release();
        }

        this.element.setAttribute('data-native-leave-guard-held-value', String(isRunning));
    }

    /**
     * How much larger the phone makes the letters (_puzzle-chess.scss). `--letters-grown`: also those that forbid it, on Android;
     * taken off the numbers again, which are as large as their half allows. `--letters-seen`: the words, and what grows with them
     */
    measureLetters() {
        const probe = document.createElement('span');
        probe.textContent = '0';

        Object.entries({ grown: '-webkit-text-size-adjust:100%;text-size-adjust:100%;', seen: '' }).forEach(([name, adjust]) => {
            probe.style.cssText = `position:absolute;visibility:hidden;font-size:100px;line-height:1;${adjust}`;
            this.gameTarget.appendChild(probe);
            this.gameTarget.style.setProperty(`--letters-${name}`, (Math.max(100, probe.getBoundingClientRect().height) / 100).toFixed(3));
        });
        probe.remove();
    }

    readSeats() {
        try {
            return storage().getItem(SEATS_KEY);
        } catch {
            return null;
        }
    }

    /** The phone lies between two people; what is wider than high stands in front of both */
    seating() {
        return ['opposite', 'beside'].includes(this.seats) ? this.seats : (this.wide.matches ? 'beside' : 'opposite');
    }

    arrange() {
        const seating = this.seating();
        this.gameTarget.dataset.seats = seating;
        this.gameTarget.dataset.halves = seating === 'beside' && this.wide.matches ? 'columns' : 'rows';
        this.seatsTarget.textContent = seating === 'opposite' ? this.textsValue.beside : this.textsValue.opposite;
    }

    /**
     * Nothing from elsewhere over the halves: a message, a window, the bars. Hidden and not only covered, because a page that is
     * wider than the phone (large letters) makes the game as wide. It is all there again after the game
     */
    coverPage(isCovered) {
        (this.covered ?? []).forEach((element) => { element.hidden = false; });
        this.covered = [];
        document.body.classList.toggle(PLAYS, isCovered);

        for (let part = this.gameTarget; isCovered && part !== document.body && part.parentElement; part = part.parentElement) {
            [...part.parentElement.children].filter((element) => element !== part && !element.hidden).forEach((element) => {
                element.hidden = true;
                this.covered.push(element);
            });
        }
    }
}
