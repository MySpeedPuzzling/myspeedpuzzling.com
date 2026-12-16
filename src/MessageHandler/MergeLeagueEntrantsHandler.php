<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\LeagueEntrantNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\MergeLeagueEntrants;
use SpeedPuzzling\Web\Repository\LeagueEntrantLinkRepository;
use SpeedPuzzling\Web\Repository\LeagueEntrantRepository;
use SpeedPuzzling\Web\Repository\LeagueEntrantTicketRepository;
use SpeedPuzzling\Web\Repository\LeagueEntryLinkRepository;
use SpeedPuzzling\Web\Repository\LeaguePlannedPuzzleRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Services\Leagues\LeagueDivisionLinks;
use SpeedPuzzling\Web\Value\League\LeagueLinkKind;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One team into another (docs/features/leagues/README.md "Who is which team"): `from`'s links, entry overrides and
 * tickets move to `into` - where `into` has a link of the same person already, `into`'s own stays - and `from` is
 * deleted. Refused when `into` is removed, or when a moved link would give a person two teams in `into`'s division.
 */
#[AsMessageHandler]
readonly final class MergeLeagueEntrantsHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private LeagueEntrantRepository $leagueEntrantRepository,
        private LeagueEntrantLinkRepository $leagueEntrantLinkRepository,
        private LeagueEntryLinkRepository $leagueEntryLinkRepository,
        private LeagueEntrantTicketRepository $leagueEntrantTicketRepository,
        private LeaguePlannedPuzzleRepository $leaguePlannedPuzzleRepository,
        private LeagueDivisionLinks $divisionLinks,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws LeagueEntrantNotFound
     * @throws LeagueInputRefused the same team twice
     * @throws LeagueLinkRefused
     */
    public function __invoke(MergeLeagueEntrants $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $from = $this->leagueEntrantRepository->getOfLeague($league, $message->fromEntrantId);
        $into = $this->leagueEntrantRepository->getOfLeague($league, $message->intoEntrantId);

        if ($from->id->equals($into->id)) {
            throw new LeagueInputRefused('intoEntrantId', LeagueInputRefused::DUPLICATE);
        }

        if ($into->isRemoved()) {
            throw new LeagueLinkRefused(LeagueLinkRefused::TEAM_REMOVED);
        }

        $intoLinks = [];

        foreach ($this->leagueEntrantLinkRepository->ofEntrant($into) as $link) {
            $intoLinks[$link->participant->id->toString()] = $link;
        }

        $moved = [];
        $dropped = [];
        $added = [];
        $relinked = [];

        foreach ($this->leagueEntrantLinkRepository->ofEntrant($from) as $link) {
            $participantId = $link->participant->id->toString();
            $intoLink = $intoLinks[$participantId] ?? null;

            if ($intoLink !== null) {
                // Both teams know the person: a link wins over a refusal (the refusal row takes the link - one row per pair)
                if ($link->kind === LeagueLinkKind::Linked && $intoLink->kind === LeagueLinkKind::Refused) {
                    $relinked[] = [$intoLink, $link];
                    $added[] = [$participantId, $into->id->toString()];
                }

                $dropped[] = $link;

                continue;
            }

            $moved[] = $link;

            if ($link->kind === LeagueLinkKind::Linked) {
                $added[] = [$participantId, $into->id->toString()];
            }
        }

        $this->divisionLinks->assertOneTeamPerDivision($league, added: $added, gone: [$from->id->toString() => true]);

        foreach ($moved as $link) {
            $link->mergedInto($into);
        }

        foreach ($relinked as [$intoLink, $link]) {
            $intoLink->relink($link->substitute, $link->via, $link->createdAt, $link->createdByPlayer);
        }

        foreach ($dropped as $link) {
            $this->leagueEntrantLinkRepository->delete($link);
        }

        foreach ($this->leagueEntryLinkRepository->ofEntrant($from) as $entryLink) {
            $entryLink->mergedInto($into);
        }

        foreach ($this->leagueEntrantTicketRepository->ofEntrant($from) as $ticket) {
            $ticket->mergedInto($into);
        }

        // The puzzle plan: the nights the kept team has no puzzle for come along, the others go with the merged team
        $plannedNights = [];

        foreach ($this->leaguePlannedPuzzleRepository->ofEntrant($into) as $planned) {
            $plannedNights[$planned->round->id->toString()] = true;
        }

        foreach ($this->leaguePlannedPuzzleRepository->ofEntrant($from) as $planned) {
            if (isset($plannedNights[$planned->round->id->toString()])) {
                $this->leaguePlannedPuzzleRepository->delete($planned);
            } else {
                $planned->mergedInto($into);
            }
        }

        $this->leagueEntrantRepository->delete($from);
    }
}
