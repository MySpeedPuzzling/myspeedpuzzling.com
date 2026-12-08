<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Gallery;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Query\GetPlayerGalleries;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Services\Gallery\GalleriesFeature;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A player's galleries (`player_galleries`, docs/features/galleries.md §3.2, §6.3): every album their profile's row
 * shows this viewer ("See all"). The profile's gates, before anything else is read (PlayerPhotosController): a player
 * hidden from the viewer (blocked) is not found (GetPlayerProfile::byId()), and so is a private player the viewer may
 * not see. A block the owner made is in GetPlayerProfile::byId()'s `hasProfileGalleries` and in the listing.
 * noindex.
 */
final class PlayerGalleriesController extends AbstractController
{
    public function __construct(
        readonly private GalleriesFeature $galleriesFeature,
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private GetPlayerGalleries $getPlayerGalleries,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/profil-hrace/{playerId}/galerie',
            'en' => '/en/player-profile/{playerId}/galleries',
            'es' => '/es/perfil-jugador/{playerId}/galerias',
            'ja' => '/ja/プレイヤー-プロフィール/{playerId}/ギャラリー',
            'fr' => '/fr/profil-joueur/{playerId}/galeries',
            'de' => '/de/spieler-profil/{playerId}/galerien',
        ],
        name: 'player_galleries',
        methods: ['GET'],
    )]
    public function __invoke(string $playerId): Response
    {
        if ($this->galleriesFeature->isEnabled() === false) {
            throw $this->createNotFoundException();
        }

        $player = $this->getPlayerProfile->byId($playerId);
        $viewer = $this->retrieveLoggedUserProfile->getProfile();
        $isOwner = $viewer?->playerId === $player->playerId;

        if ($player->isPrivate && $isOwner === false) {
            throw new PlayerNotFound();
        }

        $galleries = $player->hasProfileGalleries ? $this->getPlayerGalleries->onProfile($player->playerId) : [];

        $response = $this->render('gallery/player_galleries.html.twig', [
            'player' => $player,
            'galleries' => $galleries,
            'is_owner' => $isOwner,
        ]);
        $response->headers->set('X-Robots-Tag', 'noindex, follow');

        return $response;
    }
}
