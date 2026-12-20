<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineAdvancePermission;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRequest;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Message\AskToSolveInAdvance;
use SpeedPuzzling\Web\Query\GetCompetitionParticipants;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineAdvancePermissionRepository;
use SpeedPuzzling\Web\Repository\OnlineAdvanceRequestRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceRecordingNotifications;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceSolving;
use SpeedPuzzling\Web\Value\OnlineAdvanceAccess;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class AskToSolveInAdvanceHandler
{
    // Nobody looks through more names than this; a page somebody floods says the same as ever
    public const int MAX_PENDING = 300;

    public function __construct(
        private OnlineRoundRepository $onlineRoundRepository,
        private OnlineAdvanceRequestRepository $requestRepository,
        private OnlineAdvancePermissionRepository $permissionRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private GetCompetitionParticipants $getCompetitionParticipants,
        private PlayerRepository $playerRepository,
        private AdvanceRecordingNotifications $notifications,
        private AdvanceSolving $advanceSolving,
        private LoggerInterface $logger,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return null|string the personal link's token of a signed-in player who may go on at once - null: a host decides
     *
     * @throws OnlineAdvanceRefused
     */
    public function __invoke(AskToSolveInAdvance $message): null|string
    {
        $onlineRound = $this->onlineRoundRepository->ofRound($message->roundId);

        if ($onlineRound === null || $onlineRound->advanceAccess !== OnlineAdvanceAccess::Link) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::NOT_ALLOWED);
        }

        // Nothing can be solved, so nothing is kept - neither a name nor a permission (venue.md §7)
        if ($this->advanceSolving->isRecordingPossible($onlineRound) === false) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::NO_RECORDING);
        }

        $round = $onlineRound->round;
        $roundId = $round->id->toString();
        $now = $this->clock->now();
        $player = $message->playerId === null ? null : $this->playerRepository->get($message->playerId);

        if ($player !== null) {
            foreach ($this->getCompetitionParticipants->getPlayerConnections($round->competition->id->toString(), $player->id->toString()) as $participantId) {
                $participant = $this->participantRoundRepository->findOfParticipantInRound($participantId, $roundId)?->participant;

                if ($participant === null || $participant->onlineToken === null || $participant->isConnectedTo($player) === false || $participant->isProvenToBeThePlayers() === false) {
                    continue;
                }

                if ($this->permissionRepository->find($roundId, $participantId) === null) {
                    $this->permissionRepository->save(new OnlineAdvancePermission(Uuid::uuid7(), $round, $participant, null, $now, throughLink: true));
                }

                return $participant->onlineToken;
            }
        }

        if ($this->requestRepository->findByWaitToken($message->waitToken) !== null) {
            return null;
        }

        $name = trim((string) preg_replace('/\s+/u', ' ', $message->typedName ?? ''));

        if ($name === '' && $player !== null) {
            $name = PlayerDisplayName::of($player->name, $player->code);
        }

        if ($name === '' || mb_strlen($name) > OnlineAdvanceRequest::NAME_MAX_LENGTH) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::NOT_ALLOWED);
        }

        if (count($this->requestRepository->pendingOfRound($roundId)) >= self::MAX_PENDING) {
            $this->logger->warning('The private address for solving in advance is flooded - further names are not kept', ['round_id' => $roundId]);

            return null;
        }

        $this->requestRepository->save(new OnlineAdvanceRequest(
            id: Uuid::fromString($message->requestId),
            round: $round,
            typedName: $name,
            player: $player,
            waitToken: $message->waitToken,
            createdAt: $now,
        ));
        $this->notifications->asked($round, $player?->id->toString(), $now);

        return null;
    }
}
