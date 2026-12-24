<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Home's sticky row of chips lies in one box that clips sideways: Home's own `.hf-page`, never in `<main>`'s clip as well.
 * With two, iOS placed the row up to 2 px off in most frames while the page scrolled: it trembled, with a line of the card
 * behind above it. With none, Home could pan sideways (docs/features/home-feed/phase-2-feed.md, 2026-12-09 and 2026-12-24).
 */
final class HomeFeedOneClipTest extends TestCase
{
    public function testOnlyHomesOwnBoxClipsSideways(): void
    {
        $home = (string) file_get_contents(__DIR__ . '/../assets/styles/_home-feed.scss');

        self::assertSame(1, preg_match_all('~^\s*overflow(-x)?:\s*clip~m', $home), 'One clip on Home, not a second one inside it');
        self::assertMatchesRegularExpression('~^\.hf-page \{[^}]*overflow-x: clip;~m', $home);
        self::assertMatchesRegularExpression('~^main:has\(\.hf-page\) \{\s*overflow-x: visible;~m', $home, '<main> clips on phones (app.scss), not on Home');
    }
}
