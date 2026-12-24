<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineBroadcast;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Services\Broadcast\ProgramAccess;
use SpeedPuzzling\Web\Services\Broadcast\ProgramApi;
use SpeedPuzzling\Web\Services\Broadcast\ProgramKeys;
use SpeedPuzzling\Web\Services\Broadcast\ProgramState;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The program page's state (ProgramState, venue-parts.md §3 "As built: B"): read every 10 s and at a signal. `?page=` is
 * the page's own random id - it counts the page as connected for the director (ProgramKeys::beat()). No session, no
 * cookie (the stateless firewall); 404 for every link that does not open (ProgramAccess) - the page leaves the video then.
 */
final class OnlineProgramStateController extends AbstractController
{
    public function __construct(
        private readonly ProgramAccess $programAccess,
        private readonly ProgramApi $programApi,
        private readonly ProgramState $programState,
        private readonly ProgramKeys $programKeys,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(path: '/program/{token}/state', name: 'online_program_state', methods: ['GET'])]
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $refused = $this->programApi->refusal($token);

        if ($refused !== null) {
            return $refused;
        }

        $program = $this->programAccess->open($token, $request->query->getString('day'));

        if ($program === null) {
            return ProgramApi::notFound();
        }

        $this->programKeys->beat($program->competitionId(), $program->tokenHash, $request->query->getString('page'), RoundClock::milliseconds($this->clock->now()));

        return ProgramApi::private(OfficialResultsApi::json($this->programState->of($program)));
    }
}
