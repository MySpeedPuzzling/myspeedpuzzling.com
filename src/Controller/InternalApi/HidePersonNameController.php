<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\EventSubscriber\InternalApiAuditSubscriber;
use SpeedPuzzling\Web\Exceptions\InternalApiParticipantsNotAdded;
use SpeedPuzzling\Web\Exceptions\InternalApiPersonNamesChanged;
use SpeedPuzzling\Web\Results\DeletedNames\NamePlace;
use SpeedPuzzling\Web\Services\InternalApi\InternalApiSheetChanges;
use SpeedPuzzling\Web\Services\InternalApi\PersonNamesApi;
use SpeedPuzzling\Web\Services\ParticipantsSheet\HiddenNamesLiveUpdates;
use SpeedPuzzling\Web\Value\SheetChange;
use SpeedPuzzling\Web\Value\SheetChangeField;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Hide name from the public" of the participants sheet, at every chosen event (docs/features/internal-api.md "A person's
 * name"): the public reads "Hidden Puzzler", the organiser keeps the name and can show it again. Event by event, each in
 * its own transaction: sent again, it goes on where it stopped. Answers what of the name hiding does not reach.
 */
final class HidePersonNameController extends AbstractController
{
    public function __construct(
        private readonly PersonNamesApi $personNames,
        private readonly InternalApiSheetChanges $sheetChanges,
        private readonly HiddenNamesLiveUpdates $hiddenNamesLiveUpdates,
        #[Autowire(env: 'INTERNAL_API_REVIEWER_PLAYER_ID')]
        private readonly string $reviewerPlayerId,
    ) {
    }

    #[Route(path: '/internal-api/person-names/hide', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        $input = InternalApiInput::fromRequest($request, ['name', 'places']);
        $name = $input->string('name', required: true, maxLength: FindPersonNameController::NAME_MAX_LENGTH);
        $references = $input->stringList('places') ?? [];

        if ($references === [] && $input->hasError('places') === false) {
            $input->addError('places', 'is required - the "ref" of every place to hide the name at.');
        }

        $input->throwIfInvalid();
        assert($name !== null);

        if ($this->reviewerPlayerId === '') {
            throw new BadRequestHttpException('INTERNAL_API_REVIEWER_PLAYER_ID is not configured - no player to hide the name as.');
        }

        $chosen = $this->personNames->find($name)->only($references) ?? throw new InternalApiPersonNamesChanged();

        if (!array_all($chosen, PersonNamesApi::canBeHidden(...))) {
            $input->addError('places', 'can hold only places with "canBeHidden": true - elsewhere a name can only be deleted.');
            $input->throwIfInvalid();
        }

        /** @var array<string, non-empty-list<SheetChange>> $changes */
        $changes = [];

        foreach ($chosen as $place) {
            if ($place->isHidden === false && $place->competitionId !== null) {
                $changes[$place->competitionId][] = SheetChange::field($place->id, SheetChangeField::NameHidden, null, SheetChangeField::NAME_IS_HIDDEN);
            }
        }

        $events = 0;

        foreach ($changes as $competitionId => $ofEvent) {
            try {
                $this->sheetChanges->apply($competitionId, $this->reviewerPlayerId, $ofEvent);
            } catch (InternalApiParticipantsNotAdded) {
                // Its message says "added", and may say who
                throw new InternalApiPersonNamesChanged(sprintf('Hidden at %d of %d events so far.', $events, count($changes)));
            }

            // Cached standings, leagues and rankings read the names anew, as after the sheet's own "Hide name"
            $this->hiddenNamesLiveUpdates->changed($competitionId);
            $events++;
        }

        $request->attributes->set(InternalApiAuditSubscriber::SUMMARY_ATTRIBUTE, ['places' => count($chosen), 'events' => $events]);

        $left = array_values(array_filter(
            $this->personNames->find($name)->places,
            static fn (NamePlace $place): bool => $place->isHidden === false && $place->isRemoved === false,
        ));

        return new JsonResponse([
            'hidden' => array_map(static fn (NamePlace $place): string => $place->reference(), $chosen),
            'notHidden' => array_map($this->personNames->place(...), $left),
        ]);
    }
}
