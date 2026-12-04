<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\InvalidCompetitionStanding;
use SpeedPuzzling\Web\FormData\CompetitionStandingFormData;
use SpeedPuzzling\Web\Message\EditCompetitionStanding;
use SpeedPuzzling\Web\Query\GetCompetitionStandings;
use SpeedPuzzling\Web\Services\CompetitionToolkit\CompetitionDisplayLiveUpdates;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\StandingMode;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * A standing's settings - the edit form's message (EditCompetitionStanding; docs/features/internal-api.md "Standings").
 * Body as StandingInput; a field left out keeps its value (also inside `rules`), the slug stays. Answers the standing;
 * the handler's refusals 422 with `code`, nothing changed.
 */
final class UpdateCompetitionStandingController extends AbstractController
{
    public function __construct(
        private readonly GetCompetitionStandings $getCompetitionStandings,
        private readonly MessageBusInterface $messageBus,
        private readonly CompetitionDisplayLiveUpdates $displayLiveUpdates,
        private readonly ValidatorInterface $validator,
    ) {
    }

    #[Route(
        path: '/internal-api/standings/{standingId}',
        requirements: ['standingId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['PUT'],
    )]
    public function __invoke(string $standingId, Request $request): JsonResponse
    {
        $standing = $this->getCompetitionStandings->byId($standingId);
        $data = StandingInput::read($request, CompetitionStandingFormData::fromStanding($standing), $this->validator);

        try {
            $this->messageBus->dispatch(new EditCompetitionStanding(
                standingId: $standing->id,
                competitionId: $standing->competitionId,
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

        $this->displayLiveUpdates->standingsChanged($standing->competitionId);

        return new JsonResponse(StandingInput::toArray($this->getCompetitionStandings->byId($standing->id)));
    }
}
