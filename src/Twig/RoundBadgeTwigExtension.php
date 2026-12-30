<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Value\RoundBadgeColor;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `round_badge(chosenColor, schedulePosition)` - the colour of a round's dot on the event pages (RoundBadgeColor), for
 * the round form's preview: `background`, `automatic` (no colour of its own) and `automaticBackground` (the colour it
 * gets without one).
 */
final class RoundBadgeTwigExtension extends AbstractExtension
{
    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('round_badge', $this->roundBadge(...)),
        ];
    }

    /**
     * @return array{background: string, automatic: bool, automaticBackground: string}
     */
    public function roundBadge(null|string $chosenColor, int $schedulePosition): array
    {
        return [
            'background' => RoundBadgeColor::background($chosenColor, $schedulePosition),
            'automatic' => RoundBadgeColor::chosen($chosenColor) === null,
            'automaticBackground' => RoundBadgeColor::automatic($schedulePosition),
        ];
    }
}
