<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PreviouslyOwned;

use SpeedPuzzling\Web\Controller\MyData\MyDataController;
use SpeedPuzzling\Web\Exceptions\PreviouslyOwnedPuzzleNotFound;
use SpeedPuzzling\Web\Services\PreviouslyOwned\PreviouslyOwnedOfViewer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The read-only sheet of one "Previously owned" entry - in the modal from the list, a page of its own without
 * JavaScript. The owner's alone: anybody else's entry is "not found" (PreviouslyOwnedOfViewer resolves the signed-in
 * player itself). Its own values and photos (presigned URLs) are on it, so it is never cached.
 */
final class PreviouslyOwnedEntryController extends AbstractController
{
    public function __construct(
        readonly private PreviouslyOwnedOfViewer $previouslyOwnedOfViewer,
    ) {
    }

    /**
     * @throws PreviouslyOwnedPuzzleNotFound
     */
    #[Route(
        path: '/{_locale}/my-data/previously-owned/{entryId}',
        name: 'previously_owned_entry',
        requirements: ['_locale' => MyDataController::LOCALES, 'entryId' => Requirement::UID_RFC4122],
        methods: ['GET'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $entryId): Response
    {
        $entry = $this->previouslyOwnedOfViewer->entryOfSignedInViewer($entryId) ?? throw new PreviouslyOwnedPuzzleNotFound();
        $isModal = $request->headers->get('Turbo-Frame') === 'modal-frame';

        $response = $this->render($isModal ? 'previously_owned/_entry_modal.html.twig' : 'previously_owned/entry.html.twig', [
            'entry' => $entry,
        ]);

        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
