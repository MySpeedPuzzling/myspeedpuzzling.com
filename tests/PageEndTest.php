<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * What stands at the end of a page asks the lengths of `:root` in app.scss (--page-bar, --page-safe, --page-end) and never the
 * device itself: a bar of the site's own takes the place under it by changing them in one place.
 */
final class PageEndTest extends TestCase
{
    private const string STYLES = __DIR__ . '/../assets/styles/';

    /** Style file => why it may ask the device itself */
    private const array ASKS_THE_DEVICE = [
        '_action-list.scss' => 'a sheet over the page',
        '_achievement-medal.scss' => 'a sheet over the page',
        '_comparison-entry.scss' => 'the room under a page of the apps',
        '_compete-stage.scss' => 'an online event, its own page',
        '_estimates.scss' => 'inside a sheet',
        '_events-organizer.scss' => 'a sheet over the page',
        '_filters.scss' => 'a sheet over the page',
        '_home-collection.scss' => 'the photo over everything',
        '_home-feed.scss' => 'the room under a page of the apps',
        '_month-recap.scss' => 'inside the picture editor',
        '_phone-bar.scss' => 'the bar the lengths come from',
        '_puzzle-chess.scss' => 'the game over the page',
        '_result-picture.scss' => 'the picture editor over the page',
        '_side-menu.scss' => 'the menu of the apps',
        '_window.scss' => 'a window over the page',
        '_xp-recap.scss' => 'a sheet over the page',
        'analytics_studio.scss' => 'its own page',
        'app.scss' => 'where the lengths are',
        'compete.scss' => 'an online event, its own page',
        'online_join.scss' => 'an online event, its own page',
        'online_rounds.scss' => 'an online event, its own page',
        'online_watch.scss' => 'an online event, its own page',
        'participants_sheet/_core.scss' => 'its own page',
        'participants_sheet/_people.scss' => 'its own page',
        'players/_card.scss' => 'a sheet over the page',
        'puzzled_story.scss' => 'its own page',
    ];

    public function testThePageAsksTheLengthsNotTheDevice(): void
    {
        $asks = [];

        foreach (['', 'components/', 'participants_sheet/', 'players/'] as $folder) {
            foreach (glob(self::STYLES . $folder . '*.scss') ?: [] as $file) {
                if (str_contains((string) file_get_contents($file), 'env(safe-area-inset-bottom')) {
                    $asks[] = $folder . basename($file);
                }
            }
        }

        $allowed = array_keys(self::ASKS_THE_DEVICE);
        self::assertSame([], array_values(array_diff($asks, $allowed)), 'use var(--page-safe) in a bar at the edge, var(--page-end) for what floats above it');
        self::assertSame([], array_values(array_diff($allowed, $asks)), 'listed, but does not ask any more');
    }

    /** Without app.scss an unknown length throws the whole line away */
    public function testATableOnAnotherWebsiteHasItsOwnValues(): void
    {
        preg_match_all("~^@import '([a-z-]+)';~m", (string) file_get_contents(self::STYLES . 'standing_embed.scss'), $imports);
        $read = 0;

        foreach ($imports[1] as $name) {
            $file = self::STYLES . '_' . $name . '.scss';

            if (is_file($file)) {
                $read++;
                self::assertDoesNotMatchRegularExpression('~var\(--page-(bar|safe|end)\)~', (string) file_get_contents($file), $name . ': var(--page-bar, 0px)');
            }
        }

        self::assertGreaterThan(5, $read);
    }
}
