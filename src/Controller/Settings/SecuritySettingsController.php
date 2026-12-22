<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Settings;

use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Query\GetOauthIdentities;
use SpeedPuzzling\Web\Query\GetPlayerOAuth2Consents;
use SpeedPuzzling\Web\Repository\TwoFactorRepository;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\TwoFactor\TwoFactorPending;
use SpeedPuzzling\Web\Value\StoreReviewAccount;
use SpeedPuzzling\Web\Value\OauthProvider;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Settings → Sign-in and security (docs/features/settings.md): the e-mail and the password, the connected sign-in
 * methods (auth hardening PR 2), the applications allowed into the account, recent sign-ins.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class SecuritySettingsController extends AbstractController
{
    public const string JUST_CONNECTED_FLASH = 'social_link_just_connected';

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private TranslatorInterface $translator,
        readonly private GetOauthIdentities $getOauthIdentities,
        readonly private GetPlayerOAuth2Consents $getPlayerOAuth2Consents,
        readonly private TwoFactorRepository $twoFactorRepository,
        readonly private TwoFactorPending $twoFactorPending,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/nastaveni/prihlaseni',
            'en' => '/en/settings/security',
            'es' => '/es/ajustes/seguridad',
            'ja' => '/ja/設定/セキュリティ',
            'fr' => '/fr/parametres/securite',
            'de' => '/de/einstellungen/sicherheit',
        ],
        name: 'settings_security',
        methods: ['GET'],
    )]
    public function __invoke(Request $request, #[CurrentUser] UserAccount $user): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('my_profile');
        }

        $socialLinkResult = $request->query->get('social_link_result');

        if (is_string($socialLinkResult)) {
            return $this->socialLinkResultToFlash($socialLinkResult, $request->query->get('social_link_provider'));
        }

        $identities = $this->getOauthIdentities->byUserId($user->userId);
        $hasPassword = $user->password !== null;

        return $this->render('settings/security.html.twig', [
            'account_email' => $user->email,
            'account_email_verified' => $user->emailVerifiedAt !== null,
            // Social-only accounts (null password) get the set-password door instead of change-password
            'account_has_password' => $hasPassword,
            'connected_oauth_identities' => $identities,
            // UnlinkSocialIdentityController refuses the last way in - said in the row instead of a button that fails
            'only_way_to_sign_in' => $hasPassword === false && count($identities) === 1,
            // Null = not offered (switched off, a store reviewers' shared account)
            'two_factor_on' => $this->twoFactorPending->enabled && StoreReviewAccount::is($user->email) === false
                ? $this->twoFactorRepository->findByUserId($user->userId) !== null
                : null,
            'connected_apps_count' => count($this->getPlayerOAuth2Consents->byPlayerId($player->playerId)),
        ]);
    }

    /**
     * The link flows end here with the outcome in the query: the Apple callback
     * is a cross-site POST without session cookies, so it cannot flash (see
     * SocialLoginCallbackController). This request carries the session, so the
     * outcome becomes the site-wide flash at the top of the page, and the
     * redirect to the clean URL keeps a reload from repeating it. The list
     * further down marks the freshly connected provider's row via its own
     * flash label, which base.html.twig never renders.
     */
    private function socialLinkResultToFlash(string $result, mixed $providerValue): Response
    {
        $provider = OauthProvider::tryFrom(is_string($providerValue) ? $providerValue : '');

        match ($result) {
            'connected' => $this->addFlash('success', $provider === null
                ? $this->translator->trans('edit_profile.social.result_connected')
                : $this->translator->trans('edit_profile.social.result_connected_provider', [
                    '%provider%' => $provider->displayName(),
                ])),
            'already_linked' => $this->addFlash('warning', $this->translator->trans('edit_profile.social.result_already_linked')),
            'cancelled' => $this->addFlash('warning', $this->translator->trans('edit_profile.social.result_cancelled')),
            'failed' => $this->addFlash('danger', $this->translator->trans('edit_profile.social.result_failed')),
            'unavailable' => $this->addFlash('warning', $this->translator->trans('edit_profile.social.result_unavailable', [
                '%provider%' => $provider?->displayName() ?? '',
            ])),
            default => null,
        };

        if ($result === 'connected' && $provider !== null) {
            $this->addFlash(self::JUST_CONNECTED_FLASH, $provider->value);
        }

        return $this->redirectToRoute('settings_security');
    }
}
