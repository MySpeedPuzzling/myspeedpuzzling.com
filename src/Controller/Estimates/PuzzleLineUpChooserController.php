<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Estimates;

use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Results\LineUpEstimate;
use SpeedPuzzling\Web\Services\Insights\ResolveLineUpEstimates;
use SpeedPuzzling\Web\Services\Insights\ViewerLineUps;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\EstimateCardRequest;
use SpeedPuzzling\Web\Value\LineUp;
use SpeedPuzzling\Web\Value\LineUpKind;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The line-up chooser of the puzzle page's card (docs/features/pair-team-predictions/README.md, "The chooser, one per
 * platform"): the viewer's line-ups of the tab's kind in the picker's order (D2), each with its own range for this
 * puzzle, the shown one ticked, the fastest labelled, "Choose people…" first - always in sight, also at the apps' medium
 * detent (D7: visible co-puzzlers with a pace; on the Pair tab each person is a pair row with its own range, on the Team
 * tab the people ticked make one team).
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
        readonly private PlatformDetector $platformDetector,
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
        $peopleView = $request->query->getBoolean('people');
        $teamId = $request->query->getString('team');
        // The line-up the card shows when it was built in "Choose people…" (no team id): its codes come along, so the
        // chooser lists it ticked instead of ticking the default (docs/features/pair-team-predictions/README.md D7)
        $codes = EstimateCardRequest::fromQuery($request->query->all()['with'] ?? null);
        // An archived one picked there is not among the choices either
        $shown = $codes !== [] ? $this->viewerLineUps->newLineUp($viewer, $codes) : $choices->archivedByTeamId($teamId);
        $shown = $shown !== null && $shown->kind() === $kind ? $shown : null;

        $people = null;
        $lineUps = array_slice($choices->ofKind($kind), 0, self::MAX_ROWS);

        if ($peopleView) {
            $people = $this->viewerLineUps->peopleToChoose($viewer);

            // Pair tab: each person is a pair of their own, with its own range - pick one (Jan 2026-12-12: ticking
            // several people under "Pair" means comparing pairs, never one team). Team tab: the people ticked are one team
            $lineUps = $kind === LineUpKind::Pair ? $this->viewerLineUps->pairsWith($viewer, $people) : [];
        } elseif ($shown !== null && self::indexOf($lineUps, $shown) === null) {
            array_unshift($lineUps, $shown);
        }

        if ($shown !== null) {
            $current = self::indexOf($lineUps, $shown);
        } else {
            $currentTeam = $teamId !== '' ? $choices->byTeamId($teamId) : $choices->defaultOf($kind);
            $current = $currentTeam !== null ? self::indexOf($lineUps, $currentTeam) : null;
        }

        $estimates = $lineUps !== [] ? $this->resolveLineUpEstimates->forLineUps($viewer, $lineUps, $puzzleId) : [];

        // One page, three containers: the web's sheet frame (rows re-render the card's frame), the apps' native sheet
        // (rows visit the puzzle page below) and the same sheet swapping between the list and "Choose people…" in place:
        // the apps' page wraps its content in the same frame, so that switch is a frame navigation - never a pushed
        // screen inside the sheet (Jan 2026-12-12)
        $frameRequest = $request->headers->get('Turbo-Frame') === self::FRAME_ID;
        $inFrame = $frameRequest && $this->platformDetector->isNativeApp() === false;

        $response = $this->render($inFrame ? 'insights/line_up/_chooser_frame.html.twig' : 'insights/line_up/chooser.html.twig', [
            'puzzle' => $puzzle,
            'kind' => $kind,
            'line_ups' => $lineUps,
            'estimates' => $estimates,
            'fastest' => self::fastest($estimates),
            'current' => $current,
            'people' => $people,
            'has_line_ups' => $choices->ofKind($kind) !== [],
            'shown_codes' => $shown !== null && $shown->isNew() ? EstimateCardRequest::join($shown->memberCodes()) : null,
            // with= codes of an existing team carry on as that team (a stale or hand-made URL; the card sends team=)
            'shown_team' => $shown !== null ? $shown->teamId : ($teamId !== '' ? $teamId : null),
            'in_frame' => $inFrame,
            // Reached from the list, which it took the place of - not a page opened on its own
            'is_step' => $frameRequest,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * @param list<LineUp> $lineUps
     */
    private static function indexOf(array $lineUps, LineUp $lineUp): null|int
    {
        foreach ($lineUps as $index => $candidate) {
            if ($candidate->guestCount === $lineUp->guestCount && $candidate->playerIds === $lineUp->playerIds) {
                return $index;
            }
        }

        return null;
    }

    /**
     * The row labelled "fastest": the lowest predicted time, only when at least two rows have one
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
