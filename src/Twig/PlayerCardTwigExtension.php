<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `<a href="…profile…"{{ player_card(player.playerId, hidden: hidden) }}>` - what makes a tap on a player open their card
 * (docs/features/players-page/README.md "The player card"). The only place that writes `data-player-card` and
 * `data-standing-card`; players_card_controller.js on <body> does the rest. `rating: true` opens the MSP Rating card, for a
 * player on the ladder only.
 *
 * `hidden` has no default on purpose: every list has to say whether the viewer may know who this is. Nothing is printed
 * for a hidden player - the address would give away who it is - and for somebody without an account.
 */
final class PlayerCardTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('player_card', $this->attribute(...), ['is_safe' => ['html']]),
            new TwigFunction('tier_card', $this->tierCard(...), ['is_safe' => ['html']]),
            new TwigFunction('place_card', $this->placeCard(...), ['is_safe' => ['html']]),
        ];
    }

    public function attribute(null|string $playerId, bool $hidden, bool $rating = false): string
    {
        if ($playerId === null || $hidden) {
            return '';
        }

        $url = $this->urlGenerator->generate($rating ? 'msp_rating_card' : 'player_card', ['playerId' => $playerId]);

        // The rating card is higher: its grey shapes too (players_card_controller.js)
        return ' data-player-card="' . htmlspecialchars($url, ENT_QUOTES) . '"' . ($rating ? ' data-rating-card' : '');
    }

    /**
     * On the profile, on the player's skill tier: what is behind it (SkillTierCardController). The page decides with
     * SkillTierStanding::hasDetails() whether there is anything
     */
    public function tierCard(string $playerId): string
    {
        return $this->standingCard($this->urlGenerator->generate('skill_tier_card', ['playerId' => $playerId]));
    }

    /**
     * On the profile, on the player's place: the MSP Rating card without the person, who is on the page behind it
     */
    public function placeCard(string $playerId): string
    {
        return $this->standingCard($this->urlGenerator->generate('msp_rating_card', ['playerId' => $playerId, 'standing' => 1])) . ' data-rating-card';
    }

    private function standingCard(string $url): string
    {
        return ' data-standing-card="' . htmlspecialchars($url, ENT_QUOTES) . '"';
    }
}
