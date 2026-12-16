<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ProfileLink;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Query\GetProfileCardFacts;
use SpeedPuzzling\Web\Services\GeneratePuzzleQrCode;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\ProfileLink\ProfileLinkUrl;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ProfileQrCodeImageController extends AbstractController
{
    public function __construct(
        readonly private GetProfileCardFacts $getProfileCardFacts,
        readonly private HiddenPlayers $hiddenPlayers,
        readonly private ProfileLinkUrl $profileLinkUrl,
        readonly private GeneratePuzzleQrCode $generatePuzzleQrCode,
    ) {
    }

    #[Route(
        path: '/profile-qr-code/{playerId}.png',
        name: 'profile_qr_code_image',
        requirements: ['playerId' => '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}'],
        defaults: [UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['GET'],
    )]
    public function __invoke(string $playerId): Response
    {
        if ($this->hiddenPlayers->isHidden($playerId)) {
            throw new PlayerNotFound();
        }

        $player = $this->getProfileCardFacts->byPlayerId($playerId);

        // Kept shortly: the player may change the code
        return new Response($this->generatePuzzleQrCode->generateForUrl($this->profileLinkUrl->of($player->playerId, $player->code)), Response::HTTP_OK, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, max-age=300',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
