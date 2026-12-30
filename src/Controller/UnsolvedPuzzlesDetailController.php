<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Services\ResolveUnsolvedRows;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\UnsolvedWindow;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class UnsolvedPuzzlesDetailController extends AbstractController
{
    public function __construct(
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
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
            $player = $this->getPlayerProfile->byId($playerId);
        } catch (PlayerNotFound) {
            $this->addFlash('warning', $this->translator->trans('flashes.player_not_found'));
            return $this->redirectToRoute('msp_rating_ladder');
        }

        $loggedPlayerProfile = $this->retrieveLoggedUserProfile->getProfile();
        $visibility = $player->unsolvedPuzzlesVisibility;
        $collectionName = $this->translator->trans('unsolved_puzzles.name');

        // Check visibility permissions
        if ($visibility !== CollectionVisibility::Public && $playerId !== $loggedPlayerProfile?->playerId) {
            return $this->render('unsolved_puzzles/private.html.twig', [
                'player' => $player,
                'collectionName' => $collectionName,
            ]);
        }

        $rows = $this->unsolvedWindow->rowsOf($player->playerId, $player->playerId === $loggedPlayerProfile?->playerId, $request);

        return $this->render('unsolved_puzzles/detail.html.twig', [
            ...$this->resolveUnsolvedRows->templateParameters($player, $loggedPlayerProfile, $rows->items),
            ...$rows->templateParameters(),
        ], $rows->answer());
    }
}
