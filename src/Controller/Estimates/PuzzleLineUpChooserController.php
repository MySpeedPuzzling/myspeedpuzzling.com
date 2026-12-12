<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Estimates;

use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Results\LineUpEstimate;
use SpeedPuzzling\Web\Services\Insights\ResolveLineUpEstimates;
use SpeedPuzzling\Web\Services\Insights\ViewerLineUps;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\LineUpKind;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The line-up chooser of the puzzle page's card (docs/features/pair-team-predictions/README.md, "The chooser, one per
 * platform"): the viewer's line-ups of the tab's kind in the picker's order (D2), each with its own ≈ time for this
 * puzzle, the shown one ticked, the fastest labelled, "Choose people…" last (D7: visible co-puzzlers with a pace).
 *
 * One page, two containers: the apps open it as a native sheet (NativePathConfiguration::PREDICTION_SHEET_ROUTES - iOS
 * medium detent, Android modal bottom sheet), a tap is a visit of the puzzle page below with the choice; the web loads
 * it into the `line-up-chooser` frame of the line-up sheet (a popover on wide screens, a bottom sheet on phones) and a
 * tap re-renders only the card's frame.
 */
final class PuzzleLineUpChooserController extends AbstractController
{
    /** Rows with their own estimate - all of them in one statement (ResolveLineUpEstimates::forLineUps()) */
    public const int MAX_ROWS = 8;

    public const string FRAME_ID = 'line-up-chooser';

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private ViewerLineUps $viewerLineUps,
        readonly private ResolveLineUpEstimates $resolveLineUpEstimates,
    ) {
    }

    #[Route(path: '/{_locale}/puzzle/{puzzleId}/line-ups', name: 'puzzle_line_up_chooser', methods: ['GET'])]
    public function __invoke(string $puzzleId, Request $request): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null || $viewer->activeMembership === false || $viewer->timePredictionsOptedOut) {
            throw $this->createNotFoundException();
        }

        $this->secretPuzzleAccess->assertVisible($puzzleId);
        $puzzle = $this->getPuzzleOverview->byId($puzzleId);
        $kind = LineUpKind::fromQuery($request->query->get('kind'));
        $kind = $kind === LineUpKind::Team ? LineUpKind::Team : LineUpKind::Pair;
        $choices = $this->viewerLineUps->forViewer($viewer);
        $people = $request->query->getBoolean('people');

        $lineUps = array_slice($choices->ofKind($kind), 0, self::MAX_ROWS);
        $current = $request->query->getString('team');
        $estimates = $people ? [] : $this->resolveLineUpEstimates->forLineUps($viewer, $lineUps, $puzzleId);
        $fastest = self::fastest($estimates);

        $inFrame = $request->headers->get('Turbo-Frame') === self::FRAME_ID;

        $response = $this->render($inFrame ? 'insights/line_up/_chooser_frame.html.twig' : 'insights/line_up/chooser.html.twig', [
            'puzzle' => $puzzle,
            'kind' => $kind,
            'line_ups' => $lineUps,
            'estimates' => $estimates,
            'fastest' => $fastest,
            'current' => $current !== '' ? $current : $choices->defaultOf($kind)?->teamId,
            'people' => $people ? $this->viewerLineUps->peopleToChoose($viewer) : null,
            'in_frame' => $inFrame,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * The row labelled "fastest": the lowest ≈ time, only when at least two rows have one
     *
     * @param array<int, null|LineUpEstimate> $estimates
     */
    private static function fastest(array $estimates): null|int
    {
        $known = array_filter($estimates, static fn (null|LineUpEstimate $estimate): bool => $estimate !== null);

        if (count($known) < 2) {
            return null;
        }

        $fastest = null;

        foreach ($known as $index => $estimate) {
            if ($fastest === null || $estimate->predictedSeconds < $known[$fastest]->predictedSeconds) {
                $fastest = $index;
            }
        }

        return $fastest;
    }
}
