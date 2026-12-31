<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Entity\LiveCardToken;
use SpeedPuzzling\Web\Message\RegisterLiveCardToken;
use SpeedPuzzling\Web\Repository\LiveCardTokenRepository;
use SpeedPuzzling\Web\Value\LiveCardTokenCall;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The iPhone app itself, while no page is open: no session and no cookies (firewall `live_card_token`), only the secret this
 * installation got with its start token. The app reads the status alone: 2xx = taken, 401 = forget the secret, anything else = later.
 * So a card its player may not have, or one that is over, is "taken" and not kept - asking again would not change it.
 */
final class TakeLiveCardTokenController extends AbstractController
{
    public function __construct(
        readonly private LiveCardTokenRepository $liveCardTokenRepository,
        readonly private RateLimiterFactoryInterface $liveCardTokenLimiter,
        readonly private MessageBusInterface $messageBus,
    ) {
    }

    #[Route(path: '/native/live-card/token', name: 'native_live_card_token', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        $call = LiveCardTokenCall::fromJson($request->getContent());

        if ($call === null) {
            return new JsonResponse(['error' => 'invalid_token'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($this->liveCardTokenLimiter->create('installation-' . $call->installationId)->consume()->isAccepted() === false) {
            return new JsonResponse(['error' => 'rate_limited'], Response::HTTP_TOO_MANY_REQUESTS);
        }

        $phone = $this->liveCardTokenRepository->findOfCard($call->installationId, LiveCardToken::STARTS_CARDS);
        $secret = preg_match('/^Bearer ([0-9a-f]{64})$/D', (string) $request->headers->get('Authorization', ''), $match) === 1 ? $match[1] : null;

        if ($phone === null || $phone->secretHash === null || $secret === null || hash_equals($phone->secretHash, hash('sha256', $secret)) === false) {
            return new JsonResponse(['error' => 'invalid_secret'], Response::HTTP_UNAUTHORIZED);
        }

        $this->messageBus->dispatch(new RegisterLiveCardToken(
            playerId: $phone->player->id->toString(),
            installationId: $call->installationId,
            environment: $call->environment,
            cardId: $call->cardId,
            token: $call->token,
        ));

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
