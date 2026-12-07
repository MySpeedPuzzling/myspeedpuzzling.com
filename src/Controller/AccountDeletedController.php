<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\EventSubscriber\NativeAuthPageSubscriber;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use SpeedPuzzling\Web\Value\NativeAuthPendingConfirmation;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The goodbye page after a confirmed account deletion. A plain page of its own
 * (not a flash on the homepage): the browser that confirmed was just signed
 * out, and its session with it, so there is nowhere to hang a flash - and the
 * link may well have been opened somewhere else entirely.
 *
 * One exception: a visitor signed in to ANOTHER account who deleted the link's account (ConfirmAccountDeletionController,
 * "This link deletes another account" → Continue) is still signed in - "Your account has been deleted" would be wrong.
 * The deletion leaves a one-time marker in their session right before the redirect; read once, for the account that
 * left it and within MARKER_LIFETIME_SECONDS (a redirect never followed must not keep A's address in B's session), it
 * turns the page into "The account A has been deleted. You're still signed in as B." Nothing else changes: no session is
 * started or read for anybody without one (#164). Locale-free, opened signed in (B): the player's saved language stays.
 */
final class AccountDeletedController extends AbstractController
{
    public const string OTHER_ACCOUNT_SESSION_KEY = 'account_deleted_other_account';

    /** The marker is for the redirect right after the deletion, nothing later */
    public const int MARKER_LIFETIME_SECONDS = 120;

    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        path: '/account-deleted',
        name: 'account_deleted',
        defaults: [NativeAuthPageSubscriber::ROUTE_DEFAULT => true, UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        $otherAccount = $this->takeOtherAccountMarker($request);

        if ($otherAccount !== null) {
            $signedIn = $this->getUser();
            $profile = $this->retrieveLoggedUserProfile->getProfile();

            if ($signedIn instanceof UserAccount && $signedIn->userId === $otherAccount['signed_in_user_id']) {
                return $this->render('account_deleted_other_account.html.twig', [
                    'deleted_email' => $otherAccount['email'],
                    'deleted_player' => $otherAccount['player'],
                    'signed_in_as' => $profile !== null
                        ? PlayerDisplayName::of($profile->playerName, $profile->code)
                        : (NativeAuthPendingConfirmation::maskEmail($signedIn->email) ?? $signedIn->email),
                ]);
            }
        }

        return $this->render('account_deleted.html.twig');
    }

    /**
     * @return null|array{email: string, player: string, signed_in_user_id: string}
     */
    private function takeOtherAccountMarker(Request $request): null|array
    {
        if (!$request->hasPreviousSession()) {
            return null;
        }

        $session = $request->getSession();

        if (!$session->has(self::OTHER_ACCOUNT_SESSION_KEY)) {
            return null;
        }

        $marker = $session->get(self::OTHER_ACCOUNT_SESSION_KEY);
        $session->remove(self::OTHER_ACCOUNT_SESSION_KEY);

        if (
            !is_array($marker)
            || !is_string($marker['email'] ?? null)
            || !is_string($marker['player'] ?? null)
            || !is_string($marker['signed_in_user_id'] ?? null)
            || !is_int($marker['expires_at'] ?? null)
            || $marker['expires_at'] <= $this->clock->now()->getTimestamp()
        ) {
            return null;
        }

        return ['email' => $marker['email'], 'player' => $marker['player'], 'signed_in_user_id' => $marker['signed_in_user_id']];
    }
}
