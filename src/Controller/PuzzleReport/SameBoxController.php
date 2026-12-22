<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleReport;

use SpeedPuzzling\Web\Exceptions\InvalidPuzzleBox;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxAlreadyKnown;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\SuggestPuzzleBox;
use SpeedPuzzling\Web\Query\GetPuzzleBoxes;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\SearchPuzzle;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\SubmittedPuzzleBox;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * "Same box", the third tab of "Suggest changes" - a Turbo frame of its own, loaded when the tab is opened. A player's
 * answer is a suggestion, a moderator goes on to the prepared card.
 */
final class SameBoxController extends AbstractController
{
    public const string FRAME = 'same-box';

    private const int MAX_CANDIDATES = 30;

    public function __construct(
        private readonly GetPuzzleOverview $getPuzzleOverview,
        private readonly GetPuzzleBoxes $getPuzzleBoxes,
        private readonly SearchPuzzle $searchPuzzle,
        private readonly SecretPuzzleAccess $secretPuzzleAccess,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/puzzle/{puzzleId}/stejna-krabice',
            'en' => '/en/puzzle/{puzzleId}/same-box',
            'es' => '/es/puzzle/{puzzleId}/misma-caja',
            'ja' => '/ja/puzzle/{puzzleId}/same-box',
            'fr' => '/fr/puzzle/{puzzleId}/meme-boite',
            'de' => '/de/puzzle/{puzzleId}/gleiche-schachtel',
        ],
        name: 'puzzle_same_box',
        methods: ['GET', 'POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $puzzleId): Response
    {
        $this->secretPuzzleAccess->assertVisible($puzzleId, alsoWhileImageHidden: true);
        $puzzle = $this->getPuzzleOverview->byId($puzzleId);
        $picked = SubmittedPuzzleBox::puzzleIds($request);
        $error = null;

        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid('puzzle_same_box', $request->request->getString('_token')) === false) {
                throw $this->createAccessDeniedException();
            }

            try {
                return $this->suggest($request, $puzzle->puzzleId, $picked);
            } catch (InvalidPuzzleBox) {
                $error = 'puzzle_box.same_box.pick_one';
            } catch (PuzzleNotFound | PuzzleIsStillSecret) {
                $error = 'puzzle_box.same_box.not_available';
            } catch (PuzzleBoxAlreadyKnown $known) {
                $error = $known->boxName !== null ? 'puzzle_box.same_box.known_box' : 'puzzle_box.same_box.known_separate';
                $boxName = $known->boxName;
            }
        }

        $boxes = $this->getPuzzleBoxes->ofPuzzle($puzzle->puzzleId);
        $known = [$puzzle->puzzleId];

        foreach ($boxes as $box) {
            foreach ([...$box->puzzles, ...$box->wholes] as $member) {
                $known[] = $member->puzzleId;
            }
        }

        return $this->render('puzzle-report/same_box.html.twig', [
            'puzzle' => $puzzle,
            'puzzle_id' => $puzzle->puzzleId,
            'boxes' => $boxes,
            'candidates' => $this->candidates($puzzle, $picked, $known),
            'picked' => $picked,
            'error' => $error,
            'error_box' => $boxName ?? '',
        ], new Response(status: $error !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /**
     * @param list<string> $picked
     */
    private function suggest(Request $request, string $puzzleId, array $picked): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();
        $isModerator = $this->isGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS);
        $suggestionId = $this->messageBus->dispatch(new SuggestPuzzleBox($player->playerId, [$puzzleId, ...$picked], asModerator: $isModerator))->last(HandledStamp::class)?->getResult();

        if ($isModerator) {
            return $this->redirectToRoute('admin_puzzle_box_card', [
                'suggestionId' => $suggestionId,
                'return' => $this->generateUrl('puzzle_detail', ['puzzleId' => $puzzleId]),
            ], Response::HTTP_SEE_OTHER);
        }

        $message = $this->translator->trans('puzzle_box.same_box.sent');

        // Only from the frame: a full page needs the redirect (frontend.md, Turbo)
        if ($request->headers->get('Turbo-Frame') === self::FRAME && TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->render('puzzle-report/_stream.html.twig', ['puzzle_id' => $puzzleId, 'message' => $message, 'same_box_sent' => true]);
        }

        $this->addFlash('success', $message);

        return $this->redirectToRoute('puzzle_detail', ['puzzleId' => $puzzleId], Response::HTTP_SEE_OTHER);
    }

    /**
     * What was picked before a refusal, then the puzzles with the same barcode, those of the same brand first.
     *
     * @param list<string> $picked
     * @param list<string> $known
     * @return list<PuzzleOverview>
     */
    private function candidates(PuzzleOverview $puzzle, array $picked, array $known): array
    {
        $hidden = $this->secretPuzzleAccess->hiddenFromPlayerAmong($picked, $this->retrieveLoggedUserProfile->getProfile()?->playerId, alsoWhileImageHidden: true);
        $candidates = $this->getPuzzleOverview->byIds(array_values(array_filter($picked, static fn (string $id): bool => isset($hidden[$id]) === false)));
        $sameCode = [];

        foreach (array_filter(array_map(trim(...), explode(',', $puzzle->puzzleEan ?? ''))) as $ean) {
            foreach ($this->searchPuzzle->allByEan($ean) as $other) {
                $sameCode[$other->puzzleId] = $other;
            }
        }

        uasort($sameCode, static fn (PuzzleOverview $a, PuzzleOverview $b): int =>
            [$a->manufacturerId !== $puzzle->manufacturerId, $a->puzzleName] <=> [$b->manufacturerId !== $puzzle->manufacturerId, $b->puzzleName]);

        $all = array_diff_key([...$candidates, ...array_diff_key($sameCode, $candidates)], array_flip($known));

        return array_values(array_slice($all, 0, max(self::MAX_CANDIDATES, count($candidates))));
    }
}
