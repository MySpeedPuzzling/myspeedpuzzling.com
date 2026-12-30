<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Services\OpenLibraryList;
use SpeedPuzzling\Web\Services\ResolveUnsolvedRows;
use SpeedPuzzling\Web\Services\UnsolvedWindow;
use SpeedPuzzling\Web\Value\LibraryList;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class UnsolvedPuzzlesDetailController extends AbstractController
{
    public function __construct(
        readonly private OpenLibraryList $openLibraryList,
        readonly private TranslatorInterface $translator,
        readonly private UnsolvedWindow $unsolvedWindow,
        readonly private ResolveUnsolvedRows $resolveUnsolvedRows,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    #[Route(
        path: [
            'cs' => '/neposlkadane-puzzle/{playerId}',
            'en' => '/en/unsolved-puzzles/{playerId}',
            'es' => '/es/puzzles-sin-resolver/{playerId}',
            'ja' => '/ja/未解決パズル/{playerId}',
            'fr' => '/fr/puzzles-non-resolus/{playerId}',
            'de' => '/de/ungeloeste-puzzles/{playerId}',
        ],
        name: 'unsolved_puzzles_detail',
    )]
    public function __invoke(Request $request, string $playerId): Response
    {
        try {
            $opened = $this->openLibraryList->of(LibraryList::Unsolved, $playerId);
        } catch (PlayerNotFound) {
            $this->addFlash('warning', $this->translator->trans('flashes.player_not_found'));
            return $this->redirectToRoute('msp_rating_ladder');
        }

        if ($opened->mayBeSeen === false) {
            return $this->render('unsolved_puzzles/private.html.twig', [
                'player' => $opened->owner,
                'collectionName' => $this->translator->trans('unsolved_puzzles.name'),
            ]);
        }

        $rows = $this->unsolvedWindow->rowsOf($opened, $request);

        return $this->render('unsolved_puzzles/detail.html.twig', [
            ...$this->resolveUnsolvedRows->templateParameters($opened->owner, $opened->viewer, $rows->items),
            ...$rows->templateParameters(),
        ], $rows->answer());
    }
}
