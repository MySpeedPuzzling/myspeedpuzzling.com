<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\EventSubscriber\InternalApiAuditSubscriber;
use SpeedPuzzling\Web\Exceptions\ParticipantImportNotApplicable;
use SpeedPuzzling\Web\Exceptions\ParticipantImportPreviewStale;
use SpeedPuzzling\Web\Message\ImportLeagueRoster;
use SpeedPuzzling\Web\Results\LeagueRoster\LeagueRosterEventPlan;
use SpeedPuzzling\Web\Results\LeagueRoster\LeagueRosterImported;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;
use SpeedPuzzling\Web\Services\InternalApi\LeagueRosterApi;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportStash;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Imports a previewed league roster ("Import" - ImportLeagueRoster; docs/features/internal-api.md "Leagues"):
 * `fingerprint` = the preview's. The handler plans again under the league's and every venue's lock and writes only that
 * plan - each venue's participants, then the league's teams by ticket, one transaction. 409 `roster_stale` when
 * anything changed since the preview (read it again), 422 `roster_not_applicable` when the plan cannot be imported
 * (teams still waiting for a choice are left out, not refused). Answers what was done.
 */
final class ConfirmLeagueRosterController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueApiReader $reader,
        private readonly LeagueRosterApi $rosterApi,
        private readonly ParticipantImportStash $stash,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}/roster/{token}/confirm',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT, 'token' => '[0-9a-f]{32}'],
        methods: ['POST'],
    )]
    public function __invoke(string $leagueId, string $token, Request $request): JsonResponse
    {
        $leagueId = $this->reader->get($leagueId)->id->toString();
        $input = InternalApiInput::fromRequest($request, ['fingerprint']);
        $fingerprint = $input->string('fingerprint', required: true);
        $input->throwIfInvalid();

        $roster = $this->rosterApi->roster($leagueId, $token);

        if ($roster === null) {
            return LeagueApiRefusal::refused(Response::HTTP_NOT_FOUND, 'roster_gone', 'No such roster upload - imported, discarded or older than 24 hours. Upload it again.');
        }

        $plan = $this->rosterApi->plan($leagueId, $token, $roster);

        try {
            $imported = $this->messageBus->dispatch(new ImportLeagueRoster(
                leagueId: $leagueId,
                roster: $roster,
                choices: $this->rosterApi->choices($leagueId, $token),
                competitionIds: array_map(static fn (LeagueRosterEventPlan $event): string => $event->event->id, $plan->events),
                expectedFingerprint: (string) $fingerprint,
            ))->last(HandledStamp::class)?->getResult();
        } catch (ParticipantImportPreviewStale) {
            return LeagueApiRefusal::refused(Response::HTTP_CONFLICT, 'roster_stale', 'The league, a venue or the choices changed since this preview - read the preview again and confirm its fingerprint.', [
                'fingerprint' => $plan->fingerprint,
            ]);
        } catch (ParticipantImportNotApplicable $notApplicable) {
            return LeagueApiRefusal::refused(Response::HTTP_UNPROCESSABLE_ENTITY, 'roster_not_applicable', $notApplicable->getMessage() !== '' ? $notApplicable->getMessage() : 'The roster cannot be imported as previewed.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $refused) {
            return LeagueApiRefusal::of($refused) ?? throw $refused;
        }

        assert($imported instanceof LeagueRosterImported);
        $this->leagueLiveUpdates->changed($leagueId);
        $this->stash->markApplied($token, ParticipantImportStash::leagueScope($leagueId));
        $request->attributes->set(InternalApiAuditSubscriber::SUMMARY_ATTRIBUTE, ['created' => $imported->created, 'updated' => $imported->updated, 'peopleAdded' => $imported->peopleAdded]);

        return new JsonResponse([
            'leagueId' => $leagueId,
            'created' => $imported->created,
            'updated' => $imported->updated,
            'peopleAdded' => $imported->peopleAdded,
            'skippedRemoved' => $imported->skippedRemoved,
        ]);
    }
}
