<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PreviouslyOwned;

use SpeedPuzzling\Web\Controller\MyData\MyDataController;
use SpeedPuzzling\Web\Services\PreviouslyOwned\PreviouslyOwnedOfViewer;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * My data's tab "Previously owned" (docs/features/collections/home-collection/README.md "Selling and swapping"): the
 * puzzles that left the signed-in player's home - sold, swapped or given away - with what they kept. No player id in the
 * address; one statement for the list.
 */
final class PreviouslyOwnedController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private PreviouslyOwnedOfViewer $previouslyOwnedOfViewer,
    ) {
    }

    #[Route(
        path: '/{_locale}/my-data/previously-owned',
        name: 'my_data_previously_owned',
        requirements: ['_locale' => MyDataController::LOCALES],
        methods: ['GET'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();
        assert($player !== null);

        $response = $this->render('previously_owned/index.html.twig', [
            'player' => $player,
            'entries' => $this->previouslyOwnedOfViewer->listOfSignedInViewer(),
        ]);

        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
