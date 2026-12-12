<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Native;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\UserAccount;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\Security\Core\Signature\Exception\ExpiredSignatureException;
use Symfony\Component\Security\Core\Signature\Exception\InvalidSignatureException;
use Symfony\Component\Security\Core\Signature\SignatureHasher;

/**
 * The read-only credential of the Android app's personal home-screen widget (docs/features/mobile-apps/widget.md
 * "Personal widget"): the signed-in page hands it to the shell (bridge component `widget`), the widget sends it to
 * `/native/widget/me_v1.json` and nothing else accepts it.
 *
 * Signed like the remember-me cookie, with no table: an HMAC over the account's e-mail and
 * `rememberMeSignatureSecret` (the password hash + the sign-out generation), so a new password, a new e-mail address or
 * a sign-out on any device ends every widget token of the account - the next app page then hands over a fresh one.
 * Its own secret (the kernel secret + a purpose), so it is never a remember-me cookie and the other way round.
 *
 * Format `mspw1.<base64url user id>.<expires>.<signature>`. Valid for VALID_DAYS; the expiry is a whole UTC day, so the
 * pages of one day hand over the same token (the shell stores it only when it changes).
 */
final readonly class NativeWidgetToken
{
    public const int VALID_DAYS = 60;

    private const string PREFIX = 'mspw1';

    private SignatureHasher $hasher;

    public function __construct(
        PropertyAccessorInterface $propertyAccessor,
        #[Autowire('%kernel.secret%')]
        string $kernelSecret,
        private ClockInterface $clock,
    ) {
        $this->hasher = new SignatureHasher(
            $propertyAccessor,
            ['email', 'rememberMeSignatureSecret'],
            hash('sha256', 'native-widget-token|' . $kernelSecret),
        );
    }

    public function issue(UserAccount $user): string
    {
        $today = (int) floor($this->clock->now()->getTimestamp() / 86400) * 86400;
        $expires = $today + (self::VALID_DAYS + 1) * 86400;

        return implode('.', [
            self::PREFIX,
            rtrim(strtr(base64_encode($user->getUserIdentifier()), '+/', '-_'), '='),
            (string) $expires,
            $this->hasher->computeSignatureHash($user, $expires),
        ]);
    }

    /**
     * The account id the token claims - not yet verified (verify() needs the account loaded by it). Null for anything
     * that is not a widget token.
     */
    public static function claimedUserId(string $token): null|string
    {
        $parts = explode('.', $token);

        if (count($parts) !== 4 || $parts[0] !== self::PREFIX || preg_match('/^\d{1,12}$/', $parts[2]) !== 1) {
            return null;
        }

        $userId = base64_decode(strtr($parts[1], '-_', '+/'), true);

        return $userId === false || $userId === '' ? null : $userId;
    }

    public function verify(string $token, UserAccount $user): bool
    {
        $parts = explode('.', $token);

        if (count($parts) !== 4 || self::claimedUserId($token) !== $user->getUserIdentifier()) {
            return false;
        }

        $expires = (int) $parts[2];

        // SignatureHasher judges the expiry by time(); the app's clock decides here first (tests move it)
        if ($expires < $this->clock->now()->getTimestamp()) {
            return false;
        }

        try {
            $this->hasher->verifySignatureHash($user, $expires, $parts[3]);
        } catch (InvalidSignatureException | ExpiredSignatureException) {
            return false;
        }

        return true;
    }
}
