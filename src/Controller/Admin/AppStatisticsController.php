<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use DateTimeZone;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetAppStatistics;
use SpeedPuzzling\Web\Results\AppPlatformSummary;
use SpeedPuzzling\Web\Results\AppRetention;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\AppAnalytics\AppLaunch;
use SpeedPuzzling\Web\Services\AppAnalytics\AppStatisticsChartFactory;
use SpeedPuzzling\Web\Value\AppMetric;
use SpeedPuzzling\Web\Value\AppUserType;
use SpeedPuzzling\Web\Value\Platform;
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
        $launchDay = $this->appLaunch->firstDay();

        if ($launchDay !== null && $launchDay > $from) {
            $from = $launchDay;
        }

        // Each app counts from its own launch day: before it, the app had only testers (Android went public days after iOS)
        $countedFrom = [];

        foreach ([Platform::Ios, Platform::Android] as $app) {
            $publicSince = $this->appLaunch->publicSince($app);
            $countedFrom[$app->value] = $publicSince === null ? null : max($from, $publicSince)->format('Y-m-d');
        }

        $newAppPlayers = array_values(array_filter(
            $this->getAppStatistics->newAppPlayers($from, $to),
            static fn (array $row): bool => $launchDay === null || (($countedFrom[$row['platform']] ?? null) !== null && $row['day'] >= $countedFrom[$row['platform']]),
        ));
        $signUps = $this->getAppStatistics->signUps($from, $to);
        $active = $this->getAppStatistics->activeByDay($from, $to);
        $installs = $this->getAppStatistics->metricByDay(AppMetric::StoreInstalls, $from, $to);
        $lastStoreDays = $this->getAppStatistics->lastStoreDays();
        $yesterday = $to->modify('-1 day');
        $activeYesterday = array_column($active, null, 'day')[$yesterday->format('Y-m-d')] ?? null;

        $apps = [];

        foreach ([Platform::Ios, Platform::Android] as $app) {
            $device = $app->value . '_app';
            $publicSince = $this->appLaunch->publicSince($app);
            $since = $publicSince === null ? null : max($from, $publicSince);
            $sinceDay = $since?->format('Y-m-d');
            $counted = static fn (string $day): bool => $sinceDay !== null && $day >= $sinceDay;

            $newPlayers = array_filter($newAppPlayers, static fn (array $row): bool => $row['platform'] === $app->value);
            $appInstalls = array_filter($installs, static fn (array $row): bool => $row['device'] === $device && $counted($row['day']));

            $apps[] = new AppPlatformSummary(
                platform: $app,
                publicSince: $publicSince,
                since: $since,
                users: $since === null ? 0 : $this->getAppStatistics->appUsers($app, $since, $to),
                usersYesterday: $since !== null && $yesterday >= $since ? ($activeYesterday[$device] ?? 0) : null,
                newPlayers: array_sum(array_column($newPlayers, 'players')),
                newAccounts: array_sum(array_column(array_filter($newPlayers, static fn (array $row): bool => $row['type'] === AppUserType::NewPlayer->value), 'players')),
                storeInstalls: $appInstalls === [] ? null : array_sum(array_column($appInstalls, 'players')),
                lastStoreDay: $lastStoreDays[$device] ?? null,
            );
        }

        // Who the new app players were, by app
        $newPlayersByType = [];

        foreach ($newAppPlayers as $row) {
            $newPlayersByType[$row['type']][$row['platform']] = ($newPlayersByType[$row['type']][$row['platform']] ?? 0) + $row['players'];
        }

        // What the stores say, app by app
        $store = [];

        foreach ([AppMetric::StoreInstalls, AppMetric::StoreRedownloads, AppMetric::StoreUninstalls, AppMetric::StorePageViews, AppMetric::StoreCampaignInstalls] as $metric) {
            foreach ($this->getAppStatistics->metric($metric, $from, $to) as $row) {
                $store[$metric->value][$row['device']] = ($store[$metric->value][$row['device']] ?? 0) + $row['value'];
            }
        }

        // Clicks on /get-app links: one row per source, a column per device
        $linkClicks = [];

        foreach ($this->getAppStatistics->metric(AppMetric::GetAppClick, $from, $to) as $row) {
            $linkClicks[$row['segment']][$row['device']] = ($linkClicks[$row['segment']][$row['device']] ?? 0) + $row['value'];
        }

        uasort($linkClicks, static fn (array $a, array $b): int => array_sum($b) <=> array_sum($a));

        $signUpsByDevice = [];

        foreach ($signUps as $row) {
            $signUpsByDevice[$row['device']] = ($signUpsByDevice[$row['device']] ?? 0) + $row['players'];
        }

        arsort($signUpsByDevice);

        $membershipPage = [];

        foreach ($this->getAppStatistics->metric(AppMetric::MembershipPage, $from, $to) as $row) {
            $membershipPage[$row['device']][$row['segment']] = $row['value'];
        }

        $guestOpens = [];

        foreach ($this->getAppStatistics->metric(AppMetric::GuestOpen, $from, $to) as $row) {
            $guestOpens[$row['device']] = ($guestOpens[$row['device']] ?? 0) + $row['value'];
        }

        // Retention of each app as a whole first, then by who the players were
        $retention = [];

        foreach ($this->getAppStatistics->retention($from, $to) as $row) {
            $total = $retention[$row->platform]['all'] ?? new AppRetention($row->platform, 'all', 0, []);
            $kept = $total->kept;

            foreach ($row->kept as $days => $value) {
                $kept[$days] = ['of' => ($kept[$days]['of'] ?? 0) + $value['of'], 'kept' => ($kept[$days]['kept'] ?? 0) + $value['kept']];
            }

            $retention[$row->platform]['all'] = new AppRetention($row->platform, 'all', $total->players + $row->players, $kept);
            $retention[$row->platform][$row->type] = $row;
        }

        return $this->render('admin/apps.html.twig', [
            'days' => $days,
            'periods' => self::PERIODS,
            'from' => $from,
            'to' => $to,
            'yesterday' => $yesterday,
            'launch_day' => $launchDay,
            'apps' => $apps,
            'device_labels' => AppStatisticsChartFactory::DEVICE_LABELS,
            'type_labels' => AppStatisticsChartFactory::TYPE_LABELS,
            'active_chart' => $this->chartFactory->active($active, $from, $to),
            'active_by_use' => $this->getAppStatistics->activeByUse($from, $to),
            'new_players_by_type' => $newPlayersByType,
            'store' => $store,
            'store_rating' => $this->getAppStatistics->storeRating($to),
            'link_clicks' => $linkClicks,
            'sign_ups' => $signUpsByDevice,
            'guest_opens' => $guestOpens,
            'membership_starts' => $this->getAppStatistics->membershipStarts($from, $to),
            'membership_ends' => $this->getAppStatistics->membershipEnds($from, $to),
            'membership_page' => $membershipPage,
            'retention' => $retention,
            'comparison' => $this->getAppStatistics->switchComparison($from, $to),
            'compared_days' => GetAppStatistics::COMPARED_DAYS,
            'results' => $this->getAppStatistics->resultsByDevice($from, $to),
            'push' => $this->getAppStatistics->push($from, $to),
        ]);
    }
}
