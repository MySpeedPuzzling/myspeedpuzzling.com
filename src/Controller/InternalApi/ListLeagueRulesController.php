<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Services\InternalApi\LeagueRulesInput;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The league rule families with every registered strategy and its params (J20; docs/features/internal-api.md
 * "Leagues") - key, English name and help, and each param's type, default and bounds (`paramsSchema()`), so a client
 * builds its own form. A strategy added later is listed here with no change.
 */
final class ListLeagueRulesController extends AbstractController
{
    public function __construct(
        private readonly LeagueRulesInput $rulesInput,
    ) {
    }

    #[Route(path: '/internal-api/league-rules', methods: ['GET'])]
    public function __invoke(): JsonResponse
    {
        return new JsonResponse(['families' => $this->rulesInput->strategies()]);
    }
}
