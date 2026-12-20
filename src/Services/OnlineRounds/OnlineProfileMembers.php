<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Value\OnlineEntryHolder;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * Whose profile an entry's official result goes to (docs/features/online-competitions/venue-parts.md §1 "As built: B"): for
 * AddOnlineResultToProfileHandler, which puts it there, and for the window after Done, where only that person decides about
 * the photo.
 */
readonly final class OnlineProfileMembers
{
    public function __construct(
        private CompetitionParticipantRoundRepository $participantRoundRepository,
    ) {
    }

    /**
     * The members of the entry, the one holding the online entry first (a pair's/team's captain), then by their row
     *
     * @return list<CompetitionParticipantRound>
     */
    public function of(CompetitionParticipantRound $memberRound): array
    {
        $team = OnlineEntryHolder::teamOf($memberRound);

        if ($team === null) {
            return $memberRound->round->category === RoundCategory::Solo && $memberRound->participant->isGoing() ? [$memberRound] : [];
        }

        $captainId = $team->onlineEntryRow()?->id->toString();
        $members = array_values(array_filter(
            $this->participantRoundRepository->findByTeam($team),
            static fn (CompetitionParticipantRound $member): bool => $member->participant->isGoing(),
        ));

        usort($members, static function (CompetitionParticipantRound $a, CompetitionParticipantRound $b) use ($captainId): int {
            $aFirst = $a->id->toString() === $captainId ? 0 : 1;
            $bFirst = $b->id->toString() === $captainId ? 0 : 1;

            return [$aFirst, $a->id->toString()] <=> [$bFirst, $b->id->toString()];
        });

        return $members;
    }

    /**
     * @param list<CompetitionParticipantRound> $members of()
     */
    public static function adderOf(array $members): null|CompetitionParticipantRound
    {
        foreach ($members as $member) {
            $participant = $member->participant;

            // Never answered (null) = on (Jan, 2026-12-18)
            if ($participant->onlineResultToProfile !== false && $participant->isProvenToBeThePlayers() && $participant->player?->userId !== null) {
                return $member;
            }
        }

        return null;
    }

    /**
     * Nothing is on a profile yet: is it this person's that the result goes to? The photo and "Show to others" are theirs
     * alone to decide - a teammate would show a photo on somebody else's profile.
     */
    public function goesTo(CompetitionParticipant $participant, CompetitionParticipantRound $memberRound): bool
    {
        return self::adderOf($this->of($memberRound))?->participant->id->equals($participant->id) === true;
    }
}
