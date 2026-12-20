<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Message\AnswerTableKnock;
use SpeedPuzzling\Web\Message\JoinOnlineTable;
use SpeedPuzzling\Web\Message\LeaveOnlineTable;
use SpeedPuzzling\Web\Message\OpenOnlineTable;
use SpeedPuzzling\Web\Results\JoinedOnlineTable;
use SpeedPuzzling\Web\Services\Lounge\LoungeParticipantApi;
use SpeedPuzzling\Web\Services\Lounge\LoungeRemoval;
use SpeedPuzzling\Web\Services\Lounge\LoungeSignal;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The person's tables in the lounge (venue-parts.md §4 "Tables", "As built: F3") - `POST /api/compete/{token}/lounge/table`:
 * - `{action: "open", tableId, name, knock}` → "Open a table" (they sit at it);
 * - `{action: "join", tableId}` → they sit, or knock at a "Knock first" table: `{done: true, status: sitting|knocking}`;
 * - `{action: "answer", tableId, knockerId, letIn}` → somebody sitting there answers a knock;
 * - `{action: "leave"}` → off their table (or their knock back) - never refused.
 * Refusals answer 200 `{done: false, refused}` (LoungeParticipantApi): `still_solving`, `closed`, `taken_out`, `table_gone`,
 * `table_full`, `too_many_tables`, `round_soon`, `empty`, `too_long`, `not_at_table`, `knock_gone`, `taken`. **The server
 * decides**; every change signals `online.venue` after the commit, and whoever left a table is taken out of its video
 * room then (an old key would be a silent way back in).
 */
final class ApiLoungeTableController extends AbstractController
{
    public function __construct(
        private readonly LoungeParticipantApi $lounge,
        private readonly LoungeSignal $signal,
        private readonly LoungeRemoval $loungeRemoval,
    ) {
    }

    #[Route(path: '/api/compete/{token}/lounge/table', name: 'compete_api_lounge_table', methods: ['POST'])]
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $write = $this->lounge->write($request, $token);

        if ($write instanceof JsonResponse) {
            return $write;
        }

        [$access, $day, $body] = $write;
        $action = $body['action'] ?? null;
        $tableId = is_string($body['tableId'] ?? null) ? $body['tableId'] : '';
        $competitionId = $access->competition->id->toString();
        $participantId = $access->participant->id->toString();
        $round = $access->round;
        assert($round !== null); // a lounge day comes from the link's round
        $roundId = $round->id->toString();

        $answer = match ($action) {
            'open' => is_string($body['name'] ?? null)
                ? $this->lounge->dispatch(new OpenOnlineTable(
                    tableId: $tableId,
                    competitionId: $competitionId,
                    scope: $day->scope,
                    roundId: $roundId,
                    participantId: $participantId,
                    name: $body['name'],
                    knockFirst: ($body['knock'] ?? false) === true,
                ))
                : null,
            'join' => $this->lounge->dispatch(new JoinOnlineTable($competitionId, $day->scope, $roundId, $participantId, $tableId)),
            'answer' => is_string($body['knockerId'] ?? null)
                ? $this->lounge->dispatch(new AnswerTableKnock(
                    competitionId: $competitionId,
                    scope: $day->scope,
                    roundId: $roundId,
                    participantId: $participantId,
                    tableId: $tableId,
                    knockerId: $body['knockerId'],
                    letIn: ($body['letIn'] ?? false) === true,
                ))
                : null,
            'leave' => $this->lounge->dispatch(new LeaveOnlineTable($competitionId, $day->scope, $participantId)),
            default => null,
        };

        if ($answer === null) {
            return $this->lounge->error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($answer instanceof JsonResponse) {
            return $answer;
        }

        $left = match (true) {
            $answer instanceof JoinedOnlineTable => $answer->left,
            is_array($answer) => array_values(array_filter($answer, is_string(...))),
            default => [],
        };

        // A Leave of somebody at no table changed nothing: 150 pages are not asked to read for it
        if ($action !== 'leave' || $left !== []) {
            $this->signal->venueChanged($day);
        }

        if ($left !== []) {
            $this->loungeRemoval->fromTables($competitionId, array_fill_keys($left, [$participantId]));
        }

        return $this->lounge->json(match (true) {
            $answer instanceof JoinedOnlineTable => ['done' => true, 'status' => $answer->status->value],
            $action === 'answer' => ['done' => true, 'letIn' => $answer === true],
            $action === 'open' => ['done' => true, 'status' => 'sitting', 'tableId' => strtolower($tableId)],
            default => ['done' => true, 'status' => null],
        });
    }
}
