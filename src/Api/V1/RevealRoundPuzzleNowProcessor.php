<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use SpeedPuzzling\Web\Exceptions\RoundPuzzleAlreadyRevealed;
use SpeedPuzzling\Web\Message\RevealRoundPuzzleNow;
use SpeedPuzzling\Web\Query\GetRoundPuzzlesForManagement;
use SpeedPuzzling\Web\Services\Api\ManagedCompetitionAccess;
use SpeedPuzzling\Web\Services\Api\ManagedRoundsReader;
use SpeedPuzzling\Web\Services\OfficialResultsLiveUpdates;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Reveal now" through API v1 - exactly what RevealRoundPuzzleNowController dispatches (RevealRoundPuzzleNow), then the
 * same reveal push after the commit. The confirmations the website asks for are explicit flags here: `confirm` always
 * (the page's confirm()), `confirm_held_by_another_round` where the page asks the "held" question instead. Order:
 * organiser check (404) first, then the flags (409), then the action - a repeat answers `already_revealed`, changing
 * nothing (the handler refuses to move a reveal moment that passed).
 *
 * @implements ProcessorInterface<RevealRoundPuzzleNowInput, ManagedRoundActionResponse>
 */
final readonly class RevealRoundPuzzleNowProcessor implements ProcessorInterface
{
    public function __construct(
        private ManagedCompetitionAccess $access,
        private ManagedRoundsReader $reader,
        private GetRoundPuzzlesForManagement $getRoundPuzzlesForManagement,
        private MessageBusInterface $messageBus,
        private OfficialResultsLiveUpdates $officialResultsLiveUpdates,
    ) {
    }

    /**
     * @param RevealRoundPuzzleNowInput $data
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ManagedRoundActionResponse
    {
        /** @var string $competitionId */
        $competitionId = $uriVariables['competitionId'];
        /** @var string $roundPuzzleId */
        $roundPuzzleId = $uriVariables['roundPuzzleId'];

        $this->access->assertManages($competitionId);
        $roundPuzzle = $this->access->roundPuzzle($competitionId, $roundPuzzleId);
        $roundPuzzleId = $roundPuzzle->id->toString();
        $roundId = $roundPuzzle->round->id->toString();

        if ($data->confirm !== true) {
            throw new CompetitionManagementConflict(
                CompetitionManagementConflict::CONFIRMATION_REQUIRED,
                'Revealing a puzzle cannot be undone: everyone sees it right away. Send "confirm": true to reveal it now.',
            );
        }

        if ($data->confirmHeldByAnotherRound !== true && $this->heldByAnotherRound($roundId, $roundPuzzleId)) {
            throw new CompetitionManagementConflict(
                CompetitionManagementConflict::HELD_BY_ANOTHER_ROUND,
                'Another round keeps this puzzle hidden everywhere else on MySpeedPuzzling until that round reveals it - this reveals it on this round only. '
                . 'Send "confirm_held_by_another_round": true as well to reveal it on this round now.',
            );
        }

        try {
            $this->messageBus->dispatch(new RevealRoundPuzzleNow(roundPuzzleId: $roundPuzzleId));
        } catch (RoundPuzzleAlreadyRevealed) {
            return new ManagedRoundActionResponse(ManagedRoundActionResponse::ALREADY_REVEALED, $this->reader->oneRound($competitionId, $roundId));
        }

        // After the commit - the reveal push: the round's open pages read its puzzles again
        $this->officialResultsLiveUpdates->puzzlesRevealed($roundId);

        return new ManagedRoundActionResponse(ManagedRoundActionResponse::REVEALED, $this->reader->oneRound($competitionId, $roundId));
    }

    private function heldByAnotherRound(string $roundId, string $roundPuzzleId): bool
    {
        foreach ($this->getRoundPuzzlesForManagement->ofRound($roundId) as $puzzle) {
            if ($puzzle->roundPuzzleId === $roundPuzzleId) {
                // Only while it is hidden here - the page shows the question only then; a revealed one is answered below
                return $puzzle->hidden && ManagedRoundsReader::heldByAnotherRound($puzzle);
            }
        }

        return false;
    }
}
