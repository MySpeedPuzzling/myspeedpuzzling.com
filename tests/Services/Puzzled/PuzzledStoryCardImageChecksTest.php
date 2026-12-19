<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Puzzled;

use Imagick;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Results\Puzzled\PuzzledCardText;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCardRenderer;
use SpeedPuzzling\Web\Value\PuzzledCardStyle;
use SpeedPuzzling\Web\Value\PuzzledCardVariant;
use SpeedPuzzling\Web\Value\PuzzledTier;

/**
 * The Story card's automatic image checks for every tier in every locale (PuzzledCardTestCase: size and file limits,
 * nothing but the background in Instagram's bars, every text inside its box, in a font with its glyphs, readable) - the
 * four styles take turns. In its own class so ParaTest runs it beside the other image checks.
 */
final class PuzzledStoryCardImageChecksTest extends PuzzledCardTestCase
{
    /**
     * Every tier in every locale; the four styles take turns, so each tier and each locale meets several of them (a
     * card with covers for From my puzzles, else it would be Light)
     *
     * @return iterable<string, array{PuzzledTier, string, PuzzledCardStyle}>
     */
    public static function tiersAndLocales(): iterable
    {
        $styles = PuzzledCardStyle::cases();

        foreach (PuzzledTier::cases() as $tierIndex => $tier) {
            foreach (self::LOCALES as $localeIndex => $locale) {
                $style = $styles[($tierIndex + $localeIndex) % count($styles)];
                yield "{$tier->value}, {$locale}, {$style->value}" => [$tier, $locale, $style];
            }
        }
    }

    #[DataProvider('tiersAndLocales')]
    public function testTheStoryCardPassesTheImageChecks(PuzzledTier $tier, string $locale, PuzzledCardStyle $style): void
    {
        // "From my puzzles" is never offered on the community's card (PuzzledCardUrls::offered()): Dark, its default
        $style = $tier === PuzzledTier::Community && $style === PuzzledCardStyle::Covers ? PuzzledCardStyle::Dark : $style;
        $covers = $style === PuzzledCardStyle::Covers || $tier === PuzzledTier::Community ? 4 : 0;
        $facts = self::facts($tier, covers: $covers);
        $bytes = self::noisyCovers($covers);
        $image = $this->renderer()->draw($facts, PuzzledCardVariant::Story, $style, $locale, $bytes);

        self::assertSame($style, $image->style);
        self::assertSame('image/jpeg', $image->mimeType);
        self::assertLessThan(PuzzledCardRenderer::STORY_MAX_BYTES, strlen($image->content));

        $canvas = self::decoded($image, 1080, 1920);
        $pictures = $this->renderer()->decodedCovers($facts, $bytes);
        self::assertSafeZonesHoldOnlyTheBackground($canvas, $style, $pictures);
        array_map(static fn (Imagick $picture): bool => $picture->clear(), $pictures);
        self::assertTextsPass($image, $canvas, PuzzledCardVariant::Story);

        $drawn = array_map(static fn (PuzzledCardText $text): string => $text->text, $image->texts);
        self::assertContains(PuzzledCardRenderer::BRAND, $drawn, 'The brand is never translated');
        // The community's card names nobody: its head line where a name stands, the bare site
        self::assertContains($this->renderer()->headOf($facts, $locale), $drawn);
        self::assertContains($facts->isCommunity() ? PuzzledCardRenderer::SITE : PuzzledCardRenderer::SITE . '/@pzcard', $drawn);

        $canvas->clear();
    }
}
