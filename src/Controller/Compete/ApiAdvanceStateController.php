<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceRunApi;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The state of a solve recorded in advance (AdvanceRunState) - read fresh, for its own person only
 */
final class ApiAdvanceStateController extends AbstractController
{
    public function __construct(
        private readonly AdvanceRunApi $advanceRunApi,
    ) {
    }

    #[Route(path: '/api/compete/{token}/advance/{roundId}', name: 'compete_api_advance_state', methods: ['GET'])]
    public function __invoke(Request $request, string $token, string $roundId): JsonResponse
    {
        $access = $this->advanceRunApi->admit($request, $token, $roundId, withBody: false);

        return $access instanceof JsonResponse ? $access : $this->advanceRunApi->state($access);
    }
}
