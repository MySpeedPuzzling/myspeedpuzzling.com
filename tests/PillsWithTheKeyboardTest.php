<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The two pills at the end of the screen are away while somebody types: they came up with the keyboard and lay over the
 * button that posts a comment. The online event pages stay as they are until the events of February 2027 are over
 */
final class PillsWithTheKeyboardTest extends TestCase
{
    #[DataProvider('providePills')]
    public function testThePillIsAwayTheWayItIsWhileScrolling(string $file, string $scrolledAway, string $away): void
    {
        $styles = file_get_contents(__DIR__ . '/../assets/styles/' . $file);
        self::assertIsString($styles);

        self::assertMatchesRegularExpression('/\n    ' . preg_quote($scrolledAway, '/') . ' \{\s+@include ' . $away . ';/', $styles);
        self::assertMatchesRegularExpression('/\n    @include with-the-keyboard \{\s+@include ' . $away . ';/', $styles);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function providePills(): iterable
    {
        yield 'Compare' => ['_comparison-entry.scss', '&.is-away:not(.is-aside)', 'comparison-launcher-away'];
        yield 'Your event is live' => ['_live-event-pill.scss', '&.is-away', 'live-event-pill-away'];
    }

    public function testTheKeyboardIsTheAppsAndTheWebsitesAndNeverAnOnlineEvents(): void
    {
        $styles = file_get_contents(__DIR__ . '/../assets/styles/_comparison-entry.scss');
        self::assertIsString($styles);
        self::assertSame(1, preg_match('/@mixin with-the-keyboard \{\n(.*?) \{\n/s', $styles, $found));
        $selectors = array_map(trim(...), explode(',', $found[1] ?? ''));

        self::assertSame([
            'html.native-keyboard-up body:not(.links-as-before) &',
            ':root.is-typing body:not(.links-as-before) &',
        ], $selectors);

        // The classes the scripts set
        self::assertStringContainsString("toggle('native-keyboard-up'", (string) file_get_contents(__DIR__ . '/../assets/controllers/native_keyboard_fields_controller.js'));
        self::assertStringContainsString("'is-typing'", (string) file_get_contents(__DIR__ . '/../assets/phone_bar.js'));
    }
}
