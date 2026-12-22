<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Settings;

use SpeedPuzzling\Web\Entity\TwoFactor;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\EventSubscriber\SocialSignInSubscriber;
use SpeedPuzzling\Web\EventSubscriber\TwoFactorSubscriber;
use SpeedPuzzling\Web\Exceptions\CurrentPasswordDoesNotMatch;
use SpeedPuzzling\Web\Message\EnableTwoFactor;
use SpeedPuzzling\Web\Message\RenewTwoFactorBackupCodes;
use SpeedPuzzling\Web\Message\ResetTwoFactor;
use SpeedPuzzling\Web\Repository\TwoFactorRepository;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\ShelfLabelQrCode;
use SpeedPuzzling\Web\Services\TwoFactor\CheckTwoFactorCode;
use SpeedPuzzling\Web\Services\TwoFactor\Totp;
use SpeedPuzzling\Web\Services\TwoFactor\SocialSignInCookie;
use SpeedPuzzling\Web\Services\TwoFactor\TwoFactorCookie;
use SpeedPuzzling\Web\Services\TwoFactor\TwoFactorPending;
use SpeedPuzzling\Web\Value\ReturnUrl;
use SpeedPuzzling\Web\Value\StoreReviewAccount;
use SpeedPuzzling\Web\Value\TwoFactorFailure;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Settings → Sign-in and security → Two-factor sign-in (docs/features/auth-hardening/two-factor.md): turn it on (QR code,
 * password, first code), then new backup codes, or off again - each with a code. An admin must have it: for them "off" is
 * "another app", the set-up follows at once.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class TwoFactorSettingsController extends AbstractController
{
    private const string SESSION_SECRET = '_two_factor_secret';
    private const string SESSION_BACKUP_CODES = '_two_factor_backup_codes';

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly TwoFactorRepository $twoFactorRepository,
        private readonly TwoFactorCookie $cookie,
        private readonly SocialSignInCookie $socialSignInCookie,
        private readonly TwoFactorPending $twoFactorPending,
        private readonly CheckTwoFactorCode $checkTwoFactorCode,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly RateLimiterFactoryInterface $currentPasswordWrongLimiter,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/nastaveni/prihlaseni/dvoufazove',
            'en' => '/en/settings/security/two-factor',
            'es' => '/es/ajustes/seguridad/dos-pasos',
            'ja' => '/ja/設定/セキュリティ/二段階認証',
            'fr' => '/fr/parametres/securite/deux-etapes',
            'de' => '/de/einstellungen/sicherheit/zwei-faktor',
        ],
        name: TwoFactorSubscriber::SETTINGS_ROUTE,
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, #[CurrentUser] UserAccount $user): Response
    {
        // The store reviewers share their accounts: one of them would lock the others out
        if ($this->twoFactorPending->enabled === false || StoreReviewAccount::is($user->email)) {
            return $this->redirectToRoute('settings_security', status: Response::HTTP_SEE_OTHER);
        }

        if (
            $request->isMethod('POST')
            && $this->isCsrfTokenValid('submit', $request->request->getString('_token')) === false
        ) {
            throw $this->createAccessDeniedException();
        }

        $twoFactor = $this->twoFactorRepository->findByUserId($user->userId);

        $response = $twoFactor === null
            ? $this->setUp($request, $user)
            : $this->manage($request, $user, $twoFactor);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function setUp(Request $request, UserAccount $user): Response
    {
        $session = $request->getSession();
        $secret = $session->get(self::SESSION_SECRET);

        if (!is_string($secret)) {
            $secret = Totp::newSecret();
            $session->set(self::SESSION_SECRET, $secret);
        }

        $passwordError = null;
        $codeError = null;

        if ($request->isMethod('POST')) {
            $wrongPasswords = $this->currentPasswordWrongLimiter->create($user->userId);

            if ($wrongPasswords->consume(0)->getRemainingTokens() <= 0) {
                $passwordError = 'edit_profile.current_password_too_many';
            } else {
                try {
                    $backupCodes = $this->messageBus->dispatch(new EnableTwoFactor(
                        $user->userId,
                        $secret,
                        (string) preg_replace('/\s+/', '', $request->request->getString('code')),
                        $request->request->getString('current_password'),
                    ))->last(HandledStamp::class)?->getResult();

                    if (is_array($backupCodes)) {
                        $session->remove(self::SESSION_SECRET);
                        $session->set(self::SESSION_BACKUP_CODES, $backupCodes);

                        return $this->trustThisDevice($this->toThisPage($request), $request, $user);
                    }

                    $codeError = TwoFactorFailure::Wrong->value;
                } catch (HandlerFailedException $exception) {
                    if (!$exception->getPrevious() instanceof CurrentPasswordDoesNotMatch) {
                        throw $exception;
                    }

                    $wrongPasswords->consume();
                    $passwordError = 'edit_profile.change_password_wrong_current';
                }
            }
        }

        return $this->render('two_factor/set_up.html.twig', [
            'qr' => ShelfLabelQrCode::draw(Totp::setupUrl($secret, $user->email, 'MySpeedPuzzling', 'myspeedpuzzling.com')),
            'secret' => trim(chunk_split($secret, 4, ' ')),
            'asks_password' => $user->password !== null,
            'password_error' => $passwordError,
            'code_error' => $codeError,
            'required' => $this->isAdmin(),
        ], new Response(status: $passwordError === null && $codeError === null ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    private function manage(Request $request, UserAccount $user, TwoFactor $twoFactor): Response
    {
        $session = $request->getSession();
        $failure = null;

        if ($request->isMethod('POST')) {
            $failure = $this->checkTwoFactorCode->check($user->userId, $request->request->getString('code'));

            if ($failure === null) {
                if ($request->request->getString('action') !== 'off') {
                    $session->set(
                        self::SESSION_BACKUP_CODES,
                        $this->messageBus->dispatch(new RenewTwoFactorBackupCodes($user->userId))->last(HandledStamp::class)?->getResult(),
                    );

                    return $this->toThisPage($request);
                }

                $this->messageBus->dispatch(new ResetTwoFactor($user->userId));

                if ($this->isAdmin()) {
                    return $this->toThisPage($request);
                }

                $this->addFlash('success', $this->translator->trans('two_factor.turned_off'));

                return $this->redirectToRoute('settings_security', status: Response::HTTP_SEE_OTHER);
            }
        }

        return $this->render('two_factor/manage.html.twig', [
            'new_backup_codes' => $request->isMethod('GET') ? $session->remove(self::SESSION_BACKUP_CODES) : null,
            'backup_codes_left' => count($twoFactor->backupCodeHashes),
            'enabled_at' => $twoFactor->enabledAt,
            'failure' => $failure,
            'required' => $this->isAdmin(),
            'continue_to' => ReturnUrl::tryFrom($request->query->getString('return'))->path ?? $this->generateUrl('settings_security'),
        ], new Response(status: $failure === null ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    private function isAdmin(): bool
    {
        return $this->retrieveLoggedUserProfile->getProfile()?->isAdmin === true;
    }

    private function toThisPage(Request $request): Response
    {
        $return = ReturnUrl::tryFrom($request->query->getString('return'))?->path;

        return $this->redirectToRoute(TwoFactorSubscriber::SETTINGS_ROUTE, array_filter(['return' => $return]), Response::HTTP_SEE_OTHER);
    }

    private function trustThisDevice(Response $response, Request $request, UserAccount $user): Response
    {
        $twoFactor = $this->twoFactorRepository->findByUserId($user->userId);

        if ($twoFactor !== null) {
            $response->headers->setCookie($this->cookie->issue($twoFactor, $request));

            if ($request->getSession()->get(SocialSignInSubscriber::SESSION_KEY) === true) {
                $response->headers->setCookie($this->socialSignInCookie->issue($twoFactor, $user, $request));
            }
        }

        return $response;
    }
}
