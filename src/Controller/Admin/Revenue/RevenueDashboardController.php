<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\Revenue;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\Revenue\RevenueChartFactory;
use SpeedPuzzling\Web\Services\Revenue\RevenueNumbers;
use SpeedPuzzling\Web\Services\Revenue\StorePayments;
use SpeedPuzzling\Web\Services\StoreBilling\StoreSubscriptionsChartFactory;
use SpeedPuzzling\Web\Value\Revenue\RevenuePeriod;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The Revenue section's dashboard (docs/features/revenue.md "Dashboard"): the MRR and what changed it, the revenue of the
 * chosen span (`?period=`) and what it is made of, the months since the start, the days of one month (`?month=Y-m`, this
 * month by default). Reads our own ledger only; `RevenueNumbers` keeps the numbers until the ledger changes.
 */
#[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
final class RevenueDashboardController extends AbstractController
{
    public function __construct(
        private readonly RevenueNumbers $revenueNumbers,
        private readonly RevenueChartFactory $chartFactory,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(path: '/admin/revenue', name: 'admin_revenue', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $today = new DateTimeImmutable($this->clock->now()->setTimezone(new DateTimeZone('Europe/Prague'))->format('Y-m-d'));
        $period = RevenuePeriod::tryFrom($request->query->getString('period')) ?? RevenuePeriod::Today;
        $month = self::month($request->query->getString('month'), $today);
        [$from, $to] = $period->days($today);
        [$now, $ofPeriod] = $this->revenueNumbers->of($period, $month, $today);

        return $this->render('admin/revenue/dashboard.html.twig', [
            'period' => $period,
            'periods' => RevenuePeriod::cases(),
            'today' => $today,
            'from' => $from,
            'to' => $to,
            'month' => $month,
            'previous_month' => $month->modify('first day of last month'),
            'next_month' => $month < $today->modify('first day of this month') ? $month->modify('first day of next month') : null,
            'mrr' => $now->mrr,
            'split' => $ofPeriod->revenue,
            'span' => $ofPeriod->subscriptions,
            'months' => array_reverse($now->months),
            'payments' => $ofPeriod->latestPayments,
            'subscriptions' => $ofPeriod->newSubscriptions,
            'store_whole_currencies' => StorePayments::WHOLE_CURRENCIES,
            'plan_colors' => ['monthly' => StoreSubscriptionsChartFactory::MONTHLY_COLOR, 'yearly' => StoreSubscriptionsChartFactory::YEARLY_COLOR],
            'new_chart' => $this->chartFactory->newPerDay($ofPeriod->days),
            'revenue_chart' => $this->chartFactory->revenuePerDay($ofPeriod->days),
            'mrr_chart' => $this->chartFactory->mrr($now->months),
            'active_chart' => $this->chartFactory->activeSubscribers($now->months),
            'growth_chart' => $this->chartFactory->growth($now->months),
            'revenue_months_chart' => $this->chartFactory->revenuePerMonth($now->months),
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
