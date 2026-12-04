<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\Month;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Contracts\Translation\TranslatorInterface;

final class PlayerStatisticsController extends AbstractController
{
    /**
     * Earliest year that may be requested. Anything below this (e.g. ?year=783)
     * is rejected to avoid rendering bogus, expensive statistics pages.
     */
    private const int MINIMUM_YEAR = 2000;

    public function __construct(
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        readonly private TranslatorInterface $translator,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private ClockInterface $clock,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/statistiky-hrace/{playerId}',
            'en' => '/en/player-statistics/{playerId}',
            'es' => '/es/estadisticas-jugador/{playerId}',
            'ja' => '/ja/プレイヤー統計/{playerId}',
            'fr' => '/fr/statistiques-joueur/{playerId}',
            'de' => '/de/spieler-statistiken/{playerId}',
        ],
        name: 'player_statistics',
    )]
    public function __invoke(
        Request $request,
        string $playerId,
        #[CurrentUser] null|UserInterface $user,
    ): Response {
        try {
            $player = $this->getPlayerProfile->byId($playerId);
        } catch (PlayerNotFound) {
            $this->addFlash('primary', $this->translator->trans('flashes.player_not_found'));

            return $this->redirectToRoute('players');
        }

        $loggedPlayerProfile = $this->retrieveLoggedUserProfile->getProfile();

        if ($player->isPrivate && $loggedPlayerProfile?->playerId !== $player->playerId) {
            return $this->redirectToRoute('player_profile', ['playerId' => $player->playerId]);
        }

        $year = $this->intQueryParameter($request, 'year');
        $month = $this->intQueryParameter($request, 'month');
        $activeShowAll = $this->boolQueryParameter($request, 'show-all');

        // Our own period dropdown only ever links numbers and "1". A value that does not parse is
        // someone else's URL - in practice vulnerability scanners appending SQL/template injection
        // payloads (?show-all=1' AND 1=1..., ?year=${7*7}). getInt()/getBoolean() answered those with
        // a 400 logged as an uncaught error; send them to the canonical page like an out-of-range period.
        if ($year === null || $month === null || $activeShowAll === null) {
            return $this->redirectToRoute('player_statistics', ['playerId' => $playerId]);
        }

        $months = [];
        $years = [];
        $firstResultDate = $this->getPlayerSolvedPuzzles->getOldestResultDate($playerId);

        // A corrupt finished_at (e.g. year 0026 from a data-entry typo) would make the
        // month/year dropdowns span thousands of entries and the chart loops iterate
        // thousands of times. Clamp to MINIMUM_YEAR so bad data cannot blow up the page.
        $minimumDate = new DateTimeImmutable(sprintf('%04d-01-01', self::MINIMUM_YEAR));
        if ($firstResultDate !== null && $firstResultDate < $minimumDate) {
            $firstResultDate = $minimumDate;
        }

        if ($firstResultDate !== null) {
            $months = $this->getMonthsSinceDate($firstResultDate);
            $years = $this->getYearsSinceDate($firstResultDate);
        }

        // Guard against nonsensical year/month values (e.g. ?year=783). Each distinct
        // bogus value would otherwise render a unique, uncacheable page that runs the
        // full statistics computation (incl. the per-day chart loops), which can be
        // abused to spike server load. Out-of-range periods redirect to the canonical
        // URL before any of that work happens.
        if ($activeShowAll === false && ($year !== 0 || $month !== 0) && !$this->isPeriodValid($month, $year)) {
            return $this->redirectToRoute('player_statistics', ['playerId' => $playerId]);
        }

        // The page without a period opens on the current month. Early in a month that is empty for nearly everybody
        // ("nothing. Zero. Zilch."), so it opens on the month of the newest result instead (R4-14) - the month
        // picker shows which one. A month or year in the URL stays exactly what was asked for.
        if ($month === 0 && $year === 0 && $activeShowAll === false && $firstResultDate !== null) {
            $newestResultDate = $this->getPlayerSolvedPuzzles->getNewestResultDate($playerId);
            $currentMonthStart = $this->clock->now()->modify('first day of this month')->setTime(0, 0);

            if ($newestResultDate !== null && $newestResultDate < $currentMonthStart && $newestResultDate >= $firstResultDate) {
                $month = (int) $newestResultDate->format('m');
                $year = (int) $newestResultDate->format('Y');
            }
        }

        [$dateFrom, $dateTo] = $this->calculateDates($month, $year);

        if ($activeShowAll === true) {
            $dateFrom = $firstResultDate ?? $dateFrom;
        }

        $activeYear = $year > 0 ? $year : null;

        if ($month === 0 && $year === 0 && $activeShowAll === false) {
            $now = $this->clock->now();
            $month = (int) $now->format('m');
            $year = (int) $now->format('Y');
        }

        $activeMonth = new Month($month, $year);

        return $this->render('player_statistics.html.twig', [
            'player' => $player,
            'available_months' => $months,
            'available_years' => $years,
            'active_year' => $activeYear,
            'active_month' => $activeMonth,
            'active_show_all' => $activeShowAll,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
        ]);
    }

    /**
     * 0 when the parameter is missing or empty, null when it is present but not an integer.
     */
    private function intQueryParameter(Request $request, string $key): null|int
    {
        $value = $request->query->all()[$key] ?? '';

        if ($value === '') {
            return 0;
        }

        if (!is_string($value)) {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
    }

    /**
     * false when the parameter is missing, null when it is present but not a boolean.
     */
    private function boolQueryParameter(Request $request, string $key): null|bool
    {
        $value = $request->query->all()[$key] ?? '';

        if (!is_string($value)) {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
    }

    /**
     * @return array<Month>
     */
    private function getMonthsSinceDate(DateTimeImmutable $sinceDate): array
    {
        $currentDate = $this->clock->now()->modify('first day of this month');
        $months = [];

        $iteratorDate = $currentDate;

        while ($iteratorDate >= $sinceDate->modify('first day of this month')) {
            $months[] = new Month((int) $iteratorDate->format('m'), (int) $iteratorDate->format('Y'));
            $iteratorDate = $iteratorDate->modify('-1 month');
        }

        return $months;
    }

    /**
     * @return array<int>
     */
    private function getYearsSinceDate(DateTimeImmutable $sinceDate): array
    {
        $currentYear = (int) $this->clock->now()->format('Y');
        $sinceYear = (int) $sinceDate->format('Y');

        $years = [];

        for ($year = $currentYear; $year >= $sinceYear; $year--) {
            $years[] = $year;
        }

        return $years;
    }

    /**
     * Validates the requested period. The month is optional (0 = whole year);
     * when present it must be a real calendar month. The year must fall within
     * [MINIMUM_YEAR, current year]. This prevents arbitrary values from producing
     * unique, expensive page renders.
     */
    private function isPeriodValid(int $month, int $year): bool
    {
        if ($month < 0 || $month > 12) {
            return false;
        }

        $currentYear = (int) $this->clock->now()->format('Y');

        return $year >= self::MINIMUM_YEAR && $year <= $currentYear;
    }

    /**
     * @return array<DateTimeImmutable>
     */
    private function calculateDates(int $month, int $year): array
    {
        $currentDate = $this->clock->now();
        $currentYear = (int) $currentDate->format('Y');
        $currentMonth = (int) $currentDate->format('m');

        $isYearValid = $year >= self::MINIMUM_YEAR && $year <= $currentYear;
        $isMonthValid = $month >= 1 && $month <= 12;

        if ($isYearValid && $isMonthValid) {
            // Both year and month provided and valid
            $dateFrom = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
            $dateTo = $dateFrom->modify('last day of this month')->setTime(23, 59, 59);
        } elseif ($isYearValid) {
            // Only year provided and valid
            $dateFrom = new DateTimeImmutable(sprintf('%04d-01-01', $year));
            $dateTo = new DateTimeImmutable(sprintf('%04d-12-31 23:59:59', $year));
        } else {
            // Neither provided nor invalid, use current month and year
            $dateFrom = new DateTimeImmutable(sprintf('%04d-%02d-01', $currentYear, $currentMonth));
            $dateTo = $dateFrom->modify('last day of this month')->setTime(23, 59, 59);
        }

        return [$dateFrom, $dateTo];
    }
}
