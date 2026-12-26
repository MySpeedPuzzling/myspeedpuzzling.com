<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PrivateProfile;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CanNotBePutBack;
use SpeedPuzzling\Web\Message\PutPrivateProfileViewerBack;
use SpeedPuzzling\Web\Query\GetPrivateProfileViewers;
use SpeedPuzzling\Web\Results\PlayerIdentification;
use SpeedPuzzling\Web\Services\PeopleListResponder;
use SpeedPuzzling\Web\Services\PeopleWords;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\PeopleList;
use SpeedPuzzling\Web\Value\UndoneAt;
use SpeedPuzzling\Web\Value\UndoOffer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Undo in the message after somebody left "Who can see my profile" (docs/features/undo.md).
 */
final class UndoRevokePrivateProfileViewerController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPrivateProfileViewers $getPrivateProfileViewers,
        readonly private MessageBusInterface $messageBus,
        readonly private PeopleWords $words,
        readonly private PeopleListResponder $responder,
        readonly private ClockInterface $clock,
    ) {
    }

    #[Route(
        path: '/{_locale}/who-can-see-my-profile/{playerId}/remove/undo',
        name: 'private_profile_viewer_revoke_undo',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $playerId): Response
    {
        if ($this->isCsrfTokenValid(PrivateProfileViewersController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $owner = $this->retrieveLoggedUserProfile->getProfile();
        assert($owner !== null);

        if (UndoOffer::isFor($request, $owner->playerId) === false) {
            return new Response(status: Response::HTTP_CONFLICT);
        }

        try {
            $this->messageBus->dispatch(new PutPrivateProfileViewerBack(
                ownerId: $owner->playerId,
                viewerId: $playerId,
                addedAt: UndoneAt::tryFrom($request->request->getString('addedAt')) ?? $this->clock->now(),
            ));
        } catch (CanNotBePutBack) {
            return new Response(status: Response::HTTP_CONFLICT);
        }

        $viewers = $this->getPrivateProfileViewers->ofOwner($owner->playerId);
        $person = array_find($viewers, static fn (PlayerIdentification $viewer): bool => $viewer->playerId === strtolower($playerId));
        $message = $this->words->backOnList($person === null ? null : $this->words->onList($person->playerName, $person->playerCode, $person->isPrivate));

        if ($this->responder->isAskedFor($request)) {
            return $this->responder->answer(PeopleList::PrivateProfile, $playerId, true, count($viewers), $message);
        }

        $this->addFlash('success', $message);

        return $this->redirectToRoute('private_profile_viewers');
    }
}
