<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Query\GetLoungeMessages;
use SpeedPuzzling\Web\Query\GetOnlinePeople;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Services\Lounge\LoungeTables;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The lounge's chat for the holder of a personal link (venue-parts.md §4 "Chat") - `GET
 * /api/compete/{token}/lounge?after=<seq>` → `{messages: [{id, from, host, text, atMs, seq}], more, deleted, last}`
 * (GetLoungeMessages): personal - the writers the link's player blocked are left out; names come from `people`.
 * `{messages: [], …}` without an online round. Read on the data-free `online.lounge` signal, paced like the board.
 * **Only for whom may be in the lounge now** (LoungeAccess::refusal(), the same rule as writing): closed, taken out or
 * still solving reads nothing (`{messages: [], …, refused}`) - a solver never reads the finishers' talk about the
 * puzzle.
 */
final class ApiLoungeController extends AbstractController
{
    public function __construct(
        private readonly OnlineParticipantApi $api,
        private readonly LoungeAccess $loungeAccess,
        private readonly GetLoungeMessages $getLoungeMessages,
        private readonly GetOnlinePeople $getOnlinePeople,
        private readonly LoungeTables $loungeTables,
    ) {
    }

    #[Route(path: '/api/compete/{token}/lounge', name: 'compete_api_lounge', methods: ['GET'])]
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $refusal = $this->api->admit($request, $token);

        if ($refusal !== null) {
            return $refusal;
        }

        $access = $this->api->access($token);

        if ($access instanceof JsonResponse) {
            return $access;
        }

        $day = $this->loungeAccess->dayOf($access);

        if ($day === null) {
            return $this->api->json(['messages' => [], 'more' => false, 'deleted' => [], 'last' => 0]);
        }

        $refused = $this->loungeAccess->refusal($access, $day);

        if ($refused !== null) {
            return $this->api->json(['messages' => [], 'more' => false, 'deleted' => [], 'last' => 0, 'refused' => $refused]);
        }

        $player = $access->participant->player?->id->toString();
        $relations = $player === null ? null : $this->getOnlinePeople->relationsOf($player);
        $blocked = $relations['blocked'] ?? [];
        $after = $request->query->getString('after');
        // A table's chat (F3): `?table=` of the table they sit at now - nothing for anybody else (a knock, a closed table)
        $tableId = strtolower($request->query->getString('table'));
        $scope = $day->scope;
        $since = null;

        if ($tableId !== '') {
            // Only what was written since they sat down, like walking up to a table in a room (Jan's decision, F3) - not
            // the lines before, nor those of people who left before them
            $since = $this->loungeTables->seatedSince($day, $tableId, $access->participant->id->toString());

            if ($since === null) {
                return $this->api->json(['messages' => [], 'more' => false, 'deleted' => [], 'last' => 0, 'refused' => 'not_at_table']);
            }

            $scope = LiveVideoScope::table($tableId)->value;
            // At a table a block counts both ways (F3): no line of somebody who blocked them either - the two never sit
            // together (JoinOnlineTableHandler); this holds when a block was made while both sat there
            $blocked = array_values(array_unique([...$blocked, ...($relations['blockers'] ?? [])]));
        }

        return $this->api->json($this->getLoungeMessages->forViewer(
            $scope,
            $blocked,
            ctype_digit($after) ? (int) $after : null,
            $since,
        ));
    }
}
