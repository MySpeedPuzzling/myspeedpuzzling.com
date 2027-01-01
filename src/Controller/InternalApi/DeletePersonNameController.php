<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\EventSubscriber\InternalApiAuditSubscriber;
use SpeedPuzzling\Web\Exceptions\InternalApiPersonNamesChanged;
use SpeedPuzzling\Web\Exceptions\PlacesOfNameChangedMeanwhile;
use SpeedPuzzling\Web\Message\DeletePersonName;
use SpeedPuzzling\Web\Results\DeletedNames\NamePlace;
use SpeedPuzzling\Web\Services\DeletedNames\DeletedNameKey;
use SpeedPuzzling\Web\Services\DeletedNames\PersonNameDeletion;
use SpeedPuzzling\Web\Services\InternalApi\PersonNamesApi;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Delete name…" of the participants sheet for exactly the chosen places (docs/features/internal-api.md "A person's name").
 * It cannot be undone, and the organiser does not see the name any more either. `fingerprint` is that of the list somebody
 * said yes to: 409 and nothing deleted when the places are not the same any more.
 */
final class DeletePersonNameController extends AbstractController
{
    public function __construct(
        private readonly PersonNamesApi $personNames,
        private readonly PersonNameDeletion $personNameDeletion,
        private readonly DeletedNameKey $deletedNameKey,
        #[Autowire(env: 'INTERNAL_API_REVIEWER_PLAYER_ID')]
        private readonly string $reviewerPlayerId,
    ) {
    }

    #[Route(path: '/internal-api/person-names/delete', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        $input = InternalApiInput::fromRequest($request, ['name', 'places', 'fingerprint']);
        $name = $input->string('name', required: true, maxLength: FindPersonNameController::NAME_MAX_LENGTH);
        $fingerprint = $input->string('fingerprint', required: true);
        $references = $input->stringList('places') ?? [];

        if ($references === [] && $input->hasError('places') === false) {
            $input->addError('places', 'is required - the "ref" of every place to delete the name from.');
        }

        $input->throwIfInvalid();
        assert($name !== null && $fingerprint !== null);

        if ($this->reviewerPlayerId === '') {
            throw new BadRequestHttpException('INTERNAL_API_REVIEWER_PLAYER_ID is not configured - no player to delete the name as.');
        }

        // Whose locks the deletion needs - everything is looked up and compared again under them
        $chosen = $this->personNames->find($name)->only($references) ?? throw new InternalApiPersonNamesChanged();

        try {
            $this->personNameDeletion->delete(DeletePersonName::ofName(
                deletedNameKey: $this->deletedNameKey->of($name),
                fingerprint: $fingerprint,
                actingPlayerId: $this->reviewerPlayerId,
                places: $references,
                competitionIds: PersonNameDeletion::competitionIds($chosen),
                leagueIds: PersonNameDeletion::leagueIds($chosen),
            ));
        } catch (PlacesOfNameChangedMeanwhile) {
            throw new InternalApiPersonNamesChanged();
        }

        $request->attributes->set(InternalApiAuditSubscriber::SUMMARY_ATTRIBUTE, ['places' => count($chosen)]);

        return new JsonResponse([
            'deleted' => array_map(static fn (NamePlace $place): string => $place->reference(), $chosen),
            'left' => array_map($this->personNames->place(...), $this->personNames->find($name)->places),
        ]);
    }
}
