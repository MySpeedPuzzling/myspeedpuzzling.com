<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\LendBorrow;

use SpeedPuzzling\Web\Exceptions\LentPuzzleNotFound;
use SpeedPuzzling\Web\Message\ReturnLoansOfBox;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Repository\LentPuzzleRepository;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * "Return all 4 from the box" next to "Return" of one loan (docs/features/multi-box/README.md "As built: part 8"). Free like every return.
 */
final class ReturnBoxController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private LentPuzzleRepository $lentPuzzleRepository,
        readonly private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/vratit-krabici/{lentPuzzleId}',
            'en' => '/en/return-box/{lentPuzzleId}',
            'es' => '/es/devolver-caja/{lentPuzzleId}',
            'ja' => '/ja/return-box/{lentPuzzleId}',
            'fr' => '/fr/retourner-boite/{lentPuzzleId}',
            'de' => '/de/schachtel-zurueckgeben/{lentPuzzleId}',
        ],
        name: 'return_box',
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $lentPuzzleId): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();
        assert($player !== null);

        $count = $request->request->getInt('count');
        $puzzleId = null;
        // Before they are gone: the message names the person when the line did
        $statuses = $this->getUserPuzzleStatuses->byPlayerId($player->playerId);
        $person = ($statuses->loansTogether[strtolower($lentPuzzleId)] ?? null)?->person;
        $mine = in_array(strtolower($lentPuzzleId), $statuses->lentPuzzleIds, true);

        try {
            $puzzleId = $this->lentPuzzleRepository->get($lentPuzzleId)->puzzle->id->toString();
            $this->messageBus->dispatch(new ReturnLoansOfBox($player->playerId, $lentPuzzleId, $count));
        } catch (LentPuzzleNotFound) {
            // A page from before one of them was passed on or returned (a second tap too): said, and it shows what there is now
            $this->addFlash('warning', $this->translator->trans('lend_borrow.box.not_returned'));

            return $this->answer($request, $player->playerId, $puzzleId);
        }

        $this->addFlash('success', $this->translator->trans(
            match (true) {
                $person === null => 'puzzle_selection.lend_borrow.return.done',
                $mine => 'lend_borrow.box.done_by',
                default => 'lend_borrow.box.done_to',
            },
            ['%count%' => $count, '%name%' => $person],
        ));

        return $this->answer($request, $player->playerId, $puzzleId);
    }

    /**
     * Several cards change and some may leave: the page is drawn again
     */
    private function answer(Request $request, string $playerId, null|string $puzzleId): Response
    {
        if ($request->getPreferredFormat() === TurboBundle::STREAM_FORMAT) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->render('collections/_refresh_stream.html.twig');
        }

        return $puzzleId === null
            ? $this->redirectToRoute('lend_borrow_list_detail', ['playerId' => $playerId])
            : $this->redirectToRoute('puzzle_detail', ['puzzleId' => $puzzleId]);
    }
}
