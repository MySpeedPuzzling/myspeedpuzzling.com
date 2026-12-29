<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionRoundPuzzle;
use SpeedPuzzling\Web\Query\RoundPuzzlesVisibleNow;
use SpeedPuzzling\Web\Results\RoundPuzzleSlot;
use SpeedPuzzling\Web\Results\RoundSecretPuzzle;
use SpeedPuzzling\Web\Results\RoundSecretPuzzlesNow;
use SpeedPuzzling\Web\Results\StopwatchRevealPuzzle;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;
use SpeedPuzzling\Web\Value\SecretPuzzleWaitsFor;

/**
 * A round's secret puzzles for the pages a host may show to others (the control room is shared or filmed, the Round
 * Stopwatch stands on a screen): until the reveal a host reads there no more than a puzzler does. What is out comes from the
 * public rule alone (RoundPuzzlesVisibleNow); the round's own rows only say what lets out the rest.
 *
 * The round's puzzles page is the place that names them all - an organiser has to choose them somewhere.
 *
 * @phpstan-import-type RevealedPuzzle from SecretRevealPreview
 */
readonly final class RoundSecretPuzzles
{
    public function __construct(
        private RoundPuzzlesVisibleNow $roundPuzzlesVisibleNow,
        private SecretPuzzleHides $secretPuzzleHides,
    ) {
    }

    public function ofRound(CompetitionRound $round, DateTimeImmutable $now): RoundSecretPuzzlesNow
    {
        $visibleNow = $this->roundPuzzlesVisibleNow->forRound($round->id->toString(), $now);
        $rows = [];

        foreach ($round->roundPuzzles as $row) {
            $rows[$row->id->toString()] = $row;
        }

        $secret = array_values(array_filter(
            $visibleNow->slots,
            static fn (RoundPuzzleSlot $slot): bool => isset($rows[$slot->roundPuzzleId]) && ($rows[$slot->roundPuzzleId]->hideUntilRoundStarts || $slot->isHidden()),
        ));
        $puzzles = [];

        foreach ($secret as $index => $slot) {
            $puzzles[] = $this->puzzle($rows[$slot->roundPuzzleId], $slot, count($secret) > 1 ? $index + 1 : null, $now);
        }

        return new RoundSecretPuzzlesNow($puzzles, $visibleNow->nextRevealAtMs);
    }

    /**
     * The list a ticked start confirms (SecretRevealPreview::byStopwatchStart()), in the round's order.
     *
     * @param list<RevealedPuzzle> $reveal
     * @return list<StopwatchRevealPuzzle>
     */
    public static function atStopwatchStart(CompetitionRound $round, array $reveal, RoundSecretPuzzlesNow $secretPuzzles): array
    {
        $byPuzzle = array_column($reveal, null, 'id');
        $puzzleIds = [];

        foreach ($round->roundPuzzles as $row) {
            $puzzleIds[$row->id->toString()] = $row->puzzle->id->toString();
        }

        $unboxed = SecretRevealPreview::unboxedPuzzleIds($round);
        $puzzles = [];

        foreach ($secretPuzzles->puzzles as $puzzle) {
            $puzzleId = $puzzleIds[$puzzle->roundPuzzleId] ?? '';
            $item = $byPuzzle[$puzzleId] ?? null;

            if ($item !== null) {
                $isUnboxed = in_array($puzzleId, $unboxed, true);
                $isPictureKept = $puzzle->pictureStaysHidden && $isUnboxed === false;
                $puzzles[] = new StopwatchRevealPuzzle(
                    number: $puzzle->number,
                    name: $puzzle->name,
                    pieces: $puzzle->pieces,
                    scope: $item['scope'],
                    isKept: $puzzle->nameStaysHidden || ($puzzle->isPictureOnly() && $isPictureKept),
                    isPictureKept: $isPictureKept,
                    isKeptBySite: $puzzle->isKeptBySite,
                    unboxed: $isUnboxed,
                    revealsAt: $item['previousRevealsAt'],
                );
            }
        }

        return $puzzles;
    }

    private function puzzle(CompetitionRoundPuzzle $row, RoundPuzzleSlot $slot, null|int $number, DateTimeImmutable $now): RoundSecretPuzzle
    {
        $visible = $slot->puzzle;
        $hiddenHere = $row->isHiddenAt($now);
        $pictureWaits = $row->isUnboxed() && $row->round->resultsFirstPublishedAt === null;
        $isHidden = $visible === null || $visible->imageHidden;
        [$nameHeld, $pictureHeld, $anotherRoundKeeps] = $isHidden ? $this->heldElsewhere($row, $now) : [false, false, false];
        // A picture that would stay back anyway is all there is to let out
        $nothingToReveal = $visible !== null && $pictureWaits;
        $waitsFor = null;
        $until = null;

        if ($isHidden) {
            [$waitsFor, $until] = match (true) {
                $nothingToReveal => [SecretPuzzleWaitsFor::Results, null],
                $hiddenHere => self::waitsHere($row, $slot),
                default => [SecretPuzzleWaitsFor::AnotherRound, null],
            };
        }

        return new RoundSecretPuzzle(
            roundPuzzleId: $slot->roundPuzzleId,
            number: $number,
            name: $visible?->puzzleName,
            image: $visible === null || $visible->imageHidden ? null : $visible->puzzleImage,
            pieces: $visible === null ? $slot->piecesWhileHidden : $visible->piecesCount,
            waitsFor: $waitsFor,
            until: $until,
            revealedAt: $row->hideUntilRoundStarts && $hiddenHere === false ? $row->revealsAt() : null,
            canBeRevealed: $hiddenHere && $nothingToReveal === false,
            nameStaysHidden: $nameHeld,
            pictureStaysHidden: $pictureHeld || $pictureWaits,
            isKeptBySite: $isHidden && $anotherRoundKeeps === false,
        );
    }

    /**
     * The same three answers a puzzler's card gives (OnlineRoundPuzzleWire::reveal()): the start, a moment, or nobody knows -
     * the host does it.
     *
     * @return array{SecretPuzzleWaitsFor, null|DateTimeImmutable}
     */
    private static function waitsHere(CompetitionRoundPuzzle $row, RoundPuzzleSlot $slot): array
    {
        $round = $row->round;
        $moment = $row->revealsAt();

        if ($moment === null) {
            if ($row->revealMode !== RoundPuzzleReveal::Stopwatch || $round->stopwatchStartedAt !== null) {
                return [SecretPuzzleWaitsFor::Host, null];
            }

            return [$round->stopwatchRevealDelayMinutes > 0 ? SecretPuzzleWaitsFor::AfterGo : SecretPuzzleWaitsFor::Go, null];
        }

        if ($round->stopwatchStartedAt !== null && $moment->getTimestamp() === $round->stopwatchStartedAt->getTimestamp()) {
            return [SecretPuzzleWaitsFor::Go, null];
        }

        // Its name may wait longer than this round's own moment
        return [SecretPuzzleWaitsFor::Moment, $slot->revealsAt !== null && $slot->revealsAt > $moment && $slot->revealsAt < new DateTimeImmutable(CompetitionRoundPuzzle::HIDDEN_UNTIL_REVEALED) ? $slot->revealsAt : $moment];
    }

    /**
     * Whether its name / its picture stay hidden once this round lets it out - on this event's pages too, for the public rule
     * follows the puzzle's own hide everywhere - and whether another round is what keeps it.
     *
     * @return array{bool, bool, bool}
     */
    private function heldElsewhere(CompetitionRoundPuzzle $row, DateTimeImmutable $now): array
    {
        $rounds = $this->secretPuzzleHides->hideOf($row->puzzle, [$row->id->toString()]);
        $hide = $row->hidesEverywhere ? $rounds : [
            'hiddenUntil' => $row->puzzle->hideUntil,
            'imageHiddenUntil' => $row->puzzle->hideImageUntil,
        ];
        $name = $hide !== null && $hide['hiddenUntil'] !== null && $hide['hiddenUntil'] > $now;

        return [
            $name,
            $name || ($hide !== null && $hide['imageHiddenUntil'] !== null && $hide['imageHiddenUntil'] > $now),
            $rounds !== null && $rounds['imageHiddenUntil'] > $now,
        ];
    }
}
