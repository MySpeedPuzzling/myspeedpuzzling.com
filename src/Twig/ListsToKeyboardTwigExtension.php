<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\ListsToKeyboard;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `lists_to_keyboard_is_on()`: whether the list under a field goes down to a phone's keyboard on this page (ListsToKeyboard)
 */
final class ListsToKeyboardTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private ListsToKeyboard $listsToKeyboard,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('lists_to_keyboard_is_on', $this->listsToKeyboard->isOn(...)),
        ];
    }
}
