<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Entity\ResultPhoto;
use SpeedPuzzling\Web\Exceptions\PuzzleResultNotFound;
use SpeedPuzzling\Web\Query\GetPuzzleResultDetail;
use SpeedPuzzling\Web\Query\GetRelayResultRound;
use SpeedPuzzling\Web\Query\GetResultComments;
use SpeedPuzzling\Web\Query\GetResultReactions;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\PuzzleResultAttempt;
use SpeedPuzzling\Web\Security\SuspiciousResultsVoter;
use SpeedPuzzling\Web\Services\ResultSocial\CommentsVisibility;
use SpeedPuzzling\Web\Services\ResultSocial\ReactionsVisibility;
use SpeedPuzzling\Web\Services\CustomFields\OwnCustomValuesOnResults;
use SpeedPuzzling\Web\Services\ResolveDifficultyTiers;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * One player's - or one exact pair's / team's - results on one puzzle, opened from one of its times.
 * A modal when opened into the global modal frame, a full (noindex) page otherwise.
 * See docs/features/puzzle-result-detail.md.
 */
final class PuzzleResultDetailController extends AbstractController
{
    public function __construct(
        readonly private GetPuzzleResultDetail $getPuzzleResultDetail,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private ResolveDifficultyTiers $resolveDifficultyTiers,
        readonly private OwnCustomValuesOnResults $ownCustomValuesOnResults,
        readonly private GetRelayResultRound $getRelayResultRound,
        readonly private GetResultReactions $getResultReactions,
        readonly private CommentsVisibility $commentsVisibility,
        readonly private GetResultComments $getResultComments,
        readonly private ReactionsVisibility $reactionsVisibility,
        readonly private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        #[Autowire(param: 'resultPhotos')]
        readonly private bool $resultPhotos,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/vysledek/{timeId}',
            'en' => '/en/result/{timeId}',
            'es' => '/es/resultado/{timeId}',
            'ja' => '/ja/結果/{timeId}',
            'fr' => '/fr/resultat/{timeId}',
            'de' => '/de/ergebnis/{timeId}',
        ],
        name: 'puzzle_result_detail',
        // Any uuid-shaped id, not only valid RFC 4122 versions (Requirement::UUID): the fixture times are not,
        // and the leaderboard links every one of its rows here
        requirements: ['timeId' => Requirement::UID_RFC4122],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $timeId): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        try {
            $result = $this->getPuzzleResultDetail->byTimeId($timeId, $viewer?->playerId);
        } catch (PuzzleResultNotFound $notFound) {
            // A relay team's result is no result of the puzzle (solo-and-relays.md §2) - it is ranked on its event's
            // round: every link reaching it (feeds, notifications, the claim screens) leads there. Asked only here, so
            // a found result costs nothing more
            return $this->relayResult($request, $timeId) ?? throw $notFound;
        }

        // Comments (not opted out, docs/features/home-feed/phase-4-comments.md "The thread on the result
        // detail"): one summaries statement for every attempt, the opened attempt's thread for a signed-in viewer - none
        // while comments are hidden from the viewer
        $commentSummaries = [];
        $commentThread = null;
        $focusComment = $request->query->getString('comment');
        $focusComment = Uuid::isValid($focusComment) ? strtolower($focusComment) : null;

        if ($this->commentsVisibility->forViewer()) {
            $commentSummaries = $this->getResultComments->summariesFor(
                array_map(static fn ($attempt): string => $attempt->timeId, $result->attempts),
                $viewer?->playerId,
                $viewer->isAdmin ?? false,
            );
            $focusSummary = $commentSummaries[strtolower($result->focusTimeId)] ?? null;

            if ($viewer !== null && $focusSummary !== null && $focusSummary->threadShown) {
                $commentThread = $this->getResultComments->thread($result->focusTimeId, $viewer->playerId, focusId: $focusComment);
            }
        }

        $template = $request->headers->get('Turbo-Frame') === 'modal-frame'
            ? 'puzzle_result/_modal.html.twig'
            : 'puzzle_result/detail.html.twig';

        $response = $this->render($template, [
            'result' => $result,
            // The signed-in viewer's own fields on the attempts they are on - theirs alone, whoever else is on the
            // result (docs/features/custom-fields.md). The service takes no player id: it can only be the viewer's.
            // Null for a guest, somebody else's result and a player without fields
            'own_field_values' => $this->ownCustomValuesOnResults->ofSignedInViewer($request, $result->attempts),
            // Members see the puzzle's difficulty on its image (null for everyone else)
            'difficulty_tiers' => $this->resolveDifficultyTiers->forViewer($viewer, [$result->puzzleId]),
            // A refused "Choose the round" inside the modal (ChooseSolvingTimeRoundController) - said next to the picker
            // Reactions per attempt (docs/features/home-feed/phase-3-reactions-share.md "Result detail"): one counts
            // statement for every attempt, with "Applauded by Anna and 3 others" folded in while applause is shown to the
            // viewer (phase-3-reactions-share.md "Applauded by")
            'reaction_counts' => $this->getResultReactions->countsFor(array_map(static fn ($attempt): string => $attempt->timeId, $result->attempts), $viewer?->playerId, withNames: $this->reactionsVisibility->forViewer()),
            'comment_summaries' => $commentSummaries,
            'comment_thread' => $commentThread,
            'comment_focus' => $focusComment ?? ($request->query->getString('focus') === 'comments' ? 'comments' : null),
            // "Needs verification" for whoever decides about times (docs/features/suspicious-time-review.md "On the result itself")
            'can_mark_time' => $viewer !== null && $this->canMarkTime($result->focusAttempt(), $viewer),
            // "Photo" on the viewer's own result (KeepResultPicturePhotoController)
            'max_photos' => $this->resultPhotos ? ResultPhoto::MAX_PHOTOS : 0,
            'round_choice_refusal' => match ($request->query->getString('round_choice')) {
                ChooseSolvingTimeRoundController::REFUSED_NOT_A_CANDIDATE => 'shared_round.flash.not_a_candidate',
                ChooseSolvingTimeRoundController::REFUSED_TRY_AGAIN => 'shared_round.flash.try_again',
                default => null,
            },
        ]);

        // Same URL, two bodies: a cache must never hand the modal to a full-page visit or the other way round
        $response->setVary('Turbo-Frame', false);

        return $response;
    }

    private function canMarkTime(null|PuzzleResultAttempt $attempt, PlayerProfile $viewer): bool
    {
        if (
            $attempt === null
            || $attempt->time === null
            || $attempt->suspicious
            || $this->isGranted(SuspiciousResultsVoter::REVIEW_SUSPICIOUS_TIMES) === false
        ) {
            return false;
        }

        // A private player's time is an admin's decision, also where the player lets this moderator see it. Asked only for
        // a moderator, so nobody else's window costs more
        return $viewer->isAdmin || $this->puzzleSolvingTimeRepository->get($attempt->timeId)->player?->isPrivate !== true;
    }

    private function relayResult(Request $request, string $timeId): null|Response
    {
        $relay = $this->getRelayResultRound->ofTime($timeId);

        if ($relay === null) {
            return null;
        }

        $roundUrl = $this->generateUrl('event_round_results', ['slug' => $relay->competitionSlug, 'roundSlug' => $relay->roundSlug]);

        if ($request->headers->get('Turbo-Frame') !== 'modal-frame') {
            return $this->redirect($roundUrl);
        }

        $response = $this->render('puzzle_result/_relay_modal.html.twig', [
            'relay' => $relay,
            'round_url' => $roundUrl,
        ]);
        $response->setVary('Turbo-Frame', false);

        return $response;
    }
}
