<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Services\RememberedPages;
use SpeedPuzzling\Web\Value\CommunityScope;
use SpeedPuzzling\Web\Value\PlayersDirectoryCriteria;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Browse all puzzlers" (docs/features/players-page/README.md, stream S5): the directory of the world or one country
 * with filters and sorts. The Players page's lists link here for their full version. Only the bare world page is
 * indexable; every query string is a noindex variant of it.
 */
final class PlayersDirectoryController extends AbstractController
{
    public function __construct(
        readonly private RememberedPages $rememberedPages,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/puzzleri/vsichni',
            'en' => '/en/puzzlers/all',
            'es' => '/es/jugadores/todos',
            'ja' => '/ja/プレイヤー/すべて',
            'fr' => '/fr/joueurs/tous',
            'de' => '/de/puzzler/alle',
        ],
        name: 'players_directory',
    )]
    public function __invoke(Request $request): Response
    {
        $asked = $this->rememberedPages->asked($request, 'players');
        $scope = CommunityScope::fromQuery($asked->query->get('scope'));
        $criteria = PlayersDirectoryCriteria::fromQuery($asked->query->all(), $scope);
        $address = ['scope' => $scope->queryValue(), ...$criteria->queryParameters()];

        return $this->render('players/directory.html.twig', [
            'scope' => $scope,
            'criteria' => $criteria,
            'remembered' => $this->rememberedPages->page(
                $request,
                $asked,
                'players',
                [...$address, 'limit' => null],
                $this->generateUrl('players_directory', array_filter($address, static fn (null|int|string $value): bool => $value !== null)),
                [$this->generateUrl('players_directory')],
            ),
        ]);
    }
}
