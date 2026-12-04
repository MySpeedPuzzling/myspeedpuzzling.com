<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\EventSubscriber\InternalApiAuditSubscriber;
use SpeedPuzzling\Web\Exceptions\InvalidCompetitionStanding;
use SpeedPuzzling\Web\FormData\CompetitionStandingFormData;
use SpeedPuzzling\Web\Message\CreateCompetitionStanding;
use SpeedPuzzling\Web\Query\GetCompetitionStandings;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Services\CompetitionToolkit\CompetitionDisplayLiveUpdates;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\StandingMode;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * A new standing of an event, unpublished - the standings form's message (CreateCompetitionStanding; docs/features/
 * internal-api.md "Standings"). Body as StandingInput; `name` and `roundIds` (a `sum`) are required. 201 + the standing;
 * the handler's refusals 422 with `code` (e.g. `wrong_category`, `count_best_with_stages`), nothing created.
 */
final class CreateCompetitionStandingController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRepository $competitionRepository,
        private readonly GetCompetitionStandings $getCompetitionStandings,
        private readonly MessageBusInterface $messageBus,
        private readonly CompetitionDisplayLiveUpdates $displayLiveUpdates,
        private readonly ValidatorInterface $validator,
    ) {
    }

    #[Route(
        path: '/internal-api/competitions/{competitionId}/standings',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(string $competitionId, Request $request): JsonResponse
    {
        $competitionId = $this->competitionRepository->get($competitionId)->id->toString();
        $data = StandingInput::read($request, new CompetitionStandingFormData(), $this->validator);
        $standingId = Uuid::uuid7();

        try {
            $this->messageBus->dispatch(new CreateCompetitionStanding(
                standingId: $standingId,
                competitionId: $competitionId,
                name: $data->name ?? '',
                category: $data->category ?? RoundCategory::Solo,
                roundIds: $data->roundIds,
                rules: $data->rules(),
                mode: $data->mode ?? StandingMode::Sum,
                numberedAcrossStages: $data->numberedAcrossStages,
                divisionId: $data->divisionId,
            ));
        } catch (InvalidCompetitionStanding $refused) {
            return StandingInput::refused($refused);
        }

        // After the commit: the public standings' guest snapshots start a new generation (like the web form)
        $this->displayLiveUpdates->standingsChanged($competitionId);
        $request->attributes->set(InternalApiAuditSubscriber::CREATED_ID_ATTRIBUTE, $standingId->toString());

        return new JsonResponse(StandingInput::toArray($this->getCompetitionStandings->byId($standingId->toString())), Response::HTTP_CREATED);
    }
}
