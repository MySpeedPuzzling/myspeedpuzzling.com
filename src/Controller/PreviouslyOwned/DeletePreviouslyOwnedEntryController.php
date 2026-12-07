<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PreviouslyOwned;

use SpeedPuzzling\Web\Controller\MyData\MyDataController;
use SpeedPuzzling\Web\Exceptions\PreviouslyOwnedPuzzleNotFound;
use SpeedPuzzling\Web\Message\DeletePreviouslyOwnedPuzzle;
use SpeedPuzzling\Web\Query\GetPreviouslyOwnedPuzzles;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * "Delete entry" on the sheet of a "Previously owned" entry (after its confirm step): the entry and its photos go, the
 * sale stays on the sold/swapped history. Over the list in the modal: a stream that closes the modal and takes the row
 * away; otherwise 303 back to the list. Somebody else's entry is "not found".
 */
final class DeletePreviouslyOwnedEntryController extends AbstractController
{
    /** The stateless token of My data's own edits (config/packages/csrf.php) */
    public const string CSRF_TOKEN_ID = 'my_data_edit';

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPreviouslyOwnedPuzzles $getPreviouslyOwnedPuzzles,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    /**
     * @throws PreviouslyOwnedPuzzleNotFound
     */
    #[Route(
        path: '/{_locale}/my-data/previously-owned/{entryId}/delete',
        name: 'previously_owned_delete',
        requirements: ['_locale' => MyDataController::LOCALES, 'entryId' => Requirement::UID_RFC4122],
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $entryId): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();
        assert($player !== null);

        $inModal = $request->headers->get('Turbo-Frame') === 'modal-frame'
            && TurboBundle::STREAM_FORMAT === $request->getPreferredFormat();

        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            $expired = $this->translator->trans('previously_owned.delete.expired');

            // A redirect answered into the modal frame would blank the modal and lose the flash
            if ($inModal) {
                $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

                return $this->render('previously_owned/_delete_expired_stream.html.twig', ['message' => $expired]);
            }

            $this->addFlash('warning', $expired);

            return $this->redirectToRoute('my_data_previously_owned', [], Response::HTTP_SEE_OTHER);
        }

        $this->messageBus->dispatch(new DeletePreviouslyOwnedPuzzle($player->playerId, $entryId));

        $message = $this->translator->trans('previously_owned.delete.done');

        if ($inModal) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->render('previously_owned/_deleted_stream.html.twig', [
                'entry_id' => strtolower($entryId),
                'remaining' => $this->getPreviouslyOwnedPuzzles->countOfPlayer($player->playerId),
                'message' => $message,
            ]);
        }

        $this->addFlash('success', $message);

        return $this->redirectToRoute('my_data_previously_owned', [], Response::HTTP_SEE_OTHER);
    }
}
