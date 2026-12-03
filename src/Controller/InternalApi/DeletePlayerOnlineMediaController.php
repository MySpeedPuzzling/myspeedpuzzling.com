<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMediaConsentWithdrawal;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The player withdrew their consent to the online competitions' evidence photos for every entry
 * (GetPlayerOnlineMediaController lists them): each is recorded and its photos deleted as
 * DeleteParticipantOnlineMediaController does. Answers `{playerId, entries: [deletion counts per entry], complete}`.
 * Idempotent. 404 unknown player.
 */
final class DeletePlayerOnlineMediaController extends AbstractController
{
    public function __construct(
        private readonly PlayerRepository $playerRepository,
        private readonly OnlineMediaConsentWithdrawal $onlineMediaConsentWithdrawal,
    ) {
    }

    #[Route(
        path: '/internal-api/players/{playerId}/online-media',
        requirements: ['playerId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['DELETE'],
    )]
    public function __invoke(string $playerId): JsonResponse
    {
        $playerId = $this->playerRepository->get($playerId)->id->toString();
        $entries = [];
        $complete = true;

        foreach ($this->onlineMediaConsentWithdrawal->entriesOfPlayer($playerId) as $entry) {
            $deletion = $this->onlineMediaConsentWithdrawal->withdraw($entry->participantId);
            $complete = $complete && $deletion->isComplete();
            $entries[] = $deletion->toArray();
        }

        return new JsonResponse(['playerId' => $playerId, 'entries' => $entries, 'complete' => $complete]);
    }
}
