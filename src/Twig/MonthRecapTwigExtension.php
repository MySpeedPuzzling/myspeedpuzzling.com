<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Controller\MonthRecap\MonthRecapController;
use SpeedPuzzling\Web\Query\GetMonthRecapCardAnswers;
use SpeedPuzzling\Web\Services\MonthRecap\MonthRecapAvailability;
use SpeedPuzzling\Web\Services\MonthRecap\MonthRecapFacts;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Throwable;
use Twig\TwigFunction;

/**
 * The month recap's entry points (docs/features/month-recap.md), all for the signed-in player alone:
 *
 * - `month_recap_card()`: `{month: '2026-12', name: 'December'}` of the card to show on Home and the own profile, else null -
 *   and then nothing of it may be in the page;
 * - `month_recap_link(date)`: '2026-12' while that month can be opened as a recap, else null;
 * - `month_recap_left_in_peace()`: the card stays away because it was hidden three times in a row.
 *
 * They run inside Home, the profile and Statistics: whatever fails here is logged and shows nothing, the page goes on.
 */
final class MonthRecapTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MonthRecapAvailability $monthRecapAvailability,
        readonly private GetMonthRecapCardAnswers $getMonthRecapCardAnswers,
        readonly private RequestStack $requestStack,
        readonly private LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('month_recap_card', $this->card(...)),
            new TwigFunction('month_recap_link', $this->link(...)),
            new TwigFunction('month_recap_left_in_peace', $this->isLeftInPeace(...)),
        ];
    }

    /**
     * @return null|array{month: string, name: string}
     */
    public function card(): null|array
    {
        return $this->orWithout(function (): null|array {
            $player = $this->retrieveLoggedUserProfile->getProfile();
            $month = $player !== null ? $this->monthRecapAvailability->cardMonth($player) : null;

            return $month === null ? null : [
                'month' => $month->format('Y-m'),
                'name' => MonthRecapFacts::monthName($month, $this->requestStack->getCurrentRequest()?->getLocale() ?? 'en'),
            ];
        });
    }

    public function link(DateTimeImmutable $month): null|string
    {
        return $this->orWithout(function () use ($month): null|string {
            $player = $this->retrieveLoggedUserProfile->getProfile();

            return $player !== null && $this->monthRecapAvailability->canOpen($player, MonthRecapController::monthOf($month->format('Y-m')))
                ? $month->format('Y-m')
                : null;
        });
    }

    public function isLeftInPeace(): bool
    {
        return $this->orWithout(function (): bool {
            $player = $this->retrieveLoggedUserProfile->getProfile();

            return $player !== null && $this->getMonthRecapCardAnswers->isLeftInPeace($player->playerId);
        }) ?? false;
    }

    /**
     * @template T
     * @param callable(): T $answer
     * @return null|T
     */
    private function orWithout(callable $answer): mixed
    {
        try {
            return $answer();
        } catch (Throwable $exception) {
            $this->logger->warning('The month recap could not be asked for - the page is shown without it', ['exception' => $exception]);

            return null;
        }
    }
}
