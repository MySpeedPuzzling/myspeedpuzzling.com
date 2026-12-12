<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ResultSocial;

use SpeedPuzzling\Web\Query\GetReactableResult;
use SpeedPuzzling\Web\Query\GetResultReactions;
use SpeedPuzzling\Web\Services\ResultSocial\ReactionsVisibility;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Fresh counts for the reactions rows on screen (docs/features/home-feed/phase-3-reactions-share.md "Fresh counts"):
 * the apps' held Home list is never morphed, a web Back restores an old page - reactions_controller.js asks here and
 * updates count and state in place. Only ids that pass GetReactableResult for the viewer come back (a blocked owner's
 * or a hidden private player's result is silently left out); at most 30. With `by=1` also "Applauded by" as markup.
 */
final class ResultReactionCountsController extends AbstractController
{
    public const int MAX_IDS = 30;

    public function __construct(
        readonly private ReactionsVisibility $reactionsVisibility,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetReactableResult $getReactableResult,
        readonly private GetResultReactions $getResultReactions,
    ) {
    }

    #[Route(path: '/{_locale}/result-reactions/counts', name: 'result_social_counts', methods: ['GET'])]
    public function __invoke(Request $request): JsonResponse
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        // Opted out of applause (docs/features/home-feed/phase-4-comments.md): nothing to refresh, no statement
        if ($this->reactionsVisibility->forViewer() === false) {
            $response = new JsonResponse(['counts' => (object) []]);
            $response->headers->set('Cache-Control', 'private, no-store');
            $response->headers->set('X-Robots-Tag', 'noindex');

            return $response;
        }

        $ids = array_slice(array_values(array_filter(explode(',', $request->query->getString('ids')), static fn (string $id): bool => $id !== '')), 0, self::MAX_IDS);
        $visible = array_filter(
            $this->getReactableResult->forViewer($ids, $viewer?->playerId),
            static fn ($result): bool => $result->reactable,
        );

        $answer = [];
        // A page showing "Applauded by" (the result detail) asks for the line too (`by=1`): the same statement, and the
        // line comes back as the markup the page renders (phase-3-reactions-share.md "Applauded by")
        $withNames = $request->query->getString('by') === '1';

        if ($visible !== []) {
            foreach ($this->getResultReactions->countsFor(array_map(static fn ($result): string => $result->timeId, array_values($visible)), $viewer?->playerId, withNames: $withNames) as $timeId => $counts) {
                $answer[$timeId] = $counts->toArray();

                if ($withNames) {
                    $answer[$timeId]['by'] = trim($this->renderView('result_social/_applauded_by.html.twig', [
                        'time_id' => $timeId,
                        'by' => $counts->applaudedBy,
                    ]));
                }
            }
        }

        $response = new JsonResponse(['counts' => (object) $answer]);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
