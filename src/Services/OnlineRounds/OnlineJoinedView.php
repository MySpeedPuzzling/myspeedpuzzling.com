<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Results\OnlineJoinedPartner;
use SpeedPuzzling\Web\Results\OnlineJoinedState;
use SpeedPuzzling\Web\Services\NameTagQrCode;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceCards;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * What the join page shows the participant it knows (docs/features/online-competitions/join-link.md §3.4 "After
 * joining"): the rounds they are entered in, and for one of them their personal link (+ QR), their partners' claim links
 * and the requests sent to picked co-puzzlers. Only ever for the participant themselves - the caller decided that from
 * the browser's join cookie or the signed-in player.
 */
readonly final class OnlineJoinedView
{
    public function __construct(
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private NameTagQrCode $qrCode,
        private UrlGeneratorInterface $urlGenerator,
        private AdvanceCards $advanceCards,
    ) {
    }

    /**
     * @return list<string> the ids of the rounds the participant is entered in, by start
     */
    public function roundIdsOf(CompetitionParticipant $participant): array
    {
        return array_map(
            static fn ($entry): string => $entry->round->id->toString(),
            $this->participantRoundRepository->ofParticipant($participant->id->toString()),
        );
    }

    public function of(CompetitionParticipant $participant, string $roundId): OnlineJoinedState
    {
        $entry = $this->participantRoundRepository->findOfParticipantInRound($participant->id->toString(), $roundId);
        assert($entry !== null);

        $token = $participant->isGoing() ? $participant->onlineToken : null;
        $competeUrl = $token !== null ? $this->urlGenerator->generate('compete_link', ['token' => $token], UrlGeneratorInterface::ABSOLUTE_URL) : null;
        $partners = [];

        if ($entry->team !== null) {
            foreach ($this->participantRoundRepository->findByTeam($entry->team) as $memberEntry) {
                $member = $memberEntry->participant;

                if ($member->id->equals($participant->id) || $member->isDeleted()) {
                    continue;
                }

                $partners[] = match (true) {
                    $member->player !== null => new OnlineJoinedPartner($member->name, OnlineJoinedPartner::LINKED),
                    $member->claimToken !== null => new OnlineJoinedPartner($member->name, OnlineJoinedPartner::CLAIM, $this->qrCode->claimUrl($member->claimToken)),
                    default => new OnlineJoinedPartner($member->name, OnlineJoinedPartner::REQUEST),
                };
            }
        }

        $offline = $token === null ? null : array_find($this->advanceCards->of($participant, $token), static fn (array $card): bool => $card['round'] === $roundId);

        return new OnlineJoinedState(
            name: $participant->name,
            round: $entry->round,
            competeUrl: $competeUrl,
            qrSvg: $competeUrl !== null ? $this->qrCode->svg($competeUrl) : null,
            waitlisted: $participant->isGoing() === false,
            emailGiven: $participant->email !== null,
            teamName: $entry->team?->name,
            partners: $partners,
            offlineUntil: $offline !== null && $offline['status'] === 'open' ? $offline['until'] : null,
            isOfflineOver: $offline !== null && $offline['status'] === 'over',
        );
    }
}
