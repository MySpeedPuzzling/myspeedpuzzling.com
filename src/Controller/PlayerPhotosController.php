<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetSharedResultPhotos;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Results\SharedResultPhotoGroup;
use SpeedPuzzling\Web\Value\SharedResultPhotosPage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A player's "Photos" (docs/features/result-photos.md "As built: phase 3"), one URL for two answers like
 * PuzzlePhotosController: the profile's lazy strip (`Turbo-Frame: result-photos-strip`) and the "See all" grid (paged,
 * noindex). The profile's gates: a player hidden from the viewer (blocked) is not found (GetPlayerProfile::byId()), and so
 * is a private player the viewer may not see - the profile shows them masked, without photos, so there is nothing to
 * open (and the page would name them).
 */
final class PlayerPhotosController extends AbstractController
{
    public function __construct(
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private GetSharedResultPhotos $getSharedResultPhotos,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/profil-hrace/{playerId}/fotky',
            'en' => '/en/player-profile/{playerId}/photos',
            'es' => '/es/perfil-jugador/{playerId}/fotos',
            'ja' => '/ja/プレイヤー-プロフィール/{playerId}/写真',
            'fr' => '/fr/profil-joueur/{playerId}/photos',
            'de' => '/de/spieler-profil/{playerId}/fotos',
        ],
        name: 'player_photos',
        methods: ['GET'],
    )]
    public function __invoke(string $playerId, Request $request): Response
    {
        try {
            $player = $this->getPlayerProfile->byId($playerId);
            $viewer = $this->retrieveLoggedUserProfile->getProfile();

            if ($player->isPrivate && $viewer?->playerId !== $player->playerId) {
                throw new PlayerNotFound();
            }
        } catch (NotFoundHttpException $exception) {
            if ($request->headers->get('Turbo-Frame') !== SharedResultPhotosPage::STRIP_FRAME_ID) {
                throw $exception;
            }

            // Gone since the page was drawn: an empty frame, never Turbo's "Content missing" in the strip
            $response = new Response('<turbo-frame id="' . SharedResultPhotosPage::STRIP_FRAME_ID . '"></turbo-frame>', Response::HTTP_NOT_FOUND);
            $response->setVary('Turbo-Frame', false);

            return $response;
        }

        $summary = $this->getSharedResultPhotos->summaryOfPlayer($player->playerId);

        if ($request->headers->get('Turbo-Frame') === SharedResultPhotosPage::STRIP_FRAME_ID) {
            $response = $this->render('result_photos/_strip_frame.html.twig', [
                'groups' => SharedResultPhotoGroup::group($this->getSharedResultPhotos->ofPlayer($player->playerId, SharedResultPhotosPage::STRIP_LIMIT)),
                'summary' => $summary,
                'see_all_url' => $this->generateUrl('player_photos', ['playerId' => $player->playerId]),
                'show_player' => false,
            ]);
        } else {
            $page = SharedResultPhotosPage::fromRequest($request->query->get('page'), $summary->count);

            $response = $this->render('result_photos/grid.html.twig', [
                'kind' => 'player',
                'puzzle' => null,
                'player' => $player,
                'summary' => $summary,
                'page' => $page,
                'groups' => $summary->hasAny()
                    ? SharedResultPhotoGroup::group($this->getSharedResultPhotos->ofPlayer($player->playerId, SharedResultPhotosPage::PAGE_SIZE, $page->offset()))
                    : [],
            ]);
        }

        // Same URL, two bodies: a cache must never hand the frame to a full-page visit or the other way round
        $response->setVary('Turbo-Frame', false);

        return $response;
    }
}
