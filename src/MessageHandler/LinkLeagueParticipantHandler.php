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
use SpeedPuzzling\Web\Repository\LeagueEntrantLinkRepository;
use SpeedPuzzling\Web\Repository\LeagueEntrantRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRoundRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\League\LeagueLinkKind;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Link to …" (docs/features/leagues/README.md "Who is which team"): one `linked` per participant per league - a link
 * to another team is replaced, a refused pair becomes a link. The participant is only read.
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
        $participant = $this->competitionParticipantRepository->get($message->participantId);
        $competitionId = $participant->competition->id;
        $inLeague = false;

        foreach ($this->leagueWeekRoundRepository->ofLeague($league) as $weekRound) {
            if ($weekRound->round->competition->id->equals($competitionId)) {
                $inLeague = true;

                break;
            }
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
            } elseif ($link->kind === LeagueLinkKind::Linked) {
                // One team per participant - the link to another one goes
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
