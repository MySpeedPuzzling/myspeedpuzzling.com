<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\PeopleWords;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `person_on_list(name, code, is_private)` - a person on one of the player's own lists as text ("Hidden Puzzler #CODE" when they
 * are private to the player): the same words the message says when they leave it (PeopleWords).
 */
final class PeopleTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private PeopleWords $peopleWords,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('person_on_list', $this->peopleWords->onList(...)),
        ];
    }
}
