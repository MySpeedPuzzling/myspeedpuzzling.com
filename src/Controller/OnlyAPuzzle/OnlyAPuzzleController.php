<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlyAPuzzle;

use SpeedPuzzling\Web\Controller\DataImport\ImportsHomeController;
use SpeedPuzzling\Web\Query\GetImportPuzzleScreen;
use SpeedPuzzling\Web\Services\RequestedKeptRows;
use SpeedPuzzling\Web\Services\Unlisted\OnlyAPuzzlePage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Only a puzzle", first the search (docs/features/data-import/unlisted-puzzles.md "Added by hand"): is it in the puzzle
 * database already? A tap opens the puzzle's page. "None of these, add it as new" leads to the form.
 *
 * The search is a POST although it changes nothing: what is typed may be the name of a private puzzle, and nothing of it may
 * stand in an address. A full-page POST never answers 200 (Turbo Drive would drop it): 422 with the results.
 *
 * Back from a puzzle opens this address anew: its request says what was searched for (assets/kept_rows.js), in a header.
 */
final class OnlyAPuzzleController extends AbstractController
{
    public function __construct(
        readonly private OnlyAPuzzlePage $page,
        readonly private RequestedKeptRows $requestedKeptRows,
    ) {
    }

    #[Route(
        path: '/{_locale}/only-a-puzzle',
        name: 'only_a_puzzle',
        requirements: ['_locale' => ImportsHomeController::LOCALES],
        methods: ['GET', 'POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request): Response
    {
        $isSent = $request->isMethod('POST');
        $searchBefore = $isSent ? null : $this->requestedKeptRows->searchOf(OnlyAPuzzlePage::KEPT_AS);
        $searched = $isSent || $searchBefore !== null;
        $typed = '';

        if ($searched) {
            if ($isSent && $this->isCsrfTokenValid(OnlyAPuzzlePage::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
                throw $this->createAccessDeniedException();
            }

            $typed = trim(mb_substr($searchBefore ?? $request->request->getString('search'), 0, 200));
            $this->page->rememberTyped($typed);
        } else {
            // A new start: the form opened from here must not show the name of an earlier search
            $this->page->forgetTyped();
        }

        $response = $this->render('only_a_puzzle/search.html.twig', [
            'typed' => $typed,
            'searched' => $searched,
            // From "Unlisted puzzles": the form opens with "Only me"
            'who' => $this->page->isOnlyForMe() ? OnlyAPuzzlePage::ONLY_ME : null,
            // "Offer a puzzle": a tap on a found one opens its offer
            'for' => $this->page->isForAnOffer() ? OnlyAPuzzlePage::OFFER : null,
            'locked' => $this->page->isForAnOffer() && $this->page->mayOffer() === false,
            'too_short' => $searched && GetImportPuzzleScreen::isSearchable($typed) === false,
            'found' => $searched ? $this->page->search($typed) : [],
        ], new Response(status: $isSent ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
