<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\CompetitionToolkit;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\CompetitionToolkit\DisplayDesignSanitizer;
use SpeedPuzzling\Web\Services\CompetitionToolkit\DisplayDesignToCheck;

final class DisplayDesignToCheckTest extends TestCase
{
    public function testTheTypedTextsAreNamedOnceTheTextElementsFirst(): void
    {
        $design = self::design([
            ['type' => 'field', 'props' => ['field' => 'roundName', 'prefix' => 'Now: ', 'suffix' => ' ·']],
            ['type' => 'puzzle', 'props' => ['whenHidden' => 'text', 'hiddenText' => 'Wait for it', 'whenEmpty' => 'hide', 'emptyText' => 'Never shown']],
            ['type' => 'text', 'props' => ['text' => "Round 1\n13 January"]],
            ['type' => 'text', 'props' => ['text' => 'Round 1 13 January']],
            ['type' => 'text', 'props' => ['text' => 'Not on the screen'], 'hidden' => true],
            ['type' => 'text', 'props' => ['text' => '—']],
        ]);

        self::assertSame(['Round 1 13 January', 'Now:', 'Wait for it'], DisplayDesignToCheck::typedTexts($design));
        self::assertSame([], DisplayDesignToCheck::typedTexts([]));
    }

    public function testOnlyAQrCodeWithATypedAddressIsNamed(): void
    {
        self::assertTrue(DisplayDesignToCheck::hasOwnQrAddress(self::design([['type' => 'qr', 'props' => ['target' => 'custom', 'url' => 'https://example.com/tickets']]])));
        self::assertFalse(DisplayDesignToCheck::hasOwnQrAddress(self::design([['type' => 'qr', 'props' => ['target' => 'event', 'url' => null]]])));
        self::assertFalse(DisplayDesignToCheck::hasOwnQrAddress(self::design([['type' => 'qr', 'props' => ['target' => 'custom', 'url' => 'https://example.com'], 'hidden' => true]])));
    }

    public function testNoElementShowsResultsBeforeTheyArePublishedAHiddenOneNeither(): void
    {
        $design = DisplayDesignToCheck::withResultsOncePublished(self::design([
            ['type' => 'leaderboard', 'props' => ['source' => 'live', 'rows' => 5]],
            ['type' => 'ticker', 'props' => ['source' => 'live'], 'hidden' => true],
            ['type' => 'text', 'props' => ['text' => 'live']],
        ]));

        self::assertFalse(DisplayDesignSanitizer::usesLiveResults($design));
        self::assertSame(self::design([
            ['type' => 'leaderboard', 'props' => ['source' => 'published', 'rows' => 5]],
            ['type' => 'ticker', 'props' => ['source' => 'published'], 'hidden' => true],
            ['type' => 'text', 'props' => ['text' => 'live']],
        ]), $design);
    }

    /**
     * @param list<array<string, mixed>> $elements
     * @return array<string, mixed>
     */
    private static function design(array $elements): array
    {
        return ['schema' => 1, 'elements' => $elements];
    }
}
