<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Settings;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetApiUsage;
use SpeedPuzzling\Web\Query\GetPlayerOAuth2Consents;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Settings → Sign-in and security → Apps connected to your account (docs/features/settings.md): the applications the
 * player allowed into their account, each with Revoke.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ConnectedAppsSettingsController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPlayerOAuth2Consents $getPlayerOAuth2Consents,
        readonly private GetApiUsage $getApiUsage,
        readonly private ClockInterface $clock,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/nastaveni/pripojene-aplikace',
            'en' => '/en/settings/connected-apps',
            'es' => '/es/ajustes/aplicaciones-conectadas',
            'ja' => '/ja/設定/連携アプリ',
            'fr' => '/fr/parametres/applications-connectees',
            'de' => '/de/einstellungen/verbundene-apps',
        ],
        name: 'settings_connected_apps',
        methods: ['GET'],
    )]
    public function __invoke(): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('my_profile');
        }

        return $this->render('settings/connected_apps.html.twig', [
            'oauth2_consents' => $this->getPlayerOAuth2Consents->byPlayerId($player->playerId),
            'api_usage' => $this->getApiUsage->recentForPlayer($player->playerId, [], $this->clock->now()),
        ]);
    }
}
