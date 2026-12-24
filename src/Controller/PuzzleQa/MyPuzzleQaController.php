<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleQa;

use SpeedPuzzling\Web\Query\GetPuzzleQa;
use SpeedPuzzling\Web\Query\GetQuestionsForYou;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaFeature;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaResponder;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Your questions and tips" (docs/features/home-feed/phase-5-puzzle-qa.md "Your questions and tips", D-mine - the
 * `/my-comments` precedent): the player's own questions, answers and tips, newest first, with Delete, and "Asked to you" -
 * the questions routed to the player in the last 30 days (the card's safety rules; "Not now" and settled asks too).
 * Two statements, 20 a page each: page 1 shows both parts, "Show more" continues one part on a page of its own
 * (`?offset=` own entries, `?asked=` "Asked to you"). A guest is sent to sign in; 404 while Q&A is hidden.
 */
final class MyPuzzleQaController extends AbstractController
{
    public function __construct(
        readonly private PuzzleQaFeature $puzzleQaFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPuzzleQa $getPuzzleQa,
        readonly private GetQuestionsForYou $getQuestionsForYou,
    ) {
    }

    #[Route(path: '/{_locale}/my-questions', name: 'puzzle_qa_mine', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        if ($this->puzzleQaFeature->isVisible() === false) {
            throw $this->createNotFoundException();
        }

        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null) {
            return PuzzleQaResponder::private($this->redirectToRoute('login', ['return' => (string) (ReturnUrl::tryFrom($request->getRequestUri()) ?? '')]));
        }

        $offset = max(0, $request->query->getInt('offset'));
        $askedOffset = max(0, $request->query->getInt('asked'));
        // A continuation page shows only the part it continues
        $showOwn = $askedOffset === 0;
        $showAsked = $offset === 0;

        $own = $showOwn ? $this->getPuzzleQa->mine($viewer->playerId, $offset) : [];
        $asked = $showAsked ? $this->getQuestionsForYou->recentFor($viewer->playerId, $askedOffset) : [];

        return PuzzleQaResponder::private($this->render('puzzle_qa/mine.html.twig', [
            'show_own' => $showOwn,
            'show_asked' => $showAsked,
            'continued' => $offset > 0 || $askedOffset > 0,
            'own' => array_slice($own, 0, GetPuzzleQa::MINE_PAGE),
            'own_page' => intdiv($offset, GetPuzzleQa::MINE_PAGE) + 1,
            'own_previous' => max(0, $offset - GetPuzzleQa::MINE_PAGE),
            'own_next' => count($own) > GetPuzzleQa::MINE_PAGE ? $offset + GetPuzzleQa::MINE_PAGE : null,
            'asked' => array_slice($asked, 0, GetQuestionsForYou::RECENT_PAGE),
            'asked_page' => intdiv($askedOffset, GetQuestionsForYou::RECENT_PAGE) + 1,
            'asked_previous' => max(0, $askedOffset - GetQuestionsForYou::RECENT_PAGE),
            'asked_next' => count($asked) > GetQuestionsForYou::RECENT_PAGE ? $askedOffset + GetQuestionsForYou::RECENT_PAGE : null,
        ]));
    }
}
