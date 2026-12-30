<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\OfficialEntryProfileState;
use SpeedPuzzling\Web\Value\OfficialTimeChoice;

/**
 * One official result of the signed-in player and what it offers them (OfficialEntryProfileStates) - a round's result, or
 * one puzzle of a `pick` round's. On their list of an event's times (OwnOfficialTimes) and at the top of a round's page.
 */
readonly final class OwnOfficialTime
{
    /**
     * @param list<PublishedRoundEntrant> $partners the others of a pair/team, as the round page names them
     */
    public function __construct(
        public EditionRoundDetail $round,
        // What "Add to my profile" is asked for by
        public string $entryRef,
        public OfficialEntryProfileState $state,
        public string $puzzleId,
        public string $puzzleName,
        public null|string $manufacturerName,
        public null|string $puzzleImage,
        public null|float $puzzleImageRatio,
        public int $piecesCount,
        // Null for an unfinished one - then the pieces placed
        public null|int $seconds,
        public null|int $piecesPlaced,
        // A `pick` round only: which of its puzzles
        public null|string $roundPuzzleId,
        // OfficialEntryProfileState::LinkToRound only: the player's time it links
        public null|string $linkableTimeId,
        public null|string $teamName,
        public array $partners,
        // A result of theirs that may be this very solve, linked to no event: linking it comes before adding this one
        public null|LooseSolvingTime $maybeTheSame = null,
        // Saved together with others, without the add form: nothing about it is a question (OfficialTimesSavedTogether)
        public bool $canBeSavedTogether = false,
    ) {
    }

    /**
     * The results of one entry of the viewer's that offer something or are on their profile already - none for a round of
     * several puzzles with one time, a puzzle still kept secret, or a result with somebody missing
     *
     * @param null|string $profilePuzzleId the puzzle of a round that is no `pick` (OfficialEntryProfileStates::profilePuzzleId())
     * @param null|string $viewerPlayerId left out of the partners - null where nobody shows them
     * @return list<self>
     */
    public static function listOf(EditionRoundDetail $round, PublishedRoundEntry $entry, null|string $profilePuzzleId, null|string $linkableTimeId, null|string $viewerPlayerId): array
    {
        $viewerPlayerId = $viewerPlayerId !== null ? strtolower($viewerPlayerId) : null;
        $of = static fn (OfficialEntryProfileState $state, EditionRoundPuzzle|VisibleRoundPuzzle $puzzle, null|int $seconds, null|int $piecesPlaced, null|string $roundPuzzleId): self => new self(
            round: $round,
            entryRef: $entry->ref->toString(),
            state: $state,
            puzzleId: $puzzle->puzzleId,
            puzzleName: $puzzle->puzzleName,
            manufacturerName: $puzzle->manufacturerName,
            puzzleImage: $puzzle->puzzleImage,
            puzzleImageRatio: $puzzle->puzzleImageRatio,
            piecesCount: $puzzle->piecesCount,
            seconds: $seconds,
            piecesPlaced: $piecesPlaced,
            roundPuzzleId: $roundPuzzleId,
            linkableTimeId: $state === OfficialEntryProfileState::LinkToRound ? $linkableTimeId : null,
            teamName: $entry->teamName,
            partners: array_values(array_filter($entry->entrants, static fn (PublishedRoundEntrant $entrant): bool => $entrant->linkedPlayerId !== $viewerPlayerId)),
        );

        if ($round->isPick() === false) {
            $puzzle = array_find($round->puzzles, static fn (EditionRoundPuzzle $puzzle): bool => $puzzle->puzzleId === $profilePuzzleId);

            return $entry->profileState !== null && $puzzle !== null
                ? [$of($entry->profileState, $puzzle, $entry->result->seconds, $entry->result->seconds === null ? $entry->result->piecesPlaced : null, null)]
                : [];
        }

        $times = [];

        foreach ($entry->puzzleChips as $chip) {
            $time = $entry->puzzleProfileTime($chip, $round->puzzlesToSolve ?? 0, $round->minutesLimit !== null);

            if ($chip->profileState !== null && $chip->puzzle !== null && $time !== null) {
                $times[] = $of($chip->profileState, $chip->puzzle, $time['seconds'], $time['piecesPlaced'], $chip->roundPuzzleId);
            }
        }

        return $times;
    }

    public function withMaybeTheSame(LooseSolvingTime $loose): self
    {
        return clone($this, ['maybeTheSame' => $loose]);
    }

    public function savedTogether(): self
    {
        return clone($this, ['canBeSavedTogether' => true]);
    }

    public function choice(): OfficialTimeChoice
    {
        return new OfficialTimeChoice(
            entryRef: $this->entryRef,
            roundPuzzleId: $this->roundPuzzleId !== null ? strtolower($this->roundPuzzleId) : null,
            puzzleId: strtolower($this->puzzleId),
            seconds: $this->seconds,
            piecesPlaced: $this->piecesPlaced,
        );
    }

    public function isOffered(): bool
    {
        return $this->state === OfficialEntryProfileState::Offer;
    }

    /**
     * What the event's page counts: a row whose first button is "Add to my profile"
     */
    public function isToAdd(): bool
    {
        return $this->isOffered() && $this->maybeTheSame === null;
    }
}
