<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Settings;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetApiUsage;
use SpeedPuzzling\Web\Query\GetOAuth2ClientRequests;
use SpeedPuzzling\Web\Query\GetPlayerPersonalAccessTokens;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Settings → For developers (docs/features/settings.md): Personal Access Tokens and the player's own OAuth2 applications.
 * The applications a player allowed into their account are everybody's business - Sign-in and security lists them.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class DeveloperSettingsController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPlayerPersonalAccessTokens $getPlayerPersonalAccessTokens,
        readonly private GetOAuth2ClientRequests $getOAuth2ClientRequests,
        readonly private GetApiUsage $getApiUsage,
        readonly private ClockInterface $clock,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/nastaveni/pro-vyvojare',
            'en' => '/en/settings/developers',
            'es' => '/es/ajustes/desarrolladores',
            'ja' => '/ja/設定/開発者向け',
            'fr' => '/fr/parametres/developpeurs',
            'de' => '/de/einstellungen/entwickler',
        ],
        name: 'settings_developers',
        methods: ['GET'],
    )]
    public function __invoke(): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('my_profile');
        }

        $applications = $this->getOAuth2ClientRequests->byPlayerId($player->playerId);
        $ownClientIdentifiers = array_values(array_filter(array_map(
            static fn ($application): null|string => $application->clientIdentifier,
            $applications,
        )));

        return $this->render('settings/developers.html.twig', [
            'player' => $player,
            'personal_access_tokens' => $this->getPlayerPersonalAccessTokens->byPlayerId($player->playerId),
            'my_applications' => $applications,
            'api_usage' => $this->getApiUsage->recentForPlayer($player->playerId, $ownClientIdentifiers, $this->clock->now()),
        ]);
    }
}
