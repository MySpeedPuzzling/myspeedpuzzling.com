<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\EventSubscriber\InternalApiAuditSubscriber;
use SpeedPuzzling\Web\Exceptions\ParticipantImportPreviewStale;
use SpeedPuzzling\Web\Exceptions\RoundPeopleNotCopied;
use SpeedPuzzling\Web\Message\CopyRoundPeople;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Results\RoundPeople\CopiedRoundPeople;
use SpeedPuzzling\Web\Services\CompetitionToolkit\CompetitionDisplayLiveUpdates;
use SpeedPuzzling\Web\Services\ParticipantsSheet\CopiedRoundPeopleJson;
use SpeedPuzzling\Web\Services\ParticipantsSheetLiveUpdates;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Adds the people of a round's pairs/teams to the same pairs/teams of the event's other rounds -
 * `{"roundIds": [...], "dryRun": true | false}`, both required - like "Copy people to other rounds" of the participants
 * sheet (CopyRoundPeople): only missing people are added, nobody is moved, no result changes, what is not clear is
 * skipped with a reason. Answers exactly who was (dry run: would be) added where and who was skipped; the same call
 * again adds nobody. Docs: docs/features/internal-api.md "People to the other rounds".
 */
final class CopyRoundPeopleController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRoundRepository $competitionRoundRepository,
        private readonly MessageBusInterface $messageBus,
        private readonly CopiedRoundPeopleJson $json,
        private readonly ParticipantsSheetLiveUpdates $sheetLiveUpdates,
        private readonly CompetitionDisplayLiveUpdates $displayLiveUpdates,
        #[Autowire(env: 'INTERNAL_API_REVIEWER_PLAYER_ID')]
        private readonly string $reviewerPlayerId,
    ) {
    }

    #[Route(
        path: '/internal-api/rounds/{roundId}/copy-people',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(string $roundId, Request $request): JsonResponse
    {
        $round = $this->competitionRoundRepository->get($roundId);

        $input = InternalApiInput::fromRequest($request, ['roundIds', 'dryRun']);
        $targetIds = $input->requiredIdList('roundIds', 'the rounds of the event to add the people in.');
        $dryRun = $input->bool('dryRun');

        if ($targetIds === []) {
            $input->addError('roundIds', 'must name at least one round.');
        }

        // Never a write by omission
        if ($dryRun === null && $input->hasError('dryRun') === false) {
            $input->addError('dryRun', 'is required - true answers what would happen, false does it.');
        }

        $input->throwIfInvalid();
        assert($targetIds !== null && $dryRun !== null);

        if ($this->reviewerPlayerId === '') {
            throw new BadRequestHttpException('INTERNAL_API_REVIEWER_PLAYER_ID is not configured - no player to act as.');
        }

        try {
            $copied = $this->messageBus->dispatch(new CopyRoundPeople(
                competitionId: $round->competition->id->toString(),
                roundId: $round->id->toString(),
                targetRoundIds: $targetIds,
                actingPlayerId: $this->reviewerPlayerId,
                dryRun: $dryRun,
            ))->last(HandledStamp::class)?->getResult();
        } catch (ParticipantImportPreviewStale) {
            throw RoundPeopleNotCopied::changedMeanwhile();
        } catch (HandlerFailedException $exception) {
            // A player deleted between the plan and the write - rolled back
            if ($exception->getPrevious() instanceof ForeignKeyConstraintViolationException) {
                throw RoundPeopleNotCopied::changedMeanwhile();
            }

            throw $exception;
        }

        assert($copied instanceof CopiedRoundPeople);

        $request->attributes->set(InternalApiAuditSubscriber::SUMMARY_ATTRIBUTE, [
            'dryRun' => $copied->dryRun,
            'added' => $copied->addedCount(),
            'skipped' => $copied->skippedCount(),
        ]);

        // Committed by now: the open sheets and the event's displays read again
        if ($copied->changedVersion !== null) {
            $this->sheetLiveUpdates->changed($copied->competitionId, $copied->changedVersion);
            $this->displayLiveUpdates->resultsChangedInCompetition($copied->competitionId);
        }

        return new JsonResponse($this->json->of($copied, 'en'));
    }
}
