<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Attribute\NotInNativeApp;
use SpeedPuzzling\Web\Services\DateLocale;
use Symfony\Component\Security\Core\User\UserInterface;
use SpeedPuzzling\Web\Message\JoinReferralProgram;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetAffiliateSupporters;
use SpeedPuzzling\Web\Query\GetReferralClicks;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ChartColour;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\Chartjs\Builder\ChartBuilderInterface;
use Symfony\UX\Chartjs\Model\Chart;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
#[NotInNativeApp(exceptReferralProgramApps: true)]
final class AffiliateDashboardController extends AbstractController
{
    private const int CLICK_DAYS = 30;

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetAffiliateSupporters $getAffiliateSupporters,
        readonly private MessageBusInterface $messageBus,
        readonly private GetReferralClicks $getReferralClicks,
        readonly private ChartBuilderInterface $chartBuilder,
        readonly private ClockInterface $clock,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/referral-program',
            'en' => '/en/referral-program',
            'es' => '/es/referral-program',
            'ja' => '/ja/referral-program',
            'fr' => '/fr/referral-program',
            'de' => '/de/referral-program',
        ],
        name: 'affiliate_dashboard',
    )]
    public function __invoke(#[CurrentUser] UserInterface $user, Request $request): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            return $this->redirectToRoute('homepage');
        }

        // Handle join POST
        if ($request->isMethod('POST')) {
            $this->messageBus->dispatch(new JoinReferralProgram($profile->playerId));

            return $this->redirectToRoute('affiliate_dashboard');
        }

        return $this->render('affiliate_dashboard.html.twig', $this->clicks($profile, $request) + [
            'supporters' => $profile->referralProgramJoinedAt !== null
                ? $this->getAffiliateSupporters->byPlayerId($profile->playerId)
                : null,
            'referralUrl' => $profile->referralProgramJoinedAt !== null
                ? $this->generateUrl('homepage', ['_locale' => 'en', 'ref' => $profile->code], UrlGeneratorInterface::ABSOLUTE_URL)
                : null,
        ]);
    }

    /**
     * Link clicks (docs/features/referral-program.md, "Link clicks"): a bar per day of the last 30, or with `?day=`
     * a bar per hour of that day - both in the affiliate's own time zone (UTC while it is not known).
     *
     * @return array<string, mixed>
     */
    private function clicks(PlayerProfile $profile, Request $request): array
    {
        if ($profile->referralProgramJoinedAt === null || $profile->referralProgramSuspended) {
            return [];
        }

        $timezone = new DateTimeZone(TimezoneIdentifier::normalize($profile->timezone) ?? 'UTC');
        $today = $this->clock->now()->setTimezone($timezone)->setTime(0, 0);
        $firstDay = $today->modify('-' . (self::CLICK_DAYS - 1) . ' days');
        $locale = $request->getLocale();

        $day = null;
        $dayParam = $request->query->get('day');
        if (is_string($dayParam) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dayParam) === 1) {
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $dayParam, $timezone);
            if ($parsed !== false && $parsed->format('Y-m-d') === $dayParam && $parsed <= $today) {
                $day = $parsed;
            }
        }

        $chart = $this->chartBuilder->createChart(Chart::TYPE_BAR);
        $urls = [];

        if ($day === null) {
            $perDay = $this->getReferralClicks->perDay($profile->playerId, $timezone, $firstDay, $today);
            $formatter = new \IntlDateFormatter(DateLocale::of($locale), \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, $timezone, null, 'd MMM');
            $labels = [];

            foreach (array_keys($perDay) as $date) {
                $labels[] = (string) $formatter->format(new DateTimeImmutable($date, $timezone));
                $urls[] = $this->generateUrl('affiliate_dashboard', ['day' => $date]);
            }

            $values = array_values($perDay);
            $periodClicks = array_sum($values);
        } else {
            $perHour = $this->getReferralClicks->perHour($profile->playerId, $timezone, $day);
            $labels = array_map(static fn(int $hour): string => sprintf('%d:00', $hour), array_keys($perHour));
            $values = array_values($perHour);
            $periodClicks = array_sum($values);
        }

        $chart->setData([
            'labels' => $labels,
            'datasets' => [
                [
                    'data' => $values,
                    'backgroundColor' => ChartColour::OwnBars->value,
                    'hoverBackgroundColor' => ChartColour::Own->value,
                    'borderRadius' => 3,
                    'maxBarThickness' => 28,
                ],
            ],
        ]);
        $chart->setOptions([
            'maintainAspectRatio' => false,
            'scales' => [
                'x' => ['grid' => ['display' => false], 'ticks' => ['autoSkip' => true, 'maxRotation' => 0]],
                'y' => ['beginAtZero' => true, 'ticks' => ['precision' => 0]],
            ],
            'plugins' => ['legend' => ['display' => false]],
        ]);

        return [
            'clicksTotal' => $this->getReferralClicks->totalCount($profile->playerId),
            'clicksChart' => $chart,
            'clicksChartUrls' => $urls,
            'clicksPeriodTotal' => $periodClicks,
            'clicksDay' => $day,
            'clicksPreviousDay' => $day !== null && $day > $firstDay->modify('-1 year') ? $day->modify('-1 day')->format('Y-m-d') : null,
            'clicksNextDay' => $day !== null && $day < $today ? $day->modify('+1 day')->format('Y-m-d') : null,
            'clicksTimezone' => $timezone->getName(),
            'clicksDays' => self::CLICK_DAYS,
        ];
    }
}
