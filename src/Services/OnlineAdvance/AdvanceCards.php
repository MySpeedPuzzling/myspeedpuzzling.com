<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineAdvance;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Query\GetOnlineAdvanceRounds;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The cards "Solve offline" of a personal link (docs/features/online-competitions/venue-parts.md
 * §7) - empty for everybody who may not: the compete page then carries no word of it.
 */
final readonly class AdvanceCards
{
    public function __construct(
        private GetOnlineAdvanceRounds $getOnlineAdvanceRounds,
        private OnlineRoundRepository $onlineRoundRepository,
        private AdvanceSolving $advanceSolving,
        private UrlGeneratorInterface $urlGenerator,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<array{round: string, name: string, status: string, url: string, after: bool}> status: open / going / sent / accepted / official / refused / dropped
     */
    public function of(CompetitionParticipant $participant, string $token): array
    {
        $cards = [];

        foreach ($this->getOnlineAdvanceRounds->concerning($participant->id->toString()) as $roundId) {
            $onlineRound = $this->onlineRoundRepository->ofRound($roundId);

            if ($onlineRound === null || $this->advanceSolving->isOpenFor($onlineRound, $participant) === false) {
                continue;
            }

            $run = $this->advanceSolving->runOf($roundId, $participant);
            $window = AdvanceWindow::of($onlineRound, $this->clock->now());
            // Another try is one to take only while the round may be solved
            $mayStart = $run === null || $run->status === OnlineAdvanceRunStatus::Prepared
                || ($run->anotherTryAt !== null && $run->mayBeFollowedByAnother() && $window->isOpen());
            $cards[] = [
                'round' => $roundId,
                'name' => $onlineRound->round->name,
                'status' => match (true) {
                    $mayStart => 'open',
                    $run->status === OnlineAdvanceRunStatus::Running => 'going',
                    $run->releasedAt !== null => 'official',
                    default => $run->status->value,
                },
                // The words of a solve after the round: nothing to keep secret, nothing to wait for
                'after' => $run?->startedAtMs === null ? $window->isAfter : $window->isAfterTheRound($run->startedAtMs) || ($mayStart && $window->isAfter),
                'url' => $this->urlGenerator->generate('compete_advance', ['token' => $token, 'roundId' => $roundId]),
            ];
        }

        return $cards;
    }
}
