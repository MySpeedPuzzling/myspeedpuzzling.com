<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Puzzled;

use SpeedPuzzling\Web\Query\GetYearRecap;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\Puzzled\PuzzledCardFacts;
use SpeedPuzzling\Web\Results\Puzzled\YearRecap;
use SpeedPuzzling\Web\Value\PuzzledCardStyle;
use SpeedPuzzling\Web\Value\PuzzledCardVariant;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The signed URLs of a player's own "Puzzled" cards (route `puzzled_card`, PuzzledCardSignature) for the share slide
 * (templates/puzzled/_share_buttons.html.twig), one pair per style the player may pick: Light, Dark, Colour and - when
 * the card has a cover picture - From my puzzles, the default (else Light). The community's card (forCommunity()):
 * Light, Dark (the default) and Colour, unsigned. Only for the owner's own story: an admin's
 * `?as=` preview never gets one. Absolute, because the apps' share bridge downloads them by itself.
 */
readonly final class PuzzledCardUrls
{
    public function __construct(
        private PuzzledCards $puzzledCards,
        private PuzzledCardSignature $signature,
        private UrlGeneratorInterface $urlGenerator,
        private PuzzledCardRenderer $renderer,
        private GetYearRecap $getYearRecap,
    ) {
    }

    /**
     * `about`: what the card says as text (PuzzledCardRenderer::describe()), for the share step's preview alt
     *
     * @return array{style: string, story: string, og: string, styles: array<string, array{story: string, og: string}>, year: int, about: array{line: string, numbers: string}}
     */
    public function forOwner(YearRecap $recap, PlayerProfile $owner, string $locale): array
    {
        $facts = PuzzledCardFacts::of($recap, $owner);
        $styles = [];

        foreach (self::offered($facts) as $style) {
            $styles[$style->value] = [
                'story' => $this->url($facts, PuzzledCardVariant::Story, $style, $locale),
                'og' => $this->url($facts, PuzzledCardVariant::Og, $style, $locale),
            ];
        }

        $default = self::defaultStyle($facts);

        return [
            'style' => $default->value,
            'story' => $styles[$default->value]['story'] ?? '',
            'og' => $styles[$default->value]['og'] ?? '',
            'styles' => $styles,
            'year' => $facts->year,
            'about' => $this->renderer->describe($facts, $locale),
        ];
    }

    /**
     * The community's card (a guest, a year without a solve yet): the same URLs for everybody, unsigned - the card is
     * nobody's (PuzzledCommunityCardController); its version follows the snapshot. Null while no snapshot is stored.
     *
     * @return null|array{style: string, story: string, og: string, styles: array<string, array{story: string, og: string}>, year: int, about: array{line: string, numbers: string}, community: true}
     */
    public function forCommunity(int $year, string $locale): null|array
    {
        $recap = $this->getYearRecap->forCommunity($year);

        if ($recap === null) {
            return null;
        }

        $facts = PuzzledCardFacts::community($year, $recap->community);
        $styles = [];

        foreach (self::offered($facts) as $style) {
            $styles[$style->value] = [
                'story' => $this->communityUrl($facts, PuzzledCardVariant::Story, $style, $locale),
                'og' => $this->communityUrl($facts, PuzzledCardVariant::Og, $style, $locale),
            ];
        }

        $default = self::defaultStyle($facts);

        return [
            'style' => $default->value,
            'story' => $styles[$default->value]['story'] ?? '',
            'og' => $styles[$default->value]['og'] ?? '',
            'styles' => $styles,
            'year' => $year,
            'about' => $this->renderer->describe($facts, $locale),
            'community' => true,
        ];
    }

    /**
     * @return array{_locale: string, variant: string, style: string, version: string, ext: string}
     */
    public function communityParameters(PuzzledCardFacts $facts, PuzzledCardVariant $variant, PuzzledCardStyle $style, string $locale): array
    {
        return [
            '_locale' => $locale,
            'variant' => $variant->value,
            'style' => $style->value,
            'version' => $this->puzzledCards->versionOf($facts, $variant, $style, $locale),
            'ext' => PuzzledCards::extensionOf($facts, $variant),
        ];
    }

    private function communityUrl(PuzzledCardFacts $facts, PuzzledCardVariant $variant, PuzzledCardStyle $style, string $locale): string
    {
        return $this->urlGenerator->generate('puzzled_community_card', $this->communityParameters($facts, $variant, $style, $locale), UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /**
     * The styles the share step offers, in its order: From my puzzles only for a card with a cover picture
     *
     * @return list<PuzzledCardStyle>
     */
    public static function offered(PuzzledCardFacts $facts): array
    {
        $styles = [];

        foreach (PuzzledCardStyle::cases() as $style) {
            // "From my puzzles" is the owner's own covers - never on the community's card (other people's puzzles)
            if ($style !== PuzzledCardStyle::Covers || ($facts->hasCoverPictures() && $facts->isCommunity() === false)) {
                $styles[] = $style;
            }
        }

        return $styles;
    }

    public static function defaultStyle(PuzzledCardFacts $facts): PuzzledCardStyle
    {
        if ($facts->isCommunity()) {
            return PuzzledCardStyle::Dark;
        }

        return $facts->hasCoverPictures() ? PuzzledCardStyle::default() : PuzzledCardStyle::Light;
    }

    /**
     * @return array{_locale: string, variant: string, style: string, version: string, ext: string}
     */
    public function parameters(PuzzledCardFacts $facts, PuzzledCardVariant $variant, PuzzledCardStyle $style, string $locale): array
    {
        return [
            '_locale' => $locale,
            'variant' => $variant->value,
            'style' => $style->value,
            'version' => $this->signature->token($facts->playerId, $facts->year, $variant, $style, $locale, $this->puzzledCards->versionOf($facts, $variant, $style, $locale)),
            'ext' => PuzzledCards::extensionOf($facts, $variant),
        ];
    }

    private function url(PuzzledCardFacts $facts, PuzzledCardVariant $variant, PuzzledCardStyle $style, string $locale): string
    {
        return $this->urlGenerator->generate('puzzled_card', $this->parameters($facts, $variant, $style, $locale), UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
