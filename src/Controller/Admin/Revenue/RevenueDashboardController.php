<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\Revenue;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\Revenue\GetRevenueDashboard;
use SpeedPuzzling\Web\Results\Revenue\MrrGrowth;
use SpeedPuzzling\Web\Results\Revenue\RevenueMonth;
use SpeedPuzzling\Web\Results\Revenue\RevenueSplit;
use SpeedPuzzling\Web\Results\Revenue\SubscriptionsOfSpan;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\Revenue\RevenueChartFactory;
use SpeedPuzzling\Web\Services\Revenue\StorePayments;
use SpeedPuzzling\Web\Services\StoreBilling\StoreSubscriptionsChartFactory;
use SpeedPuzzling\Web\Value\Revenue\RevenuePeriod;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The Revenue section's dashboard (docs/features/revenue.md "Dashboard"): the MRR and what changed it, the revenue of the
 * chosen span (`?period=`) and what it is made of, the months since the start, the days of one month (`?month=Y-m`, this
 * month by default). Reads our own ledger only; the numbers are cached under the ledger's version, so any new payment,
 * subscription change or store sync shows on the next load and nothing is ever stale.
 */
#[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
final class RevenueDashboardController extends AbstractController
{
    private const int MONTHS = 24;
    // Raise when the cached numbers change shape - a deploy must not read the old shape under the same data version
    private const int CACHE_SHAPE = 5;

    public function __construct(
        private readonly GetRevenueDashboard $getRevenueDashboard,
        private readonly RevenueChartFactory $chartFactory,
        private readonly CacheInterface $cache,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(path: '/admin/revenue', name: 'admin_revenue', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $now = $this->clock->now();
        $today = $now->setTimezone(new DateTimeZone('Europe/Prague'));
        $today = new DateTimeImmutable($today->format('Y-m-d'));
        $period = RevenuePeriod::tryFrom($request->query->getString('period')) ?? RevenuePeriod::Today;
        $month = self::month($request->query->getString('month'), $today);
        [$from, $to] = $period->days($today);

        $key = sprintf('revenue_dashboard_v%d_%s_%s_%s_%s', self::CACHE_SHAPE, $this->getRevenueDashboard->version(), $period->value, $month->format('Y-m'), $today->format('Y-m-d'));

        /** @var array{mrr: MrrGrowth, revenue: RevenueSplit, span: SubscriptionsOfSpan, days: array<string, array{web: int, ios: int, android: int, web_czk: int, ios_czk: int, android_czk: int, vouchers_czk: int}>, months: list<RevenueMonth>, payments: list<array<string, mixed>>, subscriptions: list<array<string, mixed>>} $numbers */
        $numbers = $this->cache->get($key, function (ItemInterface $item) use ($from, $to, $month, $today, $now): array {
            $item->expiresAfter(3600);

            return [
                'mrr' => $this->getRevenueDashboard->mrr($now),
                'revenue' => $this->getRevenueDashboard->revenue($from, $to),
                'span' => $this->getRevenueDashboard->subscriptions($from, $to),
                'days' => $this->getRevenueDashboard->days($month),
                'months' => $this->getRevenueDashboard->months($today->modify(sprintf('first day of -%d months', self::MONTHS - 1)), $now),
                'payments' => $this->getRevenueDashboard->latestPayments($from, $to),
                'subscriptions' => $this->getRevenueDashboard->newSubscriptions($from, $to, $now),
            ];
        });

        return $this->render('admin/revenue/dashboard.html.twig', [
            'period' => $period,
            'periods' => RevenuePeriod::cases(),
            'today' => $today,
            'from' => $from,
            'to' => $to,
            'month' => $month,
            'previous_month' => $month->modify('first day of last month'),
            'next_month' => $month < $today->modify('first day of this month') ? $month->modify('first day of next month') : null,
            'mrr' => $numbers['mrr'],
            'split' => $numbers['revenue'],
            'span' => $numbers['span'],
            'months' => array_reverse($numbers['months']),
            'payments' => $numbers['payments'],
            'subscriptions' => $numbers['subscriptions'],
            'store_whole_currencies' => StorePayments::WHOLE_CURRENCIES,
            'plan_colors' => ['monthly' => StoreSubscriptionsChartFactory::MONTHLY_COLOR, 'yearly' => StoreSubscriptionsChartFactory::YEARLY_COLOR],
            'new_chart' => $this->chartFactory->newPerDay($numbers['days']),
            'revenue_chart' => $this->chartFactory->revenuePerDay($numbers['days']),
            'mrr_chart' => $this->chartFactory->mrr($numbers['months']),
            'active_chart' => $this->chartFactory->activeSubscribers($numbers['months']),
            'growth_chart' => $this->chartFactory->growth($numbers['months']),
            'revenue_months_chart' => $this->chartFactory->revenuePerMonth($numbers['months']),
        ]);
    }

    private static function month(string $value, DateTimeImmutable $today): DateTimeImmutable
    {
        $thisMonth = $today->modify('first day of this month');

        if (preg_match('~^(\d{4})-(\d{2})$~', $value, $matches) !== 1 || (int) $matches[2] < 1 || (int) $matches[2] > 12) {
            return $thisMonth;
        }

        $month = new DateTimeImmutable(sprintf('%s-%s-01', $matches[1], $matches[2]));
        $first = (new DateTimeImmutable(RevenuePeriod::FIRST_DAY))->modify('first day of this month');

        return max($first, min($month, $thisMonth));
    }
}
