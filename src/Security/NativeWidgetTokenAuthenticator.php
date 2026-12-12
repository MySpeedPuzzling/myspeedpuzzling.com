<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Security;

use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Services\Native\NativeWidgetToken;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

/**
 * `Authorization: Bearer mspw1.…` on the `native_widget` firewall (only `/native/widget/me_v1.json`): the token the
 * Android app's signed-in page handed to the shell (NativeWidgetToken). No session, nothing remembered; a wrong, old or
 * revoked token is a 401 the widget answers by dropping it ("open the app").
 */
final class NativeWidgetTokenAuthenticator extends AbstractAuthenticator
{
    private const string SCHEME = 'Bearer ';

    public function __construct(
        private readonly NativeWidgetToken $widgetToken,
        private readonly UserAccountRepository $userAccountRepository,
        private readonly PlayerRepository $playerRepository,
    ) {
    }

    public function supports(Request $request): bool
    {
        return str_starts_with((string) $request->headers->get('Authorization', ''), self::SCHEME);
    }

    public function authenticate(Request $request): Passport
    {
        $token = substr((string) $request->headers->get('Authorization', ''), strlen(self::SCHEME));
        $userId = NativeWidgetToken::claimedUserId($token);
        $account = $userId === null ? null : $this->userAccountRepository->findByUserId($userId);

        if ($account === null || $this->widgetToken->verify($token, $account) === false) {
            throw new CustomUserMessageAuthenticationException('Invalid widget token.');
        }

        $player = $this->playerRepository->findByUserId($account->getUserIdentifier());

        if ($player === null) {
            throw new CustomUserMessageAuthenticationException('Invalid widget token.');
        }

        return new SelfValidatingPassport(
            new UserBadge($player->id->toString(), static fn (): NativeWidgetUser => new NativeWidgetUser($player, $account)),
        );
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): null|Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        $response = new JsonResponse(['error' => 'invalid_token'], Response::HTTP_UNAUTHORIZED);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
