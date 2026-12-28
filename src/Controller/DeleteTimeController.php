<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Component\Security\Core\User\UserInterface;
use SpeedPuzzling\Web\Message\DeletePuzzleSolvingTime;
use SpeedPuzzling\Web\Query\GetEventResultClaims;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Value\EditTimeReturnContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class DeleteTimeController extends AbstractController
{
    public function __construct(
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        readonly private GetEventResultClaims $getEventResultClaims,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/smazat-cas/{timeId}',
            'en' => '/en/delete-time/{timeId}',
            'es' => '/es/eliminar-tiempo/{timeId}',
            'ja' => '/ja/時間削除/{timeId}',
            'fr' => '/fr/supprimer-temps/{timeId}',
            'de' => '/de/zeit-loeschen/{timeId}',
        ],
        name: 'delete_time',
        // Never a GET: a link, a prefetch or a crawler must not delete a result - every Delete is a form that asks first
        methods: ['POST'],
    )]
    public function __invoke(Request $request, #[CurrentUser] UserInterface $user, string $timeId): Response
    {
        // An imported event result is the event's: never deleted by a claimer, removed from their profile instead
        // (docs/features/event-results-import/README.md "Gates")
        if ($this->getEventResultClaims->context($timeId, null) !== null) {
            return $this->redirectToRoute('event_result_release', ['timeId' => $timeId]);
        }

        $context = EditTimeReturnContext::tryFrom($request->request->getString('context')) ?? EditTimeReturnContext::Profile;

        // Capture the puzzleId for the puzzle-detail context before the solving time is deleted.
        $solvedPuzzle = $context === EditTimeReturnContext::PuzzleDetail
            ? $this->getPlayerSolvedPuzzles->byTimeId($timeId)
            : null;

        $this->messageBus->dispatch(
            new DeletePuzzleSolvingTime($user->getUserIdentifier(), $timeId),
        );

        $this->addFlash('success', $this->translator->trans('flashes.time_deleted'));

        // From the window over a page, or from the menu of a row: the page stays
        $staysOnThePage = $request->headers->get('Turbo-Frame') === 'modal-frame' || $request->request->getBoolean('stay');

        if ($staysOnThePage && TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->render('delete-time_success_stream.html.twig');
        }

        if ($context === EditTimeReturnContext::PuzzleDetail) {
            return $this->redirectToRoute('puzzle_detail', ['puzzleId' => $solvedPuzzle->puzzleId]);
        }

        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        return $viewer === null
            ? $this->redirectToRoute('my_profile')
            : $this->redirectToRoute('player_results', ['playerId' => $viewer->playerId]);
    }
}
