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
use SpeedPuzzling\Web\Message\LinkLeagueParticipant;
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
 * "Link to …" (docs/features/leagues/README.md "Who is which team"): one `linked` per participant per league DIVISION -
 * a link to another team of the same division (no divisions = the league) is replaced, links to teams of other
 * divisions stay (a person may play for a team in each), a refused pair becomes a link. A removed team takes no new
 * link. The participant is only read. Divisions from the event (moving-divisions.md Part 1): one per participant per
 * LEAGUE - the link to any other team goes.
 */
#[AsMessageHandler]
readonly final class LinkLeagueParticipantHandler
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
     * @throws LeagueLinkRefused
     */
    public function __invoke(LinkLeagueParticipant $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $entrant = $this->leagueEntrantRepository->getOfLeague($league, $message->entrantId);

        if ($entrant->isRemoved()) {
            throw new LeagueLinkRefused(LeagueLinkRefused::TEAM_REMOVED);
        }

        $participant = $this->competitionParticipantRepository->get($message->participantId);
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

        $now = $this->clock->now();
        $by = $message->actingPlayerId !== null ? $this->playerRepository->get($message->actingPlayerId) : null;
        $own = null;

        foreach ($this->leagueEntrantLinkRepository->ofParticipant($league, $participant) as $link) {
            if ($link->entrant->id->equals($entrant->id)) {
                $own = $link;
            } elseif ($link->kind === LeagueLinkKind::Linked && $link->entrant->isRemoved() === false && ($league->divisionsFromEvent() || $link->entrant->division?->id->toString() === $entrant->division?->id->toString())) {
                // One team per participant per division (per league with divisions from the event) - the link to another
                // one goes
                $this->leagueEntrantLinkRepository->delete($link);
            }
        }

        if ($own !== null) {
            $own->relink($message->substitute, $message->via, $now, $by);

            return;
        }

        $this->leagueEntrantLinkRepository->save(new LeagueEntrantLink(
            id: Uuid::uuid7(),
            league: $league,
            entrant: $entrant,
            participant: $participant,
            kind: LeagueLinkKind::Linked,
            via: $message->via,
            createdAt: $now,
            substitute: $message->substitute,
            createdByPlayer: $by,
        ));
    }
}
