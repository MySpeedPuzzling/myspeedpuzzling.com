<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\RoundNames;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `round_name(round.name, round.generatedName)`: a round's name on players' pages - in the reader's language when we made
 * it ourselves, else as typed (RoundNames)
 */
final class RoundNameTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private RoundNames $roundNames,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('round_name', $this->roundNames->shown(...)),
        ];
    }
}
