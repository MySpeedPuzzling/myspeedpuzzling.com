<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PrivateProfile;

use SpeedPuzzling\Web\Message\RevokePrivateProfileViewer;
use SpeedPuzzling\Web\Query\GetPrivateProfileViewers;
use SpeedPuzzling\Web\Results\PlayerIdentification;
use SpeedPuzzling\Web\Services\PeopleListResponder;
use SpeedPuzzling\Web\Services\PeopleWhoComeBack;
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
 * Removing somebody works without a membership too - taking visibility away must never be locked. At once, with Undo where they
 * may come back (docs/features/undo.md).
 */
final class RevokePrivateProfileViewerController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private GetPrivateProfileViewers $getPrivateProfileViewers,
        readonly private PeopleWhoComeBack $peopleWhoComeBack,
        readonly private PeopleWords $words,
        readonly private PeopleListResponder $responder,
    ) {
    }

    #[Route(
        path: '/{_locale}/who-can-see-my-profile/{playerId}/remove',
        name: 'private_profile_viewer_revoke',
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

        $viewers = $this->getPrivateProfileViewers->ofOwner($owner->playerId);
        $person = array_find($viewers, static fn (PlayerIdentification $viewer): bool => $viewer->playerId === strtolower($playerId));
        $addedAt = $person === null ? null : $this->getPrivateProfileViewers->addedAt($owner->playerId, $person->playerId);

        $this->messageBus->dispatch(new RevokePrivateProfileViewer($owner->playerId, $playerId));

        $message = $this->words->leftList($person === null ? null : $this->words->onList($person->playerName, $person->playerCode, $person->isPrivate));
        $undo = $person === null || $addedAt === null || $this->peopleWhoComeBack->toPrivateProfile($owner->playerId, $person->playerId) === false
            ? null
            : new UndoOffer(
                $this->generateUrl('private_profile_viewer_revoke_undo', ['playerId' => $person->playerId]),
                $owner->playerId,
                [
                    '_token' => $request->request->getString('_token'),
                    'addedAt' => $addedAt->format(UndoneAt::FORMAT),
                ],
            );

        if ($this->responder->isAskedFor($request)) {
            return $this->responder->answer(PeopleList::PrivateProfile, $playerId, false, count($viewers) - ($person === null ? 0 : 1), $message, $undo);
        }

        $undo === null ? $this->addFlash('success', $message) : $this->addFlash(UndoOffer::FLASH, $undo->flash($message));

        return $this->redirectToRoute('private_profile_viewers');
    }
}
