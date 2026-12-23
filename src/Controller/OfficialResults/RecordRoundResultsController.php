<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OfficialResults;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Exceptions\UnreadableRoundResultChanges;
use SpeedPuzzling\Web\Message\RecordRoundResults;
use SpeedPuzzling\Web\Query\GetLeagueManagerRounds;
use SpeedPuzzling\Web\Query\GetRoundResultEntries;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Results\RecordedRoundResults;
use SpeedPuzzling\Web\Results\RoundResultChangeOutcome;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\CompetitionResultsEntryVoter;
use SpeedPuzzling\Web\Security\RoundResultsEntryVoter;
use SpeedPuzzling\Web\Services\AfterResponse;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\OfficialResultsLiveUpdates;
use SpeedPuzzling\Web\Services\RefereeEntriesView;
use SpeedPuzzling\Web\Services\RoundResultChangesParser;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The organiser devices' change sets (RecordRoundResults): `{"changes": [...], "dryRun": false, "expectedPlayerId":
 * "<the player whose changes they are>"}` → one outcome per
 * change, the entries as they are now, and - after the commit, once the answer is sent (AfterResponse) - a private Mercure
 * update for the other devices.
 * Organisers and referees may send them; a referee's table number and qualified changes are refused one by one.
 * docs/features/competitions-management/official-results.md - request and response documented there. A set of another
 * player than the session's (`expectedPlayerId`, OfficialResultsApi::anotherAccount()) is 409 `another_account`.
 */
final class RecordRoundResultsController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRoundRepository $roundRepository,
        private readonly MessageBusInterface $messageBus,
        private readonly GetRoundResultEntries $getRoundResultEntries,
        private readonly OfficialResultsApi $api,
        private readonly OfficialResultsLiveUpdates $liveUpdates,
        private readonly TranslatorInterface $translator,
        private readonly RefereeEntriesView $refereeEntriesView,
        private readonly AfterResponse $afterResponse,
        private readonly GetLeagueManagerRounds $getLeagueManagerRounds,
    ) {
    }

    #[Route(
        path: '/{_locale}/official-results/rounds/{roundId}/changes',
        name: 'official_results_record',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $roundId): JsonResponse
    {
        try {
            $round = $this->roundRepository->get($roundId);
        } catch (CompetitionRoundNotFound) {
            // A round deleted while a device still holds changes for it: a refusal the outbox shows, not a page to retry
            return OfficialResultsApi::error('round_not_found', JsonResponse::HTTP_NOT_FOUND, [
                'message' => $this->translator->trans('official_results.reason.round_not_found'),
            ]);
        }

        $competitionId = $round->competition->id->toString();
        $playerId = $this->api->authorise($request, $round, write: true, attribute: RoundResultsEntryVoter::ROUND_RESULTS_ENTRY);

        if ($playerId instanceof JsonResponse) {
            return $playerId;
        }

        $body = OfficialResultsApi::body($request);

        if ($body instanceof JsonResponse) {
            return $body;
        }

        // The device sends the changes of another player than the one signed in now - none of them is applied
        $anotherAccount = OfficialResultsApi::anotherAccount($body, $playerId);

        if ($anotherAccount !== null) {
            return $anotherAccount;
        }

        try {
            $changes = RoundResultChangesParser::parse($body['changes'] ?? null);
        } catch (UnreadableRoundResultChanges $exception) {
            // The referee reads `message` - always the translated reason, never the parser's developer text
            return OfficialResultsApi::error('invalid_changes', JsonResponse::HTTP_BAD_REQUEST, [
                'reason' => $exception->reason,
                'message' => $this->translator->trans('official_results.reason.' . $exception->reason),
            ]);
        }

        $dryRun = ($body['dryRun'] ?? false) === true;
        $organiser = $this->isGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);

        $envelope = $this->messageBus->dispatch(new RecordRoundResults(
            competitionId: $competitionId,
            roundId: $round->id->toString(),
            actingPlayerId: $playerId,
            changes: $changes,
            dryRun: $dryRun,
            // A referee (live-results.md "Referees") and a league's manager enter results only - tables and qualified marks are refused
            resultsOnly: $organiser === false,
            // The people a manager is offered (RoundEventPeopleController) are the ones they may add
            onlyPeopleOfRoundIds: $this->isGranted(CompetitionResultsEntryVoter::COMPETITION_RESULTS_ENTRY, $competitionId)
                ? null
                : $this->getLeagueManagerRounds->forPlayer($playerId)->roundsOfEvent($competitionId),
        ));

        $recorded = $envelope->last(HandledStamp::class)?->getResult();
        assert($recorded instanceof RecordedRoundResults);

        // Committed by now - the other devices of the round learn about it once this device has its answer (a slow hub
        // never holds back "saved"); a time proposal the set decided (competition toolkit P1) - only when the
        // competition has them
        $roundIdString = $round->id->toString();
        $this->afterResponse->defer(function () use ($roundIdString, $recorded): void {
            $this->liveUpdates->entriesChanged($roundIdString, $recorded->changedEntryRefs);
            $this->liveUpdates->proposalsChanged($roundIdString, $recorded->changedProposalIds);
        });

        $refs = array_values(array_unique(array_filter(array_map(
            static fn (RoundResultChangeOutcome $outcome): null|string => $outcome->entryRef,
            $recorded->outcomes,
        ))));

        return OfficialResultsApi::json([
            'dryRun' => $recorded->dryRun,
            'outcomes' => array_map(fn (RoundResultChangeOutcome $outcome): array => [
                ...$outcome->jsonSerialize(),
                'message' => $outcome->reason !== null ? $this->translator->trans('official_results.reason.' . $outcome->reason) : null,
            ], $recorded->outcomes),
            'entries' => $this->refereeEntriesView->entries($this->getRoundResultEntries->byRefs($round->id->toString(), $refs), $organiser),
        ]);
    }
}
