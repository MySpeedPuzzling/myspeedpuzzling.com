<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Puzzled;

use Imagick;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Results\Puzzled\PuzzledCardText;
use SpeedPuzzling\Web\Results\Puzzled\RecapPersonalityReason;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCardFonts;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCardRenderer;
use SpeedPuzzling\Web\Value\PuzzledCardStyle;
use SpeedPuzzling\Web\Value\PuzzledCardVariant;
use SpeedPuzzling\Web\Value\PuzzledPersonality;
use SpeedPuzzling\Web\Value\PuzzledTier;

/**
 * The other image check matrices (PuzzledCardTestCase): the og image for every tier and style, the Story with the
 * pictures that make files big (noisy covers) in every style, and every locale's longest why line plus the tallest
 * identity row. Each image check renders, encodes and decodes a whole card, so the matrices cover each axis where it
 * matters instead of every combination: the texts' layout depends on the locale, the tier and the small text's weight
 * (SemiBold in Colour only - the widest lines), the background and contrast on the style.
 */
final class PuzzledCardImageMatricesTest extends PuzzledCardTestCase
{
    /**
     * Every tier in Colour - the only style whose small text is SemiBold (palette 'small'), so its lines are the widest:
     * Light, Dark and From my puzzles lay the texts out alike - and every other style once, for its background and
     * contrast (From my puzzles with its mosaic twice). Each image costs a full render and decode, so the matrix is not
     * every tier in every style (2026-12-12, docs/ci-pipeline.md "Test suite speed").
     *
     * @return iterable<string, array{PuzzledTier, PuzzledCardStyle}>
     */
    public static function tiersAndStyles(): iterable
    {
        $others = [
            PuzzledTier::Full->value => PuzzledCardStyle::Light,
            PuzzledTier::Short->value => PuzzledCardStyle::Dark,
            PuzzledTier::Single->value => PuzzledCardStyle::Covers,
            // Never "From my puzzles" on the community's card: Dark, its default
            PuzzledTier::Community->value => PuzzledCardStyle::Dark,
        ];

        foreach (PuzzledTier::cases() as $tier) {
            foreach ([PuzzledCardStyle::Colour, $others[$tier->value]] as $style) {
                yield "{$tier->value}, {$style->value}" => [$tier, $style];
            }
        }
    }

    #[DataProvider('tiersAndStyles')]
    public function testTheOgImagePassesTheImageChecks(PuzzledTier $tier, PuzzledCardStyle $style): void
    {
        $facts = self::facts($tier, covers: 9);
        $image = $this->renderer()->draw($facts, PuzzledCardVariant::Og, $style, 'en', self::noisyCovers(count($facts->covers)));

        self::assertSame($style, $image->style);
        self::assertSame('image/jpeg', $image->mimeType);
        self::assertLessThan(PuzzledCardRenderer::OG_MAX_BYTES, strlen($image->content), 'og image over 300 KB');

        $canvas = self::decoded($image, 1200, 630);
        self::assertTextsPass($image, $canvas, PuzzledCardVariant::Og);

        // Whose year and where: the name, the tier's line under the emblem (the personality and why, else the kind
        // line; the community card says whose figures they are), the brand and the site - nothing else
        $drawn = array_map(static fn (PuzzledCardText $text): string => $text->text, $image->texts);
        // The community's card names nobody: "Puzzlers around the world" and the bare site
        $head = $facts->isCommunity() ? 'Puzzlers around the world' : $facts->name;
        $site = $facts->isCommunity() ? PuzzledCardRenderer::SITE : PuzzledCardRenderer::SITE . '/@pzcard';
        // The community's podium plate is drawn first, its head line next
        self::assertSame($head, $drawn[$facts->isCommunity() ? 1 : 0]);
        self::assertContains(PuzzledCardRenderer::BRAND, $drawn);
        self::assertSame($site, $drawn[count($drawn) - 1]);
        $allowed = [$head, PuzzledCardRenderer::BRAND, $site];
        $expected = match ($tier) {
            PuzzledTier::Full => ['The Metronome', 'My puzzle personality', 'Puzzles in 11 of the 12 months'],
            PuzzledTier::Short => ['Piece by piece, my puzzle year'],
            PuzzledTier::Single => ['One puzzle, and it counts'],
            // The community's podium under its plate (drawOgPodium()), not the players' jigsaw strip
            PuzzledTier::Community => ['Puzzles of the year', 'Part of a year of puzzling', 'Our community in 2026'],
        };

        foreach ($expected as $line) {
            // A line may wrap in two
            self::assertStringContainsString($line, implode(' ', $drawn));
        }

        $drawn = array_filter($drawn, static function (string $text) use ($expected): bool {
            foreach ($expected as $line) {
                if (str_contains($line, $text)) {
                    return false;
                }
            }

            return true;
        });

        self::assertSame([], array_values(array_diff($drawn, $allowed)));
        $canvas->clear();
    }

