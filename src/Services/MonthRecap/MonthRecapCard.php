<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\MonthRecap;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * The finished month the viewer has a card for ("Your December is ready", docs/features/month-recap.md). Whatever fails
 * here is logged and shows nothing: Home and the profile go on without it. Kept per request (FrankenPHP worker: reset
 * between requests): Home asks which box stands above the feed, then the card asks for its month.
 */
final class MonthRecapCard implements ResetInterface
{
    private bool $asked = false;

    /** @var null|array{month: string, name: string} */
    private null|array $card = null;

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MonthRecapAvailability $monthRecapAvailability,
        readonly private RequestStack $requestStack,
        readonly private LoggerInterface $logger,
    ) {
    }

    /**
     * @return null|array{month: string, name: string}
     */
    public function forViewer(): null|array
    {
        if ($this->asked === false) {
            $this->asked = true;
            $this->card = $this->ask();
        }

        return $this->card;
    }

    public function reset(): void
    {
        $this->asked = false;
        $this->card = null;
    }

    /**
     * @return null|array{month: string, name: string}
     */
    private function ask(): null|array
    {
        try {
            $player = $this->retrieveLoggedUserProfile->getProfile();
            $month = $player !== null ? $this->monthRecapAvailability->cardMonth($player) : null;

            return $month === null ? null : [
                'month' => $month->format('Y-m'),
                'name' => MonthRecapFacts::monthName($month, $this->requestStack->getCurrentRequest()?->getLocale() ?? 'en'),
            ];
        } catch (Throwable $exception) {
            $this->logger->warning('The month recap could not be asked for - the page is shown without it', ['exception' => $exception]);

            return null;
        }
    }
}
