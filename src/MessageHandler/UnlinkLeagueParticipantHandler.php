<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\LeagueEntrantLink;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueEntrantNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\UnlinkLeagueParticipant;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\LeagueEntrantLinkRepository;
use SpeedPuzzling\Web\Repository\LeagueEntrantRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\League\LeagueLinkKind;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Not this team": an explicit link is removed; a derived one (same ticket, same MSP player - nothing written) gets a
 * `refused` link that vetoes it for this pair. Already refused = nothing to do. The participant is only read.
 */
#[AsMessageHandler]
readonly final class UnlinkLeagueParticipantHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private LeagueEntrantRepository $leagueEntrantRepository,
        private LeagueEntrantLinkRepository $leagueEntrantLinkRepository,
        private CompetitionParticipantRepository $competitionParticipantRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws LeagueEntrantNotFound
     * @throws CompetitionParticipantNotFound
     */
    public function __invoke(UnlinkLeagueParticipant $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $entrant = $this->leagueEntrantRepository->getOfLeague($league, $message->entrantId);
        $participant = $this->competitionParticipantRepository->get($message->participantId);

        foreach ($this->leagueEntrantLinkRepository->ofParticipant($league, $participant) as $link) {
            if ($link->entrant->id->equals($entrant->id)) {
                // "Not this team": a link becomes a refusal, so the same ticket or player never brings them back (§3.3)
                if ($link->kind === LeagueLinkKind::Linked) {
                    $link->refuse($message->via, $this->clock->now(), $message->actingPlayerId !== null ? $this->playerRepository->get($message->actingPlayerId) : null);
                }

                return;
            }
        }

        $this->leagueEntrantLinkRepository->save(new LeagueEntrantLink(
            id: Uuid::uuid7(),
            league: $league,
            entrant: $entrant,
            participant: $participant,
            kind: LeagueLinkKind::Refused,
            via: $message->via,
            createdAt: $this->clock->now(),
            createdByPlayer: $message->actingPlayerId !== null ? $this->playerRepository->get($message->actingPlayerId) : null,
        ));
    }
}
