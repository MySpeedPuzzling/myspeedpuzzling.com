/**
 * Puzzled 2026, the year-in-review story (templates/puzzled/story.html.twig, docs/features/puzzled-2026.md "The story
 * page") - its own small bundle: Stimulus and the story's three controllers, registered eagerly so the first slide is
 * interactive as soon as this file runs. Nothing of the site's `app` bundle (no Turbo - the native apps get Turbo from
 * `live_entry_native`, which their WebView needs to finish a visit - no Bootstrap, no other controllers).
 *
 * The controllers live in assets/controllers/ marked lazy, so the site's own bundle never loads them.
 */

import './styles/puzzled_story.scss';
import { Application } from '@hotwired/stimulus';
import PuzzledStoryController from './controllers/puzzled_story_controller.js';
import PuzzledGuessController from './controllers/puzzled_guess_controller.js';
import PuzzledLastPieceController from './controllers/puzzled_last_piece_controller.js';

const application = Application.start();
application.register('puzzled-story', PuzzledStoryController);
application.register('puzzled-guess', PuzzledGuessController);
application.register('puzzled-last-piece', PuzzledLastPieceController);
