<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\GuestLinkRequest;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Message\CompensateXpForDeletedSolve;
use SpeedPuzzling\Web\Message\RecalculateBadgesForPlayer;
use SpeedPuzzling\Web\Query\GetGuestClaims;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Services\CustomFields\CustomValuesOfRemovedCopy;
use SpeedPuzzling\Web\Services\Gallery\GalleryEntriesOfRemovedCopy;
use SpeedPuzzling\Web\Value\GuestLinkAskedBy;
use SpeedPuzzling\Web\Value\SolvingTimeDeletedVia;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * One solve, one result (docs/features/pairs-and-teams/guest-claims.md): when a guest becomes the player, the solves
 * both of them saved - the member with the guest, the player as their own result - would be there twice. The member's
 * result stays (it names both), the player's own copy goes, like a duplicate the player removed themselves:
 * custom values and album entries move to the kept result, XP and achievements follow.
 *
 * Only a copy the player saw listed - when they claimed the guest, or on the page where they said yes - and only one that carries nothing of its own: no
 * comment, no photo, no event, nobody else registered in it, tracked by the player. Anything else stays - the player
 * decides about it on "Review your results" like about any other result.
 */
readonly final class GuestClaimDoubles
{
    public function __construct(
        private GetGuestClaims $getGuestClaims,
        private PuzzleSolvingTimeRepository $solvingTimeRepository,
        private CustomValuesOfRemovedCopy $customValuesOfRemovedCopy,
        private GalleryEntriesOfRemovedCopy $galleryEntriesOfRemovedCopy,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * Read before the guest becomes the player - afterwards both results are in one history and nothing tells them
     * apart. Only reads.
     *
     * @return list<array{copy: PuzzleSolvingTime, keptId: string}>
     */
    public function planFor(GuestLinkRequest $request): array
    {
        $player = $request->target;
        $planned = [];

        $doubles = $this->getGuestClaims->doubles(
            $request->requester->id->toString(),
            $request->guestKey,
            $player->id->toString(),
            // The player asked: only what they saw listed then. The player answers: what the page lists now
            $request->askedBy === GuestLinkAskedBy::Guest ? $request->requestedAt : null,
        );

        foreach ($doubles as $double) {
            if ($double->removable === false) {
                continue;
            }

            $copy = $this->solvingTimeRepository->findById(Uuid::fromString($double->ownTimeId));

            if ($copy === null || self::mayGo($copy, $player) === false) {
                continue;
            }

            $planned[] = ['copy' => $copy, 'keptId' => $double->keptTimeId];
        }

        return $planned;
    }

    /**
     * After the guest became the player. Each copy's XP is given back and its people's achievements re-checked, like
     * after any delete (DeletePuzzleSolvingTimeHandler). Returns how many copies went.
     *
     * @param list<array{copy: PuzzleSolvingTime, keptId: string}> $planned
     */
    public function remove(array $planned): int
    {
        $compensations = [];

        foreach ($planned as ['copy' => $copy, 'keptId' => $keptId]) {
            $kept = $this->solvingTimeRepository->findById(Uuid::fromString($keptId));

            // The kept result was rewritten by SQL - read again before anything is moved onto it
            if ($kept === null) {
                continue;
            }

            $this->solvingTimeRepository->reload($kept);

            $this->customValuesOfRemovedCopy->moveTo([$copy], $kept);
            $this->galleryEntriesOfRemovedCopy->moveTo([$copy], $kept);

            $compensations[] = new CompensateXpForDeletedSolve(
                $copy->id->toString(),
                $copy->puzzle->id->toString(),
                $copy->memberPlayerIds(),
            );

            $this->solvingTimeRepository->delete($copy, SolvingTimeDeletedVia::GuestLinkKeptPartnersResult);
        }

        $badgePlayerIds = [];

        foreach ($compensations as $compensation) {
            $this->messageBus->dispatch($compensation);

            foreach ($compensation->memberPlayerIds as $memberPlayerId) {
                $badgePlayerIds[$memberPlayerId] = true;
            }
        }

        foreach (array_keys($badgePlayerIds) as $badgePlayerId) {
            $this->messageBus->dispatch(new RecalculateBadgesForPlayer((string) $badgePlayerId));
        }

        return count($compensations);
    }

    private static function mayGo(PuzzleSolvingTime $copy, Player $player): bool
    {
        return $copy->canBeDeletedBy($player)
            && $copy->memberPlayerIds() === [$player->id->toString()]
            && $copy->competition === null
            && $copy->competitionRound === null
            && $copy->competitionSeries === null;
    }
}
