<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use DateTimeImmutable;
use SpeedPuzzling\Web\Controller\MonthRecap\MonthRecapController;
use SpeedPuzzling\Web\Query\GetMonthRecapCardAnswers;
use SpeedPuzzling\Web\Services\MonthRecap\MonthRecapAvailability;
use SpeedPuzzling\Web\Services\MonthRecap\MonthRecapFacts;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * The month recap's entry points (docs/features/month-recap.md), all for the signed-in player alone:
 *
 * - `month_recap_card()`: `{month: '2026-12', name: 'December'}` of the card to show on Home and the own profile, else null -
 *   and then nothing of it may be in the page;
 * - `month_recap_link(date)`: '2026-12' while that month can be opened as a recap, else null;
 * - `month_recap_left_in_peace()`: the card stays away because it was hidden three times in a row.
 */
final class MonthRecapTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MonthRecapAvailability $monthRecapAvailability,
        readonly private GetMonthRecapCardAnswers $getMonthRecapCardAnswers,
        readonly private RequestStack $requestStack,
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
        $player = $this->retrieveLoggedUserProfile->getProfile();
        $month = $player !== null ? $this->monthRecapAvailability->cardMonth($player) : null;

        return $month === null ? null : [
            'month' => $month->format('Y-m'),
            'name' => MonthRecapFacts::monthName($month, $this->requestStack->getCurrentRequest()?->getLocale() ?? 'en'),
        ];
    }

    public function link(DateTimeImmutable $month): null|string
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        return $player !== null && $this->monthRecapAvailability->canOpen($player, MonthRecapController::monthOf($month->format('Y-m')))
            ? $month->format('Y-m')
            : null;
    }

    public function isLeftInPeace(): bool
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        return $player !== null && $this->getMonthRecapCardAnswers->isLeftInPeace($player->playerId);
    }
}
