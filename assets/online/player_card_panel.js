/**
 * The player card (player_card.js) as a panel of the compete page (panels.js, venue-parts.md §0): its mount element
 * holds the card's `<dialog>`, its texts are `compete/panels/_player_card_texts.html.twig` - `card_rating`,
 * `card_rating_value`, `card_level`, `card_profile`, `card_close` (used in player_card.js).
 */

import { register } from './panels.js';
import { createPlayerCard } from './player_card.js';

export default register(createPlayerCard());
