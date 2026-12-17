<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventCollection;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\RemoveEventCollectionPerson;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Takes somebody off the "Chosen people" of an event's collection - by the row's id, never the player's: a private
 * profile stands in that list without a name (RemoveEventCollectionPersonHandler checks the event's team)
 */
final class RemoveEventCollectionPersonController extends AbstractController
{
    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/event-puzzle-person/{personId}/remove',
        name: 'event_collection_person_remove',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'personId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $personId): Response
    {
        if ($this->isCsrfTokenValid(EventCollectionController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $player = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();
        $this->messageBus->dispatch(new RemoveEventCollectionPerson($player->playerId, $personId));
        $this->addFlash('success', $this->translator->trans('event_collection.people.removed'));

        $return = ReturnUrl::tryFrom($request->request->getString('return'));

        return $this->redirect($return !== null ? (string) $return : $this->generateUrl('organized_events'), Response::HTTP_SEE_OTHER);
    }
}
