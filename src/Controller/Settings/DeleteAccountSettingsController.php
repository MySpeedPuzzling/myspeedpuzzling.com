<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Settings;

use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Query\GetLivingStoreSubscription;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Settings → Delete account (docs/features/account-deletion.md): step one of the two-step deletion. Nothing is deleted
 * from here - the button only e-mails the link that opens the last-chance page, so the mailbox is the second factor.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class DeleteAccountSettingsController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetLivingStoreSubscription $getLivingStoreSubscription,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/nastaveni/smazat-ucet',
            'en' => '/en/settings/delete-account',
            'es' => '/es/ajustes/eliminar-cuenta',
            'ja' => '/ja/設定/アカウント削除',
            'fr' => '/fr/parametres/supprimer-compte',
            'de' => '/de/einstellungen/konto-loeschen',
        ],
        name: 'settings_delete_account',
        methods: ['GET'],
    )]
    public function __invoke(#[CurrentUser] UserAccount $user): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('my_profile');
        }

        return $this->render('settings/delete_account.html.twig', [
            'player' => $player,
            'account_email' => $user->email,
            // A store keeps billing until the player cancels there (H §17)
            'living_store_subscription' => $this->getLivingStoreSubscription->storeOfPlayer($player->playerId),
        ]);
    }
}
