/**
 * Puzzle chess without a signal (templates/puzzle_chess/copy.html.twig, docs/features/puzzle-chess.md "Without a signal"): the
 * very controller of the page, registered at once, and Bootstrap's window for the time limit. In one file of its own, because
 * the service worker stores what entrypoints.json lists for this entry; a lazy chunk would be missing (PuzzleChessCopyTest).
 */

import 'bootstrap/js/src/modal';
import { Application } from '@hotwired/stimulus';
import PuzzleChessController from './controllers/puzzle_chess_controller.js';

const application = Application.start();
application.register('puzzle-chess', PuzzleChessController);