    #[DataProvider('styles')]
    public function testAStoryWithPicturesIsAJpegUnderTheLimit(PuzzledCardStyle $style): void
    {
        $facts = self::facts(PuzzledTier::Full, covers: 9);
        $bytes = self::noisyCovers(9);
        $image = $this->renderer()->draw($facts, PuzzledCardVariant::Story, $style, 'de', $bytes);

        self::assertSame($style, $image->style);
        self::assertSame('image/jpeg', $image->mimeType);
        self::assertLessThan(PuzzledCardRenderer::STORY_MAX_BYTES, strlen($image->content));

        $canvas = self::decoded($image, 1080, 1920);
        $pictures = $this->renderer()->decodedCovers($facts, $bytes);
        self::assertSafeZonesHoldOnlyTheBackground($canvas, $style, $pictures);
        array_map(static fn (Imagick $picture): bool => $picture->clear(), $pictures);
        self::assertTextsPass($image, $canvas, PuzzledCardVariant::Story);
        $canvas->clear();
    }

    /**
     * @return iterable<string, array{PuzzledCardStyle}>
     */
    public static function styles(): iterable
    {
        foreach (PuzzledCardStyle::cases() as $style) {
            yield $style->value => [$style];
        }
    }

    /**
     * Every locale's longest why line in Colour - the only style whose small text is SemiBold, so its lines are the
     * widest (Light, Dark and From my puzzles lay the texts out alike) - and the tallest identity row (fr event_regular,
     * whose name takes two lines: "Habitué / des événements") in every style, for their backgrounds, contrast, safe
     * zones and file sizes (From my puzzles with 9 noisy covers)
     *
     * @return iterable<string, array{string, PuzzledCardStyle, null|PuzzledPersonality}>
     */
    public static function localesAndStyles(): iterable
    {
        foreach (self::LOCALES as $locale) {
            yield "{$locale}, colour" => [$locale, PuzzledCardStyle::Colour, null];
        }

        foreach (PuzzledCardStyle::cases() as $style) {
            yield "fr, {$style->value}, the tallest row" => ['fr', $style, PuzzledPersonality::EventRegular];
        }
    }

    /**
     * The longest why line of each locale (4-digit figures, the personality whose line is widest) under a two-line
     * name, in every style (9 covers on From my puzzles, the tints on the others), on both cards: inside its box, out
     * of the Story's safe zones, inside the og, every contrast
     */
    #[DataProvider('localesAndStyles')]
    public function testTheLongestWhyLinePassesTheImageChecks(string $locale, PuzzledCardStyle $style, null|PuzzledPersonality $personality): void
    {
        $renderer = $this->renderer();
        $reason = new RecapPersonalityReason(1234, 1500);
        $longest = [-1.0, PuzzledPersonality::Steady];

        foreach (PuzzledPersonality::cases() as $candidate) {
            $layout = $renderer->personalityLayout(self::facts(PuzzledTier::Full, personality: $candidate, reason: $reason), $locale);
            self::assertNotNull($layout['storyWhy']);
            self::assertNotNull($layout['ogWhy']);
            [$size, $lines] = $layout['storyWhy'];
            $widest = 0.0;

            foreach ($lines as $line) {
                $widest = max($widest, PuzzledCardFonts::width($line, PuzzledCardFonts::MEDIUM, $size));
            }

            // Most lines first (the Story's, then the og's), then the widest
            $score = count($lines) * 1000 + count($layout['ogWhy'][1]) * 100 + $widest / 10;

            if ($score > $longest[0]) {
                $longest = [$score, $candidate];
            }
        }

        $covers = $style === PuzzledCardStyle::Covers ? 9 : 0;
        $facts = self::facts(PuzzledTier::Full, name: self::LONG_NAME, covers: $covers, personality: $personality ?? $longest[1], reason: $reason);
        $why = $renderer->why($facts, $locale);
        $bytes = self::noisyCovers($covers);

        foreach (PuzzledCardVariant::cases() as $variant) {
            $image = $renderer->draw($facts, $variant, $style, $locale, $bytes);
            $canvas = self::decoded($image, $variant->width(), $variant->height());
            self::assertTextsPass($image, $canvas, $variant);
            self::assertLessThan($variant === PuzzledCardVariant::Og ? PuzzledCardRenderer::OG_MAX_BYTES : PuzzledCardRenderer::STORY_MAX_BYTES, strlen($image->content));

            if ($variant === PuzzledCardVariant::Story) {
                $pictures = $renderer->decodedCovers($facts, $bytes);
                self::assertSafeZonesHoldOnlyTheBackground($canvas, $image->style, $pictures);
                array_map(static fn (Imagick $picture): bool => $picture->clear(), $pictures);
            }

            $drawn = implode('', array_map(static fn (PuzzledCardText $text): string => $text->text, $image->texts));
            self::assertStringContainsString((string) preg_replace('/\s+/u', '', PuzzledCardFonts::normalize((string) $why)), (string) preg_replace('/\s+/u', '', $drawn), "{$variant->value}: the why line is not drawn");
            $canvas->clear();
        }
    }
}
