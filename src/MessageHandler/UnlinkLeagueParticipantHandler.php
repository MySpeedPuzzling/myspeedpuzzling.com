<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\LeagueEntrantLink;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueEntrantNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\UnlinkLeagueParticipant;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\LeagueEntrantLinkRepository;
use SpeedPuzzling\Web\Repository\LeagueEntrantRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRoundRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\League\LeagueLinkKind;
use SpeedPuzzling\Web\Services\Leagues\LeagueRoundRights;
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
        private LeagueWeekRoundRepository $leagueWeekRoundRepository,
        private CompetitionParticipantRepository $competitionParticipantRepository,
        private CompetitionParticipantRoundRepository $competitionParticipantRoundRepository,
        private LeagueRoundRights $leagueRoundRights,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws LeagueEntrantNotFound
     * @throws CompetitionParticipantNotFound
     * @throws LeagueLinkRefused NOT_IN_LEAGUE - a participant of an event the league does not hold (no row about it)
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

        // A new refusal only for a participant of an event the league holds - as LinkLeagueParticipant: never a row (and
        // so a name on the teams page) about another organiser's participant
        $competitionId = $participant->competition->id;
        $inLeague = false;
        $roundIds = [];

        foreach ($this->leagueWeekRoundRepository->ofLeague($league) as $weekRound) {
            $roundIds[] = $weekRound->round->id->toString();
            $inLeague = $inLeague || $weekRound->round->competition->id->equals($competitionId);
        }

        // A league's manager works with who plays the league's nights - the rest of the event's list is its organisers'
        if ($inLeague && $this->leagueRoundRights->isOnlyManagerFor($message->actingPlayerId, $league, $competitionId->toString())) {
            $inLeague = $this->competitionParticipantRoundRepository->findOfParticipantInRounds($participant->id->toString(), $roundIds) !== [];
        }

        if ($inLeague === false) {
            throw new LeagueLinkRefused(LeagueLinkRefused::NOT_IN_LEAGUE);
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
