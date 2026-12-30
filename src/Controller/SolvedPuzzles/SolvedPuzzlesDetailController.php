<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\SolvedPuzzles;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Services\OpenLibraryList;
use SpeedPuzzling\Web\Services\ResolveSolvedRows;
use SpeedPuzzling\Web\Services\SolvedWindow;
use SpeedPuzzling\Web\Value\LibraryList;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class SolvedPuzzlesDetailController extends AbstractController
{
    public function __construct(
        readonly private OpenLibraryList $openLibraryList,
        readonly private TranslatorInterface $translator,
        readonly private SolvedWindow $solvedWindow,
        readonly private ResolveSolvedRows $resolveSolvedRows,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    #[Route(
        path: [
            'cs' => '/vyresene-puzzle/{playerId}',
            'en' => '/en/solved-puzzles/{playerId}',
            'es' => '/es/puzzles-resueltos/{playerId}',
            'ja' => '/ja/解決済みパズル/{playerId}',
            'fr' => '/fr/puzzles-resolus/{playerId}',
            'de' => '/de/geloeste-puzzles/{playerId}',
        ],
        name: 'solved_puzzles_detail',
    )]
    public function __invoke(Request $request, string $playerId): Response
    {
        try {
            $opened = $this->openLibraryList->of(LibraryList::Solved, $playerId);
        } catch (PlayerNotFound) {
            $this->addFlash('warning', $this->translator->trans('flashes.player_not_found'));
            return $this->redirectToRoute('msp_rating_ladder');
        }

        if ($opened->mayBeSeen === false) {
            return $this->render('solved_puzzles/private.html.twig', [
                'player' => $opened->owner,
                'collectionName' => $this->translator->trans('solved_puzzles.name'),
            ]);
        }

        $rows = $this->solvedWindow->rowsOf($opened, $request);

        return $this->render('solved_puzzles/detail.html.twig', [
            ...$this->resolveSolvedRows->templateParameters($opened->owner, $opened->viewer, $rows->items),
            ...$rows->templateParameters(),
        ], $rows->answer());
    }
}
