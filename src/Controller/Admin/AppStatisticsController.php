<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use DateTimeZone;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetAppStatistics;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\AppAnalytics\AppLaunch;
use SpeedPuzzling\Web\Services\AppAnalytics\AppStatisticsChartFactory;
use SpeedPuzzling\Web\Value\AppMetric;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The apps and the web side by side (docs/features/activity-analytics.md "The page"): `?days=` 30, 90 or 365, never from
 * before the launch day once there is one - the testers of the weeks before are no app users.
 */
#[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
final class AppStatisticsController extends AbstractController
{
    private const array PERIODS = [30, 90, 365];

    public function __construct(
        private readonly GetAppStatistics $getAppStatistics,
        private readonly AppStatisticsChartFactory $chartFactory,
        private readonly AppLaunch $appLaunch,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(path: '/admin/apps', name: 'admin_apps', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $days = $request->query->getInt('days', self::PERIODS[0]);

        if (!in_array($days, self::PERIODS, true)) {
            $days = self::PERIODS[0];
        }

        $to = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->setTime(0, 0);
        $from = $to->modify(sprintf('-%d days', $days - 1));
        $launchDay = $this->appLaunch->isPublic() ? $this->appLaunch->day() : null;

        if ($launchDay !== null && $launchDay > $from) {
            $from = $launchDay;
        }

        $newAppPlayers = $this->getAppStatistics->newAppPlayers($from, $to);
        $signUps = $this->getAppStatistics->signUps($from, $to);
        $active = $this->getAppStatistics->activeByDay($from, $to);

        $installs = $this->getAppStatistics->metricByDay(AppMetric::StoreInstalls, $from, $to);

        // What the stores say, app by app
        $store = [];

        foreach ([AppMetric::StoreInstalls, AppMetric::StoreRedownloads, AppMetric::StoreUninstalls, AppMetric::StorePageViews] as $metric) {
            foreach ($this->getAppStatistics->metric($metric, $from, $to) as $row) {
                $store[$metric->value][$row['device']] = $row['value'];
            }
        }

        return $this->render('admin/apps.html.twig', [
            'store' => $store,
            'store_installs_chart' => $this->chartFactory->byDevice($installs, $from, $to),
            'store_campaigns' => $this->getAppStatistics->metric(AppMetric::StoreCampaignInstalls, $from, $to),
            'store_rating' => $this->getAppStatistics->storeRating($to),
            'days' => $days,
            'periods' => self::PERIODS,
            'from' => $from,
            'to' => $to,
            'launch_day' => $launchDay,
            'new_app_players' => $newAppPlayers,
            'new_app_players_chart' => $this->chartFactory->newAppPlayers($newAppPlayers, $from, $to),
            'sign_ups' => $signUps,
            'sign_ups_chart' => $this->chartFactory->byDevice($signUps, $from, $to),
            'active_chart' => $this->chartFactory->active($active, $from, $to),
            'active_by_use' => $this->getAppStatistics->activeByUse($from, $to),
            'retention' => $this->getAppStatistics->retention($from, $to),
            'comparison' => $this->getAppStatistics->switchComparison($from, $to),
            'compared_days' => GetAppStatistics::COMPARED_DAYS,
            'results' => $this->getAppStatistics->resultsByDevice($from, $to),
            'membership_starts' => $this->getAppStatistics->membershipStarts($from, $to),
            'membership_ends' => $this->getAppStatistics->membershipEnds($from, $to),
            'membership_page' => $this->getAppStatistics->metric(AppMetric::MembershipPage, $from, $to),
            'guest_opens' => $this->getAppStatistics->metric(AppMetric::GuestOpen, $from, $to),
            'get_app_clicks' => $this->getAppStatistics->metric(AppMetric::GetAppClick, $from, $to),
            'push' => $this->getAppStatistics->push($from, $to),
        ]);
    }
}
