<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineAdvance;

use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Services\PuzzlingTimeFormatter;
use SpeedPuzzling\Web\Value\OnlineAdvanceOutcome;
use SpeedPuzzling\Web\Value\OnlineReviewAssessment;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The result of a run that counts, and its words (docs/features/online-competitions/venue-parts.md §7) - the one place:
 * what the host accepted, else what was sent, else (asked with the outcome) what the run's events say so far. A time
 * corrected to pieces is pieces for everybody - the hosts' list and page, the person's page.
 *
 * @phpstan-type AdvanceResult array{seconds: null|int, piecesPlaced: null|int, piecesLeft: null|int, text: string}
 */
readonly final class AdvanceRunResult
{
    public function __construct(
        private TranslatorInterface $translator,
        private PuzzlingTimeFormatter $puzzlingTimeFormatter,
    ) {
    }

    /**
     * @return null|AdvanceResult one of the three, and its words - null: no result yet
     */
    public function of(OnlineAdvanceRun $run, null|OnlineAdvanceOutcome $outcome = null): null|array
    {
        if ($run->acceptedSeconds !== null) {
            return $this->time($run->acceptedSeconds);
        }

        if ($run->acceptedPiecesPlaced !== null) {
            return $this->placed($run->acceptedPiecesPlaced);
        }

        return $this->sent($run, $outcome);
    }

    /**
     * What the person had sent, in words - only where a host accepted another result, for the hosts
     */
    public function beforeTheCorrection(OnlineAdvanceRun $run): null|string
    {
        return $run->acceptedCorrected ? $this->sent($run, null)['text'] ?? null : null;
    }

    /**
     * @return null|AdvanceResult
     */
    private function sent(OnlineAdvanceRun $run, null|OnlineAdvanceOutcome $outcome): null|array
    {
        $seconds = $run->sentSeconds();

        if ($seconds === null && $run->sentAt === null && $outcome?->finish !== null && $run->startedAtMs !== null) {
            $seconds = intdiv($outcome->finish->momentMs - $run->startedAtMs, 1000);
        }

        if ($seconds !== null) {
            return $this->time($seconds);
        }

        $pieces = $run->reportedPieces ?? $outcome?->pieces;

        if ($pieces === null) {
            return null;
        }

        $measure = $run->reportedMeasure ?? $outcome?->measure;
        $placed = OnlineReviewAssessment::piecesPlaced($measure?->value, $pieces, $run->onlineEntry->entry->round->singlePuzzlePiecesCount());

        // A round without its puzzle: nobody knows yet how many were placed
        return $placed !== null ? $this->placed($placed) : [
            'seconds' => null,
            'piecesPlaced' => null,
            'piecesLeft' => $pieces,
            'text' => $this->translator->trans('online_advance.hosts.pieces_left', ['%count%' => $pieces]),
        ];
    }

    /**
     * @return AdvanceResult
     */
    private function time(int $seconds): array
    {
        return ['seconds' => $seconds, 'piecesPlaced' => null, 'piecesLeft' => null, 'text' => $this->puzzlingTimeFormatter->formatTime($seconds)];
    }

    /**
     * @return AdvanceResult
     */
    private function placed(int $pieces): array
    {
        return ['seconds' => null, 'piecesPlaced' => $pieces, 'piecesLeft' => null, 'text' => $this->translator->trans('online_advance.hosts.pieces_placed', ['%count%' => $pieces])];
    }
}
