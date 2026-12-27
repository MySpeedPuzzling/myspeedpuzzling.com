<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Panther;

use Facebook\WebDriver\WebDriverDimension;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;

/**
 * The site header is `position: sticky` and every viewport-fixed overlay follows
 * the measured `--header-height` (header_height_controller.js). It used to be
 * `position: fixed` with `main` reserving a hardcoded 97/101px for it, so any
 * header taller than the guess - the Spanish navbar wraps, the sign-in migration
 * strip once sat above the topbar - simply covered the page heading.
 *
 * None of that can be reasoned about from the stylesheet, so this measures the
 * real boxes in a real browser.
 */
final class StickyHeaderTest extends AbstractPantherTestCase
{
    public function testPageContentAlwaysClearsTheHeader(): void
    {
        $client = self::createBrowserClient();

        // German is the longest copy, Spanish has the widest navbar - both used to
        // be the cases that broke
        foreach ([[390, 844], [1440, 900]] as [$width, $height]) {
            $client->manage()->window()->setSize(new WebDriverDimension($width, $height));

            foreach (['/en/puzzle', '/de/puzzle', '/es/puzzles'] as $path) {
                $client->request('GET', $path);

                $geometry = $client->executeScript(<<<'JS'
                    var header = document.querySelector('header');
                    var heading = document.querySelector('main h1');
                    var headerRect = header.getBoundingClientRect();
                    return {
                        headerPosition: window.getComputedStyle(header).position,
                        headerHeight: Math.round(headerRect.height),
                        headerTop: Math.round(headerRect.top),
                        headingClear: Math.round(heading.getBoundingClientRect().top - headerRect.bottom),
                        cssVariable: parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--header-height'))
                    };
                JS);

                self::assertIsArray($geometry);
                $message = sprintf('%s at %dx%d: %s', $path, $width, $height, json_encode($geometry));

                // Sticky, not fixed: the header takes its own space, so no page needs
                // to know how tall it happens to be
                self::assertSame('sticky', $geometry['headerPosition'], $message);
                self::assertSame(0, $geometry['headerTop'], $message);

                // Nothing of the page hides underneath the header
                self::assertGreaterThanOrEqual(0, $geometry['headingClear'], $message);

                // Overlays that cannot be in the flow track the measured height (the site search's overlay lies over
                // the header on purpose since docs/features/site-search.md - it is no longer measured here)
                self::assertEqualsWithDelta($geometry['headerHeight'], $geometry['cssVariable'], 1.0, $message);
            }
        }
    }

    public function testHeaderStaysStuckAllTheWayDownAndTheFooterStaysAtTheBottom(): void
    {
        $client = self::createBrowserClient();
        $client->manage()->window()->setSize(new WebDriverDimension(1440, 900));

        // A sticky element only sticks inside its containing block, and `html, body
        // { height: 100% }` made that exactly one viewport - the header came unstuck
        // after roughly one screen of scrolling. body must be free to grow.
        $client->request('GET', '/en/guides/what-is-speed-puzzling');

        $longPage = $client->executeScript(<<<'JS'
            var header = document.querySelector('header');
            var maxScroll = document.documentElement.scrollHeight - window.innerHeight;
            var tops = [];
            [0.25, 0.5, 0.75, 1].forEach(function (fraction) {
                window.scrollTo(0, Math.round(maxScroll * fraction));
                tops.push(Math.round(header.getBoundingClientRect().top));
            });
            window.scrollTo(0, 0);
            return { scrollable: maxScroll, headerTops: tops };
        JS);

        self::assertIsArray($longPage);
        self::assertGreaterThan(1000, $longPage['scrollable'], 'the page must be long enough to prove the point');

        foreach ($longPage['headerTops'] as $top) {
            self::assertSame(0, $top, json_encode($longPage));
        }

        // The `height: 100%` being replaced was there to hold the footer down on
        // short pages - the flex column does that, but prove it
        $client->request('GET', '/en/contact');

        $shortPage = $client->executeScript(<<<'JS'
            var footer = document.querySelector('footer');
            return {
                footerBottom: Math.round(footer.getBoundingClientRect().bottom),
                viewportHeight: window.innerHeight
            };
        JS);

        self::assertIsArray($shortPage);
        self::assertGreaterThanOrEqual($shortPage['viewportHeight'], $shortPage['footerBottom'], json_encode($shortPage));
    }

    /** A link to a round (`#round-<id>`, from the event's facts and its side column) stops with the round under the header */
    public function testAJumpToARoundStopsUnderTheHeader(): void
    {
        $client = self::createBrowserClient();

        foreach ([[390, 844], [1440, 900]] as [$width, $height]) {
            $client->manage()->window()->setSize(new WebDriverDimension($width, $height));
            $client->request('GET', '/en/events/wjpc-2024');
            $client->executeScript(sprintf("location.hash = 'round-%s'", CompetitionRoundFixture::ROUND_WJPC_FINAL));
            $gap = null;

            // The jump glides (scroll-behavior), so its end is waited for
            for ($i = 0; $i < 40; $i++) {
                $before = $gap;
                $gap = $client->executeScript(sprintf(
                    "return Math.round(document.getElementById('round-%s').getBoundingClientRect().top - document.querySelector('header').getBoundingClientRect().bottom)",
                    CompetitionRoundFixture::ROUND_WJPC_FINAL,
                ));

                if ($gap === $before) {
                    break;
                }

                usleep(100_000);
            }

            self::assertIsInt($gap);
            self::assertGreaterThanOrEqual(0, $gap, sprintf('The round stands behind the header at %d px', $width));
            self::assertLessThan(60, $gap, sprintf('The round stands far under the header at %d px', $width));
        }
    }
}
