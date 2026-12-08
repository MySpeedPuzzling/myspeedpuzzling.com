<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Puzzled;

use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\Puzzled\PuzzledCardFacts;
use SpeedPuzzling\Web\Results\Puzzled\YearRecap;
use SpeedPuzzling\Web\Value\PuzzledCardVariant;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The signed URLs of a player's own "Puzzled" cards (route `puzzled_card`, PuzzledCardSignature) for the share slide
 * (templates/puzzled/_share_buttons.html.twig). Only for the owner's own story: an admin's `?as=` preview never gets
 * one. Absolute, because the apps' share bridge downloads them by itself.
 */
readonly final class PuzzledCardUrls
{
    public function __construct(
        private PuzzledCards $puzzledCards,
        private PuzzledCardSignature $signature,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * @return array{story: string, og: string}
     */
    public function forOwner(YearRecap $recap, PlayerProfile $owner, string $locale): array
    {
        $facts = PuzzledCardFacts::of($recap, $owner);

        return [
            'story' => $this->url($facts, PuzzledCardVariant::Story, $locale),
            'og' => $this->url($facts, PuzzledCardVariant::Og, $locale),
        ];
    }

    /**
     * @return array{_locale: string, variant: string, version: string, ext: string}
     */
    public function parameters(PuzzledCardFacts $facts, PuzzledCardVariant $variant, string $locale): array
    {
        return [
            '_locale' => $locale,
            'variant' => $variant->value,
            'version' => $this->signature->token($facts->playerId, $facts->year, $variant, $locale, $this->puzzledCards->versionOf($facts, $variant, $locale)),
            'ext' => PuzzledCards::extensionOf($facts, $variant),
        ];
    }

    private function url(PuzzledCardFacts $facts, PuzzledCardVariant $variant, string $locale): string
    {
        return $this->urlGenerator->generate('puzzled_card', $this->parameters($facts, $variant, $locale), UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
