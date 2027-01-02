<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use SpeedPuzzling\Web\Entity\ResultPhoto;
use SpeedPuzzling\Web\Exceptions\PuzzleSolvingTimeNotFound;
use SpeedPuzzling\Web\Query\CountPlayerSolves;
use SpeedPuzzling\Web\Query\GetPlayerDuplicateCases;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetPlayerRatingRanking;
use SpeedPuzzling\Web\Query\GetPlayerSkill;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\GetSolvingTimePrediction;
use SpeedPuzzling\Web\Query\GetPuzzleDifficulty;
use SpeedPuzzling\Web\Query\GetRanking;
use SpeedPuzzling\Web\Query\HasUsedAppSince;
use SpeedPuzzling\Web\Query\HasVerifiedEmail;
use SpeedPuzzling\Web\Repository\ResultAutoRemovalRepository;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\SolvedPuzzleDetail;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\AddFormSameBox;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\MspRatingCalculator;
use SpeedPuzzling\Web\Services\PuzzleBoxes\BagQuestions;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PlayerSkillCalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleIntelligenceRecalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\RecapGroupPredictionCards;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\RecapPredictionCards;
use SpeedPuzzling\Web\Services\Recap\RecapBarcodeHint;
use SpeedPuzzling\Web\Services\Recap\RecapHeroBuilder;
use SpeedPuzzling\Web\Services\Recap\RecapTriesBuilder;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultCardPhoto;
use SpeedPuzzling\Web\Services\StopwatchTogether;
use SpeedPuzzling\Web\Value\RecapProgress;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class AddedTimeRecapController extends AbstractController
{
    /** The apps ask for a store rating only after this many results (docs/features/mobile-apps/review-prompt.md) */
    private const int REVIEW_PROMPT_RESULTS = 5;

    /** … and only once the player has used this app for this long (Jan 2026-12-29: a week or more, new users get used to it first) */
    private const string REVIEW_PROMPT_APP_AGE = '-14 days';

    public function __construct(
        readonly private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private GetPuzzleDifficulty $getPuzzleDifficulty,
        readonly private GetRanking $getRanking,
        readonly private GetPlayerSkill $getPlayerSkill,
        readonly private GetPlayerRatingRanking $getPlayerRatingRanking,
        readonly private MspRatingCalculator $mspRatingCalculator,
        readonly private PlayerSkillCalculator $playerSkillCalculator,
        readonly private GetSolvingTimePrediction $getSolvingTimePrediction,
        readonly private GetPlayerDuplicateCases $getPlayerDuplicateCases,
        readonly private ResultAutoRemovalRepository $autoRemovalRepository,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private ClockInterface $clock,
        readonly private ResultCardPhoto $resultCardPhoto,
        readonly private RecapPredictionCards $recapPredictionCards,
        readonly private RecapGroupPredictionCards $recapGroupPredictionCards,
        readonly private PlatformDetector $platformDetector,
        readonly private CountPlayerSolves $countPlayerSolves,
        readonly private HasUsedAppSince $hasUsedAppSince,
        readonly private HasVerifiedEmail $hasVerifiedEmail,
        readonly private RecapHeroBuilder $recapHeroBuilder,
        readonly private StopwatchTogether $stopwatchTogether,
        readonly private AddFormSameBox $addFormSameBox,
        readonly private RecapBarcodeHint $recapBarcodeHint,
        readonly private BagQuestions $bagQuestions,
        #[Autowire(param: 'resultPhotos')]
        readonly private bool $resultPhotos,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/cas-pridan/{timeId}',
            'en' => '/en/time-added/{timeId}',
            'es' => '/es/tiempo-anadido/{timeId}',
            'ja' => '/ja/時間追加済み/{timeId}',
            'fr' => '/fr/temps-ajoute/{timeId}',
            'de' => '/de/zeit-hinzugefuegt/{timeId}',
        ],
        name: 'added_time_recap',
    )]
    public function __invoke(
        Request $request,
        #[CurrentUser] UserInterface $user,
        string $timeId,
    ): Response {
        try {
            $solvingPuzzle = $this->getPlayerSolvedPuzzles->byTimeId($timeId);
        } catch (PuzzleSolvingTimeNotFound $exception) {
            // A copy removed automatically lives on as the copy that was kept (docs/features/duplicate-results.md)
            $keptTimeId = $this->autoRemovalRepository->findKeptTimeIdOf($timeId);

            if ($keptTimeId === null) {
                throw $exception;
            }

            // Temporary: Undo brings the removed id back, so no cache may remember the redirect for good
            return $this->redirectToRoute('added_time_recap', ['timeId' => $keptTimeId], Response::HTTP_FOUND);
        }

        $player = $this->getPlayerProfile->byId($solvingPuzzle->playerId);
        $viewer = $this->retrieveLoggedUserProfile->getProfile();
        $viewerIsMember = $viewer?->activeMembership === true;

        $isTimedSolo = $solvingPuzzle->players === null && $solvingPuzzle->time !== null;
        $puzzleDifficulty = $this->getPuzzleDifficulty->byPuzzleId($solvingPuzzle->puzzleId);

        $timePrediction = null;
        $ranking = null;
        $puzzleHistory = [];

        // The progress card's competition line - MSP Rating and skill tier exist for some piece counts only (500 today),
        // and are members-only; free players get one locked line instead
        $hasRating = in_array($solvingPuzzle->piecesCount, PuzzleIntelligenceRecalculator::RATING_PIECES_COUNTS, true);
        $hasSkillTier = in_array($solvingPuzzle->piecesCount, PuzzleIntelligenceRecalculator::SKILL_PIECES_COUNTS, true);
        $rating = null;
        $ratingProgress = null;
        $playerSkill = null;
        $skillQualifyingCount = null;

        if ($isTimedSolo && !$player->timePredictionsOptedOut) {
            // What was predicted for this solve, stored when it was added - computing it now would see the
            // new time already folded into the baseline and difficulty
            $timePrediction = $this->getSolvingTimePrediction->resultForTime($timeId);
        }

        // The members' prediction card. The whole of it (basis, "Why?" facts = the player's earlier times and dates, the
        // next try) for the player and for an admin (who must see what the player saw); another member sees the time,
        // our prediction and the bar only - and nothing of a player whose profile is hidden from them or who keeps
        // out of the rankings (docs/features/insights/prediction-feel.md)
        $viewerIsOwner = $viewer !== null && $viewer->playerId === $solvingPuzzle->playerId;
        $fullPredictionCard = $viewerIsOwner || $this->isGranted(AdminAccessVoter::ADMIN_ACCESS);
        $predictionHidden = !$fullPredictionCard && ($player->isPrivate || $player->rankingOptedOut);

        // The same people see nothing of where the player stands (MSP Rating, skill tier)
        if ($predictionHidden) {
            $hasRating = false;
            $hasSkillTier = false;
        }

        $predictionCard = $timePrediction !== null && $viewerIsMember && !$predictionHidden
            ? $this->recapPredictionCards->forSolve($solvingPuzzle, $timePrediction, full: $fullPredictionCard, withNextTry: $viewerIsOwner)
            : null;

        // A pair/team result (D6, docs/features/pair-team-predictions/README.md): what was predicted for it (frozen when it
        // was added) and the line-up's next try together. Members of MSP only, like the solo card; the whole card for a
        // member of the line-up (or an admin), the prediction with a neutral headline for anybody else - and nothing of a
        // line-up with a member whose profile is hidden from the viewer or who keeps out of the rankings. The viewer's own
        // "time predictions off" decides (D8: a partner's switch is about what that partner sees)
        $isTimedGroup = $solvingPuzzle->players !== null && $solvingPuzzle->time !== null;
        $groupPredictionCard = null;
        $groupPredictionHidden = false;

        if ($isTimedGroup && $viewer !== null && $viewerIsMember) {
            $fullGroupCard = $solvingPuzzle->isOwnedBy($viewer->playerId) || $this->isGranted(AdminAccessVoter::ADMIN_ACCESS);
            $groupPredictionHidden = !$fullGroupCard && self::lineUpKeepsPredictionsPrivate($solvingPuzzle, $player);

            if (!$groupPredictionHidden && !$viewer->timePredictionsOptedOut) {
                $groupPredictionCard = $this->recapGroupPredictionCards->forSolve($solvingPuzzle, $viewer, full: $fullGroupCard);
            }
        }

        if ($isTimedSolo && !$player->rankingOptedOut) {
            $ranking = $this->getRanking->ofPuzzleForPlayer($solvingPuzzle->puzzleId, $solvingPuzzle->playerId);

            $puzzleHistory = $this->getPlayerSolvedPuzzles->soloByPlayerIdAndPuzzleId(
                $solvingPuzzle->playerId,
                $solvingPuzzle->puzzleId,
            );

            if ($viewerIsMember && $hasSkillTier) {
                $playerSkill = $this->getPlayerSkill->byPlayerIdAndPiecesCount(
                    $solvingPuzzle->playerId,
                    $solvingPuzzle->piecesCount,
                );

                if ($playerSkill === null) {
                    $skillQualifyingCount = $this->playerSkillCalculator->qualifyingPuzzlesCount(
                        $solvingPuzzle->playerId,
                        $solvingPuzzle->piecesCount,
                    );
                }
            }

            if ($viewerIsMember && $hasRating) {
                $rating = $this->getPlayerRatingRanking->allForPlayer($solvingPuzzle->playerId)[$solvingPuzzle->piecesCount] ?? null;

                if ($rating === null) {
                    $ratingProgress = $this->mspRatingCalculator->qualificationProgress(
                        $solvingPuzzle->playerId,
                        $solvingPuzzle->piecesCount,
                    );
                }
            }
        }

        // Saved twice? The detection right after the save already stored it (docs/features/duplicate-results.md)
        $duplicates = $viewer !== null ? $this->getPlayerDuplicateCases->openOfTime($viewer->playerId, $timeId) : [];

        // The card of whoever may edit the result shows its cover, switched on or not (docs/features/result-photos.md §4)
        $cardForEditor = $solvingPuzzle->isEditableBy($viewer?->playerId);
        $picture = $this->resultCardPhoto->pathFor($solvingPuzzle, $cardForEditor);

        $celebrate = $solvingPuzzle->trackedAt !== null && RecapProgress::isFresh($solvingPuzzle->trackedAt, $this->clock->now());

        $viewerTookPart = $solvingPuzzle->isOwnedBy($viewer?->playerId);
        $isNewcomer = $viewer !== null && $viewerIsOwner && $solvingPuzzle->players === null && count($puzzleHistory) < 2 && !$this->countPlayerSolves->hasAnotherResult($viewer->playerId, $solvingPuzzle->timeId);
        $hero = $this->recapHeroBuilder->build($solvingPuzzle, $ranking, $puzzleHistory, $viewerTookPart, $isNewcomer, saysWhoElse: $celebrate && $viewerIsOwner && $solvingPuzzle->isFromStopwatch && $this->stopwatchTogether->isOn());
        $solvedOn = $solvingPuzzle->finishedAt ?? $solvingPuzzle->trackedAt;

        // One bag of a big puzzle: how far its player is, and the next bag (docs/features/bag-question.md)
        $bags = $viewerIsOwner && !$solvingPuzzle->isUnfinished() ? $this->bagQuestions->afterResultOn($solvingPuzzle->puzzleId, $viewer->playerId) : null;

        // "Add the next puzzle" (docs/features/multi-box/README.md)
        $boxAsksForNext = $viewerIsOwner && $bags === null && $this->addFormSameBox->asksForNext($request, $solvingPuzzle->puzzleId);

        // The store's own rating window in the apps: the solver with a verified e-mail, right after a save, with enough
        // results, after a while with the app, and not while the page asks something itself - never depending on how the
        // result went. The phone decides the rest (docs/features/mobile-apps/review-prompt.md)
        $askForReview = $celebrate
            && $viewerIsOwner
            && $duplicates === []
            && !$boxAsksForNext
            && $bags === null
            && $this->platformDetector->hasBridgeComponent('review-prompt')
            && $this->hasUsedAppSince->check($viewer->playerId, $this->platformDetector->detect(), $this->clock->now()->modify(self::REVIEW_PROMPT_APP_AGE))
            && $this->hasVerifiedEmail->check($viewer->playerId)
            && $this->countPlayerSolves->hasAtLeast($viewer->playerId, self::REVIEW_PROMPT_RESULTS);

        return $this->render('added_time_recap.html.twig', [
            'ask_for_review' => $askForReview,
            // A new puzzle said to share a box
            'box_asks_for_next' => $boxAsksForNext,
            'bags' => $bags,
            'barcode_hint' => $this->recapBarcodeHint->forResult($solvingPuzzle, $viewer?->playerId, $boxAsksForNext),
            'duplicates' => $duplicates,
            'viewer_player_id' => $viewer?->playerId,
            'viewer_is_member' => $viewerIsMember,
            'solved_puzzle' => $solvingPuzzle,
            // The picture on top: the photo for whoever may edit the result, switched on for others or not, else the box
            'picture' => $picture,
            'picture_is_photo' => $picture !== null && $picture === $solvingPuzzle->finishedPuzzlePhoto,
            'can_edit' => $cardForEditor,
            // "Add your photo" keeps it through the picture editor's upload
            'max_photos' => $this->resultPhotos ? ResultPhoto::MAX_PHOTOS : 0,
            'hero' => $hero,
            'tries' => RecapTriesBuilder::build($puzzleHistory, $solvingPuzzle->timeId),
            'solved_on' => $solvedOn,
            'puzzle_difficulty' => $puzzleDifficulty,
            'time_prediction' => $timePrediction,
            'prediction_card' => $predictionCard,
            'prediction_hidden' => $predictionHidden,
            'player' => $player,
            'is_timed_solo' => $isTimedSolo,
            'is_timed_group' => $isTimedGroup,
            'group_prediction_card' => $groupPredictionCard,
            'group_prediction_hidden' => $groupPredictionHidden,
            'ranking' => $ranking,
            'has_rating' => $hasRating,
            'has_skill_tier' => $hasSkillTier,
            'player_skill' => $playerSkill,
            'skill_qualifying_count' => $skillQualifyingCount,
            'skill_minimum' => PlayerSkillCalculator::MINIMUM_QUALIFYING_PUZZLES,
            'rating' => $rating,
            'rating_progress' => $ratingProgress,
            'celebrate' => $celebrate,
        ]);
    }

    /**
     * Anybody outside the line-up sees nothing of its prediction when one of its people is private to them (the tracker:
     * their own flag, like the solo card; the others: PrivateProfileAccess, already applied by the query) or keeps out of
     * the rankings
     */
    private static function lineUpKeepsPredictionsPrivate(SolvedPuzzleDetail $solve, PlayerProfile $tracker): bool
    {
        if ($tracker->isPrivate || $tracker->rankingOptedOut) {
            return true;
        }

        foreach ($solve->players ?? [] as $puzzler) {
            if ($puzzler->isPrivate || $puzzler->rankingOptedOut) {
                return true;
            }
        }

        return false;
    }
}
