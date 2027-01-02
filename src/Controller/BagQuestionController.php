<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Services\PuzzleBoxes\BagQuestions;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "What did you solve?" for a puzzle picked from the list while the result form is open (bag_question_controller.js). Empty
 * for a puzzle that is not asked about.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class BagQuestionController extends AbstractController
{
    public function __construct(
        readonly private BagQuestions $bagQuestions,
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: '/{_locale}/bag-question/{puzzleId}',
        name: 'bag_question',
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $puzzleId): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();
        $this->secretPuzzleAccess->assertVisible($puzzleId);
        $editing = $request->query->getBoolean('editing');
        $question = $player === null ? null : $this->bagQuestions->forForm($this->getPuzzleOverview->byId($puzzleId), $player->playerId, editing: $editing);

        if ($question === null) {
            return new Response(status: Response::HTTP_NO_CONTENT);
        }

        return $this->render('bag_question/_question.html.twig', [
            'question' => $question,
            'new_bag_id' => $editing ? Uuid::uuid7()->toString() : null,
        ]);
    }
}
