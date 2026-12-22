<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Exceptions\OnlineLinkNotFound;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The live results of the link's round (docs/features/online-competitions/venue-parts.md §2 "Live results: what
 * counts", OnlineBoard) - `{serverNowMs, roundId, asOfMs, status, review, counts, rows: [{ids, state, place, seconds,
 * pieces}]}`. The personal link is the access right (OnlineParticipantApi, its limits); the answer is the same for
 * everybody in the round and holds **participant ids only**: the page names them through `people` (OnlinePeople), which
 * leaves out whom its viewer blocked and masks a private player - assets/online/board_panel.js draws no row it cannot
 * name, and the places around it keep their numbers.
 *
 * Postgres is not asked for the link: the round comes from OnlineAccessLight's cache, the board from OnlineBoard's
 * (2 s, two statements when cold). `{rows: [], …}` with `roundId: null` when the link has no round now.
 * The page reads it on the `online.board` signal (spread over 2 s, at most once per 3 s) and every 20 s without a live
 * stream, only while the board is on the screen and its switch is on.
 */
final class ApiBoardController extends AbstractController
{
    public function __construct(
        private readonly OnlineParticipantApi $api,
        private readonly OnlineAccessLight $onlineAccessLight,
        private readonly OnlineBoard $onlineBoard,
    ) {
    }

    #[Route(path: '/api/compete/{token}/board', name: 'compete_api_board', methods: ['GET'])]
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $refusal = $this->api->admit($request, $token);

        if ($refusal !== null) {
            return $refusal;
        }

        try {
            $access = $this->onlineAccessLight->forToken($token);
        } catch (OnlineLinkNotFound) {
            return $this->api->error('unknown_link', JsonResponse::HTTP_NOT_FOUND);
        }

        $board = $access->roundId === null ? null : $this->onlineBoard->of($access->roundId);

        return $this->api->json($board !== null ? OnlineBoard::forPages($board) : [
            'roundId' => null,
            'asOfMs' => $this->api->nowMs(),
            'status' => null,
            'review' => false,
            'counts' => ['total' => 0, 'ready' => 0, 'finished' => 0, 'unfinished' => 0, 'puzzling' => 0],
            'unit' => OnlineBoard::UNIT_PEOPLE,
            'rows' => [],
            'didNotStart' => [],
        ]);
    }
}
