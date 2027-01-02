<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Estimates;

use SpeedPuzzling\Web\Results\LineUpEstimate;
use SpeedPuzzling\Web\Results\PersonalEstimate;
use SpeedPuzzling\Web\Services\Insights\ResolveLineUpEstimates;
use SpeedPuzzling\Web\Services\Insights\ResolvePersonalEstimates;
use SpeedPuzzling\Web\Services\Insights\ViewerLineUps;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\LineUp;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Estimates for" (docs/features/pair-team-predictions/README.md D4): Solo and each of the viewer's line-ups - with a
 * puzzle (`?puzzle=`, a list line's sheet) each with its own range for it - the current one ticked; choosing one
 * stores it (ChangeEstimatesLineUpController) and the list shows that line-up's times.
 *
 * The first MAX_ROWS of the picker's order, the rest behind "Show all your pairs and teams (N)": `?all=1` swaps every one
 * of them into the same place, with a field to find a person and without times (a puzzle's range for hundreds of line-ups
 * was never measured). `?people=1` is "Choose people…": one tick list for a pair or a team (ViewerLineUps::peopleToChoose()).
 * `?from=` on the way back names the row that was tapped.
 *
 * The apps open it as a native sheet (NativePathConfiguration::PREDICTION_SHEET_ROUTES; choosing answers
 * /refresh_historical_location, the list below reloads); the web loads it into a frame - the line-up sheet from the
 * lists' "Estimates for" control, or the estimate sheet's own section under a tapped line.
 */
final class EstimatesForController extends AbstractController
{
    /** The line-up sheet's frame (a list's "Estimates for" control) */
    public const string FRAME_ID = 'estimates-for';

    /** The estimate sheet's own section under a tapped list line */
    public const string SHEET_FRAME_ID = 'estimate-sheet-choices';

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private ViewerLineUps $viewerLineUps,
        readonly private ResolvePersonalEstimates $resolvePersonalEstimates,
        readonly private ResolveLineUpEstimates $resolveLineUpEstimates,
        readonly private PlatformDetector $platformDetector,
    ) {
    }

    #[Route(path: '/{_locale}/estimates-for', name: 'estimates_for', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null || $viewer->activeMembership === false || $viewer->timePredictionsOptedOut) {
            throw $this->createNotFoundException();
        }

        $puzzleId = $request->query->getString('puzzle');
        $puzzleId = $puzzleId !== '' ? $puzzleId : null;

        if ($puzzleId !== null) {
            $this->secretPuzzleAccess->assertVisible($puzzleId);
        }

        $choices = $this->viewerLineUps->forViewer($viewer);
        $current = $viewer->estimatesLineUp;
        /** @var list<LineUp> $lineUps */
        $lineUps = $choices->lineUps;
        $count = count($lineUps);
        $people = $request->query->getBoolean('people') ? $this->viewerLineUps->peopleToChoose($viewer) : null;
        $all = $people === null && $request->query->getBoolean('all');

        // A row for "Show all" in the place of a single one more would save nothing
        if ($all === false && $count > PuzzleLineUpChooserController::MAX_ROWS + 1) {
            $lineUps = array_slice($lineUps, 0, PuzzleLineUpChooserController::MAX_ROWS);
        }

        // The stored one is always offered, even when it is archived, further down the order or chosen people who have not
        // solved together yet (no team, so not one of the pairs and teams counted) - right under "Just me", so that the list
        // never opens without its tick in sight
        if ($current !== null && !in_array($current->teamId, array_map(static fn (LineUp $lineUp): null|string => $lineUp->teamId, $lineUps), true)) {
            array_unshift($lineUps, $current);
            $count += $current->teamId !== null && $choices->byTeamId($current->teamId) === null ? 1 : 0;
        }

        $offered = count(array_filter($lineUps, static fn (LineUp $lineUp): bool => $lineUp->teamId !== null));

        /** @var null|PersonalEstimate $soloEstimate */
        $soloEstimate = null;
        /** @var array<int, null|LineUpEstimate> $estimates */
        $estimates = [];

        if ($puzzleId !== null && $all === false && $people === null) {
            $soloEstimate = $this->resolvePersonalEstimates->forViewer($viewer, [$puzzleId])?->of($puzzleId);
            $estimates = $this->resolveLineUpEstimates->forLineUps($viewer, $lineUps, $puzzleId);
        }

        $frame = $request->headers->get('Turbo-Frame');
        // The apps' native sheet swaps the list and all of them in place, in the same frame of its own page
        $inFrame = $frame === self::SHEET_FRAME_ID || ($frame === self::FRAME_ID && $this->platformDetector->isNativeApp() === false);
        $return = ReturnUrl::tryFrom($request->query->getString('return'));

        $response = $this->render($inFrame ? 'insights/line_up/_estimates_for_frame.html.twig' : 'insights/line_up/estimates_for.html.twig', [
            'line_ups' => $lineUps,
            'current' => $current,
            'puzzle_id' => $puzzleId,
            'solo_estimate' => $soloEstimate,
            'estimates' => $estimates,
            'return_path' => $return?->path,
            'in_frame' => $inFrame,
            'frame_id' => $inFrame ? $frame : self::FRAME_ID,
            'all' => $all,
            'count' => $count,
            'more' => $count > $offered,
            'people' => $people,
            'from' => $request->query->getString('from'),
            // Reached from the list, whose place it took - not a page opened on its own
            'is_step' => $frame !== null,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
