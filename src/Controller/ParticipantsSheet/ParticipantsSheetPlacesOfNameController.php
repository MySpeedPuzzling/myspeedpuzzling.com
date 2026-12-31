<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ParticipantsSheet;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Query\GetPlacesOfName;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Results\DeletedNames\NamePlace;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\DeletedNames\DeletedNameKey;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Where a person's name is stored - what "Delete name…" asks about before anything is deleted (docs/features/
 * competitions-management/hidden-names.md "Deleting a name"). Admins only: it reads across every event.
 */
final class ParticipantsSheetPlacesOfNameController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRepository $competitionRepository,
        private readonly CompetitionParticipantRepository $participantRepository,
        private readonly OfficialResultsApi $api,
        private readonly GetPlacesOfName $getPlacesOfName,
        private readonly DeletedNameKey $deletedNameKey,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/participants-sheet-api/{competitionId}/places-of-name/{participantId}',
        name: 'participants_sheet_places_of_name',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'competitionId' => FirstTryConflictsController::ID_REQUIREMENT, 'participantId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $competitionId, string $participantId): JsonResponse
    {
        $competitionId = $this->competitionRepository->get($competitionId)->id->toString();
        $authorised = $this->api->authorise($request, $competitionId, write: false, attribute: AdminAccessVoter::ADMIN_ACCESS);

        if ($authorised instanceof JsonResponse) {
            return $authorised;
        }

        $participant = $this->participantRepository->getOfCompetition($competitionId, $participantId);
        $found = $this->getPlacesOfName->ofParticipant($participantId, $participant->deletedNameKey ?? $this->deletedNameKey->of($participant->name));

        return OfficialResultsApi::json([
            'places' => array_map(fn (NamePlace $place): array => [
                'ref' => $place->reference(),
                'name' => $place->name,
                'where' => $this->translator->trans('participants_sheet_delete_name.place.' . $place->kind->value, [
                    '%where%' => $place->where,
                    '%count%' => $place->count ?? 0,
                ]),
                'theirs' => $place->isTheirs,
            ], $found->places),
            'accounts' => array_map(fn (array $account): array => [
                'name' => $account['name'],
                'url' => $this->generateUrl('player_profile', ['playerId' => $account['id']]),
            ], $found->accounts),
            'inPageText' => $found->isInPageText,
            'oneWord' => $found->isOneWord,
        ]);
    }
}
