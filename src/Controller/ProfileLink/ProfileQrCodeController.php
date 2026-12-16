<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ProfileLink;

use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Services\ProfileLink\ProfileLinkUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The QR code of a player's short link in the shared modal (docs/features/profile-link.md)
 */
final class ProfileQrCodeController extends AbstractController
{
    public function __construct(
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private ProfileLinkUrl $profileLinkUrl,
    ) {
    }

    #[Route(path: '/{_locale}/profile-qr-code/{playerId}', name: 'profile_qr_code', requirements: ['_locale' => 'cs|en|es|ja|fr|de'], methods: ['GET'])]
    public function __invoke(Request $request, string $playerId): Response
    {
        $player = $this->getPlayerProfile->byId($playerId);

        if ($request->headers->get('Turbo-Frame') !== 'modal-frame') {
            return $this->redirectToRoute('player_profile', ['playerId' => $player->playerId]);
        }

        $response = $this->render('profile_link/qr_code_modal.html.twig', [
            'player' => $player,
            'link' => $this->profileLinkUrl->of($player->playerId, $player->code),
        ]);
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
