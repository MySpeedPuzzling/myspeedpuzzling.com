<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Exceptions\OnlineParticipantNotEntered;
use SpeedPuzzling\Web\Exceptions\OnlineRoundNotOnline;
use SpeedPuzzling\Web\Message\PrepareAdvanceRun;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceRunApi;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTeamCaptainClaim;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Show my code": the run and its 4 characters for the picture of the box (PrepareAdvanceRun) → the state
 */
final class ApiAdvancePrepareController extends AbstractController
{
    public function __construct(
        private readonly AdvanceRunApi $advanceRunApi,
        private readonly OnlineParticipantApi $api,
        private readonly OnlineTeamCaptainClaim $onlineTeamCaptainClaim,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    #[Route(path: '/api/compete/{token}/advance/{roundId}/prepare', name: 'compete_api_advance_prepare', methods: ['POST'])]
    public function __invoke(Request $request, string $token, string $roundId): JsonResponse
    {
        $access = $this->advanceRunApi->admit($request, $token, $roundId);

        if ($access instanceof JsonResponse) {
            return $access;
        }

        try {
            // A pair's/team's run is of the team's one entry, held by its captain (join-link.md §3.3)
            $this->onlineTeamCaptainClaim->claimFor($access->context, [$access->roundId]);
            $this->messageBus->dispatch(new PrepareAdvanceRun(Uuid::uuid7()->toString(), $access->competitionId, $access->roundId, $access->participant->id->toString()));
        } catch (OnlineAdvanceRefused $refused) {
            return $this->advanceRunApi->refused($access, $refused);
        } catch (OnlineParticipantNotEntered | OnlineRoundNotOnline) {
            return $this->api->error('unknown_round', JsonResponse::HTTP_NOT_FOUND);
        } catch (UniqueConstraintViolationException) {
            return $this->api->error('retry', JsonResponse::HTTP_SERVICE_UNAVAILABLE, ['Retry-After' => '1']);
        }

        return $this->advanceRunApi->state($access);
    }
}
