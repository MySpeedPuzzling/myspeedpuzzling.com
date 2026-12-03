<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\DeletedParticipantOnlineMedia;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMediaConsentWithdrawal;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The player withdrew their consent to the online competitions' evidence photos: the withdrawal is recorded on every
 * entry of the player - also those whose online round has not started yet (no photo so far; the phone's later uploads
 * are refused) and removed ones holding photos - and the photos deleted as DeleteParticipantOnlineMediaController does.
 * Answers `{playerId, consentRecorded: <entries recorded>, entries: [deletion counts per entry with an online entry],
 * complete}`. Idempotent. 404 unknown player.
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
        $withdrawal = $this->onlineMediaConsentWithdrawal->withdrawForPlayer($playerId);
        $complete = true;

        foreach ($withdrawal['entries'] as $deletion) {
            $complete = $complete && $deletion->isComplete();
        }

        return new JsonResponse([
            'playerId' => $playerId,
            'consentRecorded' => $withdrawal['consentRecorded'],
            'entries' => array_map(static fn (DeletedParticipantOnlineMedia $deletion): array => $deletion->toArray(), $withdrawal['entries']),
            'complete' => $complete,
        ]);
    }
}
