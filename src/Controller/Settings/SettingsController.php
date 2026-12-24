<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Settings;

use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\FormData\FeatureSwitchesFormData;
use SpeedPuzzling\Web\Query\GetPlayerReviewCounts;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\Xp\XpFeatureGate;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Settings (docs/features/settings.md): the short list everything else opens from - the profile card, Privacy, Features,
 * Notifications, Sign-in and security; then the rarely needed ones. Each row says how it is set now. What waits for the
 * player (results to check, an address that bounces or is not confirmed) stands on top, only while it is true.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class SettingsController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private XpFeatureGate $xpFeatureGate,
        readonly private GetPlayerReviewCounts $getPlayerReviewCounts,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/nastaveni',
            'en' => '/en/settings',
            'es' => '/es/ajustes',
            'ja' => '/ja/設定',
            'fr' => '/fr/parametres',
            'de' => '/de/einstellungen',
        ],
        name: 'settings',
        methods: ['GET'],
    )]
    public function __invoke(#[CurrentUser] UserAccount $user): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('my_profile');
        }

        return $this->render('settings/index.html.twig', [
            'player' => $player,
            'account_email' => $user->email,
            'account_email_verified' => $user->emailVerifiedAt !== null,
            'results_to_check' => $this->getPlayerReviewCounts->forPlayer($player->playerId)->waiting(),
            'features_off' => FeatureSwitchesFormData::fromPlayerProfile($player)
                ->switchedOff($this->xpFeatureGate->isVisibleFor($player)),
        ]);
    }
}
