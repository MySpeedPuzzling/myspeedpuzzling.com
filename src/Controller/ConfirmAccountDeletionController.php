<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\EventSubscriber\NativeAuthPageSubscriber;
use SpeedPuzzling\Web\Exceptions\AccountDeletionTokenExpired;
use SpeedPuzzling\Web\Exceptions\InvalidAccountDeletionToken;
use SpeedPuzzling\Web\Message\ConfirmAccountDeletion;
use SpeedPuzzling\Web\Query\GetAccountDeletionSummary;
use SpeedPuzzling\Web\Query\GetLivingStoreSubscription;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use SpeedPuzzling\Web\Services\ValidateAccountDeletionToken;
use SpeedPuzzling\Web\Value\AccountDeletedNoticeCookie;
use SpeedPuzzling\Web\Value\NativeAuthPendingConfirmation;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The e-mailed "delete my account" link (docs/features/account-deletion.md).
 *
 * GET only shows the last-chance page - mail clients and link scanners prefetch
 * URLs found in mail, so a GET that deleted would delete accounts nobody asked
 * to delete. The destructive step is the POST, behind CSRF and an explicit
 * "I understand" checkbox.
 *
 * Anonymous by design, like the password-reset page: the token is the proof,
 * and the link gets opened wherever the mail is read. No session is started
 * for it (#164) and Referrer-Policy: same-origin keeps the token from leaking
 * to anything off-site the page links out to. Deliberately not `no-referrer`:
 * that makes browsers send `Origin: null` on the page's own same-origin form
 * POST (Fetch spec), which leaves the stateless CSRF check with only
 * `Sec-Fetch-Site` to go on - fine on current browsers, a dead button on
 * older Safari. `same-origin` shows the URL only to this server, which issued
 * the token in the first place.
 *
 * The link also opens the apps (NativeAppLinks, App Store 5.1.1(v)), where the page has no address bar. A visitor
 * signed in to ANOTHER account than the link's is asked first ("This link deletes another account" - Continue / Stay),
 * like the password reset link (PasswordResetController): nobody deletes an account believing it is the one they are
 * signed in to. Continue is a POST (a session-backed CSRF token bound to this deletion token) that records the consent
 * in the session - bound to the token and to the account signed in at that moment, for a few minutes - and only then
 * the last-chance page shows; nothing in the link can skip the question, and a deletion POST without the recorded
 * consent goes back to it. Stay deletes nothing and leaves the link unused. Signed out or signed in to the link's own
 * account nothing changed: no session is touched for them.
 */
final class ConfirmAccountDeletionController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'confirm_account_deletion';

    /** The Continue button's field, carrying its CSRF token */
    public const string SWITCH_FIELD = '_other_account_confirm';

    public const string SWITCH_SESSION_KEY = 'account_deletion_other_account';

    private const int SWITCH_LIFETIME_SECONDS = 600;

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly ValidateAccountDeletionToken $validateAccountDeletionToken,
        private readonly PlayerRepository $playerRepository,
        private readonly GetAccountDeletionSummary $getAccountDeletionSummary,
        private readonly Security $security,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
        private readonly GetLivingStoreSubscription $getLivingStoreSubscription,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        path: '/delete-account/{token}',
        name: 'confirm_account_deletion',
        // Deliberately looser than the token's real shape (64 hex chars): a link the
        // mail client wrapped or truncated should reach the controller and get the
        // "this link does not work" page, not a bare 404
        requirements: ['token' => '[0-9a-zA-Z]{1,128}'],
        // Locale-free: opened in a signed-in app or browser, its negotiated locale must not overwrite the player's
        defaults: [NativeAuthPageSubscriber::ROUTE_DEFAULT => true, UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $token): Response
    {
        try {
            $userAccount = $this->validateAccountDeletionToken->validate($token);
        } catch (AccountDeletionTokenExpired) {
            return $this->renderDeadLink($request, 'expired');
        } catch (InvalidAccountDeletionToken) {
            return $this->renderDeadLink($request, 'invalid');
        }

        $signedIn = $this->getUser();
        $otherAccount = $signedIn instanceof UserAccount && $signedIn->userId !== $userAccount->userId;
        $signedInAs = null;

        // Before anything else is handled: without the recorded Continue a POST deletes nothing
        if ($otherAccount) {
            $tokenHash = hash('sha256', $token);
            $signedInAs = $this->signedInDisplayName($signedIn);

            if (!$request->isMethodSafe() && $request->request->has(self::SWITCH_FIELD)) {
                // Continue: recorded only with its CSRF token (a session-backed one, bound to this deletion token)
                if ($this->isCsrfTokenValid(self::switchCsrfId($tokenHash), $request->request->getString(self::SWITCH_FIELD))) {
                    $request->getSession()->set(self::SWITCH_SESSION_KEY, [
                        'token_hash' => $tokenHash,
                        'user_id' => $signedIn->userId,
                        'expires_at' => $this->clock->now()->getTimestamp() + self::SWITCH_LIFETIME_SECONDS,
                    ]);
                }

                return $this->backToThePage($token);
            }

            if (!$this->otherAccountConfirmed($request, $tokenHash, $signedIn->userId)) {
                if (!$request->isMethodSafe()) {
                    return $this->backToThePage($token);
                }

                $player = $this->playerRepository->findByUserId($userAccount->userId);

                return $this->keepReferrerOnSite($this->render('account_deletion_other_account.html.twig', [
                    'token' => $token,
                    'signed_in_as' => $signedInAs,
                    'account_email' => $userAccount->email,
                    'player_name' => $player?->name,
                    'player_code' => $player?->code,
                    'switch_csrf_id' => self::switchCsrfId($tokenHash),
                ]));
            }
        }

        if ($request->isMethod('POST') === false) {
            return $this->renderLastChance($token, $userAccount, confirmationMissing: false, signedInAs: $signedInAs);
        }

        if (!$this->isCsrfTokenValid(self::CSRF_TOKEN_ID, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        if ($request->request->getBoolean('confirm') === false) {
            return $this->renderLastChance($token, $userAccount, confirmationMissing: true, signedInAs: $signedInAs);
        }

        // Signed in as the account that is about to go: sign out FIRST, so the logout
        // audit row is written while the account exists and cascades away with it.
        // (After the deletion it would linger as an orphan carrying an IP address.)
        $currentUser = $this->security->getUser();
        $signedOutOwnAccount = $currentUser instanceof UserAccount && $currentUser->userId === $userAccount->userId;

        if ($signedOutOwnAccount) {
            $this->security->logout(validateCsrfToken: false);
        }

        // Signed in to another account: the goodbye page names the account that went, as the question did (read now,
        // the player row goes with the deletion)
        $deletedOtherAccount = null;

        if ($otherAccount) {
            $deletedPlayer = $this->playerRepository->findByUserId($userAccount->userId);
            $deletedOtherAccount = [
                'email' => $userAccount->email,
                'player' => PlayerDisplayName::orNull($deletedPlayer?->name, $deletedPlayer?->code) ?? $userAccount->email,
                'signed_in_user_id' => $signedIn->userId,
                'expires_at' => $this->clock->now()->getTimestamp() + AccountDeletedController::MARKER_LIFETIME_SECONDS,
            ];
        }

        try {
            $this->messageBus->dispatch(new ConfirmAccountDeletion(token: $token));
        } catch (HandlerFailedException $exception) {
            $reason = $exception->getPrevious();

            if ($reason instanceof AccountDeletionTokenExpired) {
                return $this->renderDeadLink($request, 'expired');
            }

            if ($reason instanceof InvalidAccountDeletionToken) {
                return $this->renderDeadLink($request, 'invalid');
            }

            $this->logger->error('Account deletion failed', [
                'exception' => $exception,
                'user_id' => $userAccount->userId,
            ]);

            return $this->renderDeadLink($request, 'failed');
        }

        if ($deletedOtherAccount !== null) {
            $session = $request->getSession();
            $session->remove(self::SWITCH_SESSION_KEY);
            // One-time marker for the goodbye page: "The account A has been deleted. You're still signed in as B."
            $session->set(AccountDeletedController::OTHER_ACCOUNT_SESSION_KEY, $deletedOtherAccount);
        }

        $response = $this->redirectToRoute('account_deleted');

        // The app signed in to the account that went is signed out now, and the Android shell lands at Home within 2 s:
        // the guest Home says "Your account has been deleted" once (a flag only - the session went with the account)
        if ($signedOutOwnAccount && PlatformDetector::fromRequest($request)->isNativeApp()) {
            $response->headers->setCookie(AccountDeletedNoticeCookie::create($request));
        }

        return $response;
    }

    public static function switchCsrfId(string $tokenHash): string
    {
        return 'account_deletion_other_account_' . $tokenHash;
    }

    /**
     * Continue was pressed for this deletion token, by the account signed in now, a few minutes ago at most.
     */
    private function otherAccountConfirmed(Request $request, string $tokenHash, string $userId): bool
    {
        if (!$request->hasSession()) {
            return false;
        }

        $confirmation = $request->getSession()->get(self::SWITCH_SESSION_KEY);

        return is_array($confirmation)
            && ($confirmation['token_hash'] ?? null) === $tokenHash
            && ($confirmation['user_id'] ?? null) === $userId
            && is_int($confirmation['expires_at'] ?? null)
            && $confirmation['expires_at'] > $this->clock->now()->getTimestamp();
    }

    private function signedInDisplayName(UserAccount $signedIn): string
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile !== null) {
            return PlayerDisplayName::of($profile->playerName, $profile->code);
        }

        return NativeAuthPendingConfirmation::maskEmail($signedIn->email) ?? $signedIn->email;
    }

    /**
     * Back to the question or the last-chance page (a full-page POST never answers 200 - Turbo would discard it)
     */
    private function backToThePage(string $token): Response
    {
        return $this->keepReferrerOnSite($this->redirectToRoute('confirm_account_deletion', ['token' => $token], Response::HTTP_SEE_OTHER));
    }

    private function renderLastChance(string $token, UserAccount $userAccount, bool $confirmationMissing, null|string $signedInAs = null): Response
    {
        $player = $this->playerRepository->findByUserId($userAccount->userId);

        return $this->keepReferrerOnSite($this->render('account_deletion_confirm.html.twig', [
            'token' => $token,
            'account_email' => $userAccount->email,
            'player_name' => $player?->name,
            'player_code' => $player?->code,
            'player_id' => $player?->id->toString(),
            // "This is what goes with it": the concrete numbers, so the decision is
            // made against real times and puzzles rather than an abstract warning
            'summary' => $player === null ? null : $this->getAccountDeletionSummary->byPlayerId($player->id->toString()),
            'confirmation_missing' => $confirmationMissing,
            // Signed in to another account (and Continue given): the page says that one stays
            'signed_in_as' => $signedInAs,
            // Apple keeps billing a deleted account's subscription, Google's is cancelled with it (H §17)
            'living_store_subscription' => $player === null ? null : $this->getLivingStoreSubscription->storeOfPlayer($player->id->toString()),
        ], new Response(status: $confirmationMissing ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK)));
    }

    /**
     * Answering the deletion POST it is a 422: in the apps the form goes through Turbo, which shows only a redirect or an
     * error status (a 200 would be discarded); on the web the plain form shows it all the same
     */
    private function renderDeadLink(Request $request, string $outcome): Response
    {
        return $this->keepReferrerOnSite($this->render('account_deletion_dead_link.html.twig', [
            'outcome' => $outcome,
            'headline' => $this->translator->trans('account_deletion.' . $outcome . '.headline'),
            'message' => $this->translator->trans('account_deletion.' . $outcome . '.message'),
        ], new Response(status: $request->isMethodSafe() ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY)));
    }

    private function keepReferrerOnSite(Response $response): Response
    {
        $response->headers->set('Referrer-Policy', 'same-origin');

        return $response;
    }
}
