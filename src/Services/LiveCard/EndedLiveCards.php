<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveCard;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;

/**
 * The cards that go from this phone's lock screen with the next page (native_live_card_controller.js): a stopwatch saved as a
 * result is over, and the page that comes after the save does not know the stopwatch any more.
 */
readonly final class EndedLiveCards
{
    private const string FLASH = 'live_card_ended';

    public function __construct(
        private RequestStack $requestStack,
    ) {
    }

    public function add(string $stopwatchId): void
    {
        $session = $this->requestStack->getSession();

        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add(self::FLASH, 'stopwatch-' . $stopwatchId);
        }
    }

    /**
     * @return list<string> the cards' ids, told once
     */
    public function take(): array
    {
        if ($this->requestStack->getCurrentRequest()?->hasPreviousSession() !== true) {
            return [];
        }

        $session = $this->requestStack->getSession();

        return $session instanceof FlashBagAwareSessionInterface
            ? array_values(array_filter($session->getFlashBag()->get(self::FLASH), is_string(...)))
            : [];
    }
}
