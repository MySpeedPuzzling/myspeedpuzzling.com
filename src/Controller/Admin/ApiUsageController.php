<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetAdminApiUsage;
use SpeedPuzzling\Web\Results\AdminApiUsageUserRow;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\ApiUsage\ApiUsageChartFactory;
use SpeedPuzzling\Web\Value\ApiUsageWindow;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Who uses the public API and how much (docs/features/api/usage-statistics.md): the last
 * `?days=` 7, 30 (default) or 90 UTC days, one row per app or personal access token.
 */
#[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
final class ApiUsageController extends AbstractController
{
    public function __construct(
        private readonly GetAdminApiUsage $getAdminApiUsage,
        private readonly ApiUsageChartFactory $chartFactory,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(path: '/admin/api-usage', name: 'admin_api_usage', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $window = ApiUsageWindow::fromUserInput($request->query->get('days'), $this->clock->now());
        $summary = $this->getAdminApiUsage->summary($window);
        $users = $this->getAdminApiUsage->users($window);

        $labels = [];

        foreach ($users as $user) {
            $labels[$user->key] = self::label($user);
        }

        return $this->render('admin/api_usage.html.twig', [
            'window' => $window,
            'choices' => ApiUsageWindow::CHOICES,
            'summary' => $summary,
            'users' => $users,
            'labels' => $labels,
            'endpoints' => $this->getAdminApiUsage->endpoints($window),
            'chart' => $summary->requests > 0
                ? $this->chartFactory->byGroupForDays($window->dayList(), $this->getAdminApiUsage->daily($window), $labels, 'Everybody else')
                : null,
        ]);
    }

    private static function label(AdminApiUsageUserRow $user): string
    {
        if ($user->isApp) {
            return $user->name ?? (string) $user->clientIdentifier;
        }

        $owner = PlayerDisplayName::orNull($user->ownerName, $user->ownerCode);

        return sprintf('%s · %s', $user->name ?? 'Deleted token', $owner ?? '?');
    }
}
