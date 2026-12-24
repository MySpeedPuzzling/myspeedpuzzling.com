<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineBroadcast;

use SpeedPuzzling\Web\Services\Broadcast\ProgramAccess;
use SpeedPuzzling\Web\Services\Broadcast\ProgramApi;
use SpeedPuzzling\Web\Services\Broadcast\ProgramState;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The names the program page may draw (ProgramState::people() = OnlinePeople::forProgram()): a page without a viewer, so
 * a private player has the official results' name, nobody gets a card or a heart, and only whom the program may show
 * is in it (venue-parts.md §3 "As built: B"). Read by people.js like every page's `…/people`.
 */
final class OnlineProgramPeopleController extends AbstractController
{
    public function __construct(
        private readonly ProgramAccess $programAccess,
        private readonly ProgramApi $programApi,
        private readonly ProgramState $programState,
    ) {
    }

    #[Route(path: '/program/{token}/people', name: 'online_program_people', methods: ['GET'])]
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

        return ProgramApi::private(OfficialResultsApi::json($this->programState->people($program)));
    }
}
