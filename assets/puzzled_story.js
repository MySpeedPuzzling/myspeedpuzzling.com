/**
 * Puzzled 2026, the year-in-review story (templates/puzzled/story.html.twig, docs/features/puzzled-2026.md "The story
 * page") - its own small bundle: Stimulus and the story's four controllers, registered eagerly so the first slide is
 * interactive as soon as this file runs. Nothing of the site's `app` bundle (no Turbo - the native apps get Turbo from
 * `live_entry_native`, which their WebView needs to finish a visit - no Bootstrap, no other controllers).
 *
 * The controllers live in assets/puzzled/, outside assets/controllers/: the site's bundle (its controller context)
 * never sees them, and this bundle carries them itself - the page needs runtime.js and puzzled_story.js, nothing else.
 */

import './styles/puzzled_story.scss';
import { Application } from '@hotwired/stimulus';
import PuzzledStoryController from './puzzled/story_controller.js';
import PuzzledGuessController from './puzzled/guess_controller.js';
import PuzzledLastPieceController from './puzzled/last_piece_controller.js';
import PuzzledShareController from './puzzled/puzzled_share_controller.js';

const application = Application.start();
application.register('puzzled-story', PuzzledStoryController);
application.register('puzzled-guess', PuzzledGuessController);
application.register('puzzled-last-piece', PuzzledLastPieceController);
application.register('puzzled-share', PuzzledShareController);
