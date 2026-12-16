<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ProfileLink;

use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Services\GeneratePuzzleQrCode;
use SpeedPuzzling\Web\Services\ProfileLink\ProfileLinkUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ProfileQrCodeImageController extends AbstractController
{
    public function __construct(
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private ProfileLinkUrl $profileLinkUrl,
        readonly private GeneratePuzzleQrCode $generatePuzzleQrCode,
    ) {
    }

    #[Route(path: '/profile-qr-code/{playerId}.png', name: 'profile_qr_code_image', methods: ['GET'])]
    public function __invoke(string $playerId): Response
    {
        $player = $this->getPlayerProfile->byId($playerId);

        // Kept shortly: the player may change the code
        return new Response($this->generatePuzzleQrCode->generateForUrl($this->profileLinkUrl->of($player->playerId, $player->code)), Response::HTTP_OK, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, max-age=300',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
