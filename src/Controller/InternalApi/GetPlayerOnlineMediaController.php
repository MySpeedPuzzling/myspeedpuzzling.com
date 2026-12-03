<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\ParticipantOnlineMedia;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMediaConsentWithdrawal;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Every competition entry of a player that had an online entry - removed ones too - with what is stored of its evidence
 * (GetParticipantOnlineMediaController per entry): the read before `DELETE` withdraws the consent for all of them.
 * Only entries linked to the player's account: one entered by name or through a personal link only is found by its
 * participant id (the competition's `online-links`). 404 unknown player (a deleted account has no entries left).
 */
final class GetPlayerOnlineMediaController extends AbstractController
{
    public function __construct(
        private readonly PlayerRepository $playerRepository,
        private readonly OnlineMediaConsentWithdrawal $onlineMediaConsentWithdrawal,
    ) {
    }

    #[Route(
        path: '/internal-api/players/{playerId}/online-media',
        requirements: ['playerId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(string $playerId): JsonResponse
    {
        $playerId = $this->playerRepository->get($playerId)->id->toString();

        $response = new JsonResponse([
            'playerId' => $playerId,
            'entries' => array_map(
                static fn (ParticipantOnlineMedia $entry): array => $entry->toArray(),
                $this->onlineMediaConsentWithdrawal->entriesOfPlayer($playerId),
            ),
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
