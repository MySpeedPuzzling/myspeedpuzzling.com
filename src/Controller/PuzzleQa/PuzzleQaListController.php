<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleQa;

use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\GetPuzzleQa;
use SpeedPuzzling\Web\Results\PuzzleQa\PuzzleQaEntryView;
use SpeedPuzzling\Web\Results\PuzzleQa\PuzzleQaGuestEntry;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaFeature;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaResponder;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\PuzzleQaKind;
use SpeedPuzzling\Web\Value\PuzzleQaLanguage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * "Tips and questions" of one puzzle (docs/features/home-feed/phase-5-puzzle-qa.md "The Q&A page"): one list at a time
 * with a switch (`?kind=tips|questions` - each its own URL), 20 a page with "Show more" (`?offset=`, a frame); the apps
 * push it from the puzzle page's entry line. A guest reads tips and answered questions anonymously ("As built: the guest
 * view") - the same page for every guest, left to the shared edge cache.
 */
final class PuzzleQaListController extends AbstractController
{
    public function __construct(
        readonly private PuzzleQaFeature $puzzleQaFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private GetPuzzleQa $getPuzzleQa,
    ) {
    }

    #[Route(
        path: '/{_locale}/puzzle/{puzzleId}/tips-and-questions',
        name: 'puzzle_qa_list',
        requirements: ['puzzleId' => Requirement::UID_RFC4122],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $puzzleId): Response
    {
        if ($this->puzzleQaFeature->isVisible() === false) {
            throw $this->createNotFoundException();
        }

        $viewer = $this->retrieveLoggedUserProfile->getProfile();
        $language = PuzzleQaLanguage::ofLocale($request->getLocale());

        // The counts answer the open check and the viewer's "solved" in the same statement (the page's statement budget,
        // PuzzleQaQueryBudgetTest) - a closed puzzle (secret, unapproved, unknown) is a 404 before its header is read
        $section = $this->getPuzzleQa->sectionOf(strtolower($puzzleId), $viewer?->playerId, $language, withPageChecks: true);

        if ($section->puzzleOpen === false) {
            throw $this->createNotFoundException();
        }

        try {
            $puzzle = $this->getPuzzleOverview->byId($puzzleId);
        } catch (PuzzleNotFound) {
            throw $this->createNotFoundException();
        }
        $asked = $request->query->getString('kind');
        $kind = match ($asked) {
            'tips' => PuzzleQaKind::Tip,
            'questions' => PuzzleQaKind::Question,
            default => $section->tipsCount > 0 ? PuzzleQaKind::Tip : PuzzleQaKind::Question,
        };
        $offset = max(0, $request->query->getInt('offset'));
        $entries = $viewer === null
            ? $this->getPuzzleQa->guestList($puzzle->puzzleId, $kind, $language, $offset)
            : $this->getPuzzleQa->list($puzzle->puzzleId, $kind, $viewer->playerId, $language, $offset);
        $hasMore = count($entries) > GetPuzzleQa::LIST_PAGE;
        /** @var list<PuzzleQaEntryView>|list<PuzzleQaGuestEntry> $entries */
        $entries = array_slice($entries, 0, GetPuzzleQa::LIST_PAGE);

        $template = $request->headers->get('Turbo-Frame') === 'qa-list-from-' . $offset ? 'puzzle_qa/_list_more.html.twig' : 'puzzle_qa/list.html.twig';
        $response = $this->render($template, [
            'puzzle' => $puzzle,
            'section' => $section,
            'kind' => $kind === PuzzleQaKind::Tip ? 'tips' : 'questions',
            'entries' => $entries,
            'offset' => $offset,
            'next_offset' => $hasMore ? $offset + GetPuzzleQa::LIST_PAGE : null,
            'guest' => $viewer === null,
            'viewer_solved' => $section->viewerSolved === true,
        ]);
        // The page and its "Show more" frame share the URL (a guest's page is publicly cacheable)
        $response->setVary('Turbo-Frame', false);

        return $viewer === null ? PuzzleQaResponder::guest($response) : PuzzleQaResponder::private($response);
    }
}
