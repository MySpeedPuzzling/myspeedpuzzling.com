<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ResultComments;

use SpeedPuzzling\Web\Query\GetReactableResult;
use SpeedPuzzling\Web\Query\GetResultComments;
use SpeedPuzzling\Web\Services\ResultSocial\CommentsVisibility;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Fresh comment counts for the 💬 entries on screen (docs/features/home-feed/phase-4-comments.md "Fresh state"): only
 * ids that pass the gate for the viewer come back (others silently left out), at most 30; the number changes in its
 * reserved slot only - an entry that should appear or go waits for the next full render. Beside the numbers the
 * entries' "N new" as ready text ('' = none) and their accessible names ("Unread mark") - the script never pluralises.
 */
final class ResultCommentCountsController extends AbstractController
{
    public const int MAX_IDS = 30;

    public function __construct(
        readonly private CommentsVisibility $commentsVisibility,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetReactableResult $getReactableResult,
        readonly private GetResultComments $getResultComments,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(path: '/{_locale}/result-comments/counts', name: 'result_comments_counts', methods: ['GET'])]
    public function __invoke(Request $request): JsonResponse
    {
        if ($this->commentsVisibility->forViewer() === false) {
            throw $this->createNotFoundException();
        }

        $viewer = $this->retrieveLoggedUserProfile->getProfile();
        $ids = array_slice(array_values(array_filter(explode(',', $request->query->getString('ids')), static fn (string $id): bool => $id !== '')), 0, self::MAX_IDS);
        $visible = array_keys($this->getReactableResult->forViewer($ids, $viewer?->playerId));
        $answer = [];
        $unread = [];
        $labels = [];

        if ($visible !== []) {
            foreach ($this->getResultComments->summariesFor($visible, $viewer?->playerId, $viewer->isAdmin ?? false) as $timeId => $summary) {
                if ($summary->threadShown) {
                    $answer[$timeId] = $summary->count;
                    $unread[$timeId] = $summary->unread > 0 ? $this->translator->trans('result_comments.unread', ['%count%' => $summary->unread]) : '';
                    $labels[$timeId] = $this->label($summary->count, $summary->unread);
                }
            }
        }

        $response = new JsonResponse(['counts' => (object) $answer, 'unread' => (object) $unread, 'labels' => (object) $labels]);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }

    // The entry's accessible name, word for word as result_social/_comments_entry.html.twig builds it
    private function label(int $count, int $unread): string
    {
        if ($count === 0) {
            return $this->translator->trans('reactions.comments');
        }

        $label = $this->translator->trans('result_comments.entry_label', ['%count%' => $count]);

        if ($unread === 0) {
            return $label;
        }

        return $this->translator->trans('result_comments.entry_label_unread', [
            '%label%' => $label,
            '%unread%' => $this->translator->trans('result_comments.unread', ['%count%' => $unread]),
        ]);
    }
}
